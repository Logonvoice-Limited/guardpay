<?php
require __DIR__ . '/../src/bootstrap.php';
$user  = require_login();
$cid   = (int)$user['company_id'];
$admin = is_admin($user);
$pdo   = db();

const STATUSES = ['present', 'late', 'absent', 'off'];

// ---- Which site and date? Supervisors only ever see their own sites. ----
$sites   = accessible_sites($user);
$siteMap = array_column($sites, null, 'id');
$siteId  = (int)($_POST['site_id'] ?? $_GET['site_id'] ?? 0);
if (!isset($siteMap[$siteId])) {
    $siteId = $sites ? (int)$sites[0]['id'] : 0;
}
$today = date('Y-m-d');
$date  = valid_date($_POST['date'] ?? $_GET['date'] ?? '') ?? $today;
$self  = 'register_day.php?site_id=' . $siteId . '&date=' . $date;

// ---- May this date be edited? ----
$editable = true;
$why = '';
if ($date > $today) {
    $editable = false;
    $why = 'You cannot mark attendance for a future date.';
} elseif (!$admin) {
    $days   = (int)config('app.supervisor_edit_days', 3);
    $oldest = date('Y-m-d', strtotime("-{$days} days"));
    if ($date < $oldest) {
        $editable = false;
        $why = "Supervisors can only mark or correct the last {$days} days. Ask an admin to change older records.";
    }
}
if ($editable) {
    $lock = $pdo->prepare('SELECT 1 FROM payroll_months WHERE company_id = ? AND period = ?');
    $lock->execute([$cid, substr($date, 0, 7)]);
    if ($lock->fetchColumn()) {
        $editable = false;
        $why = 'This month is closed for payroll. An admin must reopen it on the Payroll page before it can be changed.';
    }
}

// ---- Data for this site and date ----
$company = null;
$guards = $tasks = $existing = [];
if ($siteId) {
    $st = $pdo->prepare('SELECT * FROM companies WHERE id = ?');
    $st->execute([$cid]);
    $company = $st->fetch();

    $st = $pdo->prepare(
        'SELECT g.*, r.name AS role_name, r.daily_rate AS role_rate
         FROM guards g LEFT JOIN roles r ON r.id = g.role_id
         WHERE g.company_id = ? AND g.site_id = ? AND g.active = 1 ORDER BY g.name'
    );
    $st->execute([$cid, $siteId]);
    $guards = $st->fetchAll();

    $st = $pdo->prepare('SELECT * FROM tasks WHERE company_id = ? ORDER BY name');
    $st->execute([$cid]);
    $tasks = array_column($st->fetchAll(), null, 'id');

    $st = $pdo->prepare('SELECT * FROM attendance WHERE company_id = ? AND work_date = ?');
    $st->execute([$cid, $date]);
    $existing = array_column($st->fetchAll(), null, 'guard_id');
}

// ---- Save ----
if (is_post()) {
    csrf_check();

    if (!$siteId) {
        flash('error', 'No site available.');
        redirect('register_day.php');
    }
    if (!$editable) {
        flash('error', $why);
        redirect($self);
    }

    $statusIn = (array)($_POST['status'] ?? []);
    $taskIn   = (array)($_POST['task'] ?? []);
    $noteIn   = (array)($_POST['note'] ?? []);
    $saved = 0;

    $pdo->beginTransaction();
    try {
        foreach ($guards as $g) {
            $gid    = (int)$g['id'];
            $status = (string)($statusIn[$gid] ?? '');
            if (!in_array($status, STATUSES, true)) {
                continue; // left unmarked
            }

            $ex     = $existing[$gid] ?? null;
            $exTask = $ex ? (int)$ex['task_id'] : 0;

            // A task is accepted if it is active, or it is the one already on the record.
            $taskId = (int)($taskIn[$gid] ?? 0);
            $task   = $tasks[$taskId] ?? null;
            if ($task && !(int)$task['active'] && $taskId !== $exTask) {
                $task = null;
            }
            $taskId = $task ? (int)$task['id'] : 0;

            $note = trim((string)($noteIn[$gid] ?? ''));
            $note = ($note === '') ? null : text_cut($note, 255);

            // Rate snapshot: keep the recorded rate unless the task changed.
            if ($ex && $exTask === $taskId) {
                $rate = (float)$ex['rate_snapshot'];
            } else {
                $rate = resolve_rate(
                    nullable_float($g['daily_rate_override']),
                    $task ? nullable_float($task['daily_rate']) : null,
                    nullable_float($siteMap[$siteId]['daily_rate']),
                    nullable_float($g['role_rate']),
                    (float)$company['default_daily_rate']
                )['rate'];
            }
            $earned = compute_earned($status, $rate, (float)$company['late_pay_percent']);

            if ($ex) {
                $unchanged = $ex['status'] === $status && $exTask === $taskId && (string)$ex['note'] === (string)$note;
                if ($unchanged) {
                    continue;
                }
                $pdo->prepare(
                    'UPDATE attendance SET site_id = ?, task_id = ?, status = ?, rate_snapshot = ?, earned = ?,
                            updated_by = ?, updated_at = NOW(), note = ?
                     WHERE id = ? AND company_id = ?'
                )->execute([$siteId, $taskId ?: null, $status, $rate, $earned, (int)$user['id'], $note, (int)$ex['id'], $cid]);
            } else {
                $pdo->prepare(
                    "INSERT INTO attendance (company_id, guard_id, site_id, task_id, work_date, status, rate_snapshot, earned, marked_by, marked_method, note)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 'manual', ?)"
                )->execute([$cid, $gid, $siteId, $taskId ?: null, $date, $status, $rate, $earned, (int)$user['id'], $note]);
            }
            $saved++;
        }
        $pdo->commit();
        flash('success', $saved ? "Saved {$saved} record(s)." : 'Nothing to save.');
    } catch (PDOException $ex) {
        $pdo->rollBack();
        if ($ex->getCode() === '23000') {
            flash('error', 'Someone else just marked one of these guards. Nothing was saved; review the page and try again.');
        } else {
            throw $ex;
        }
    } catch (Throwable $ex) {
        $pdo->rollBack();
        throw $ex;
    }
    redirect($self);
}

// ---- Page ----
page_header('Daily Register', $user);

if (!$sites) {
    echo '<div class="card">' . ($admin
        ? 'No active sites yet. <a href="sites.php">Add a site</a> first.'
        : 'No sites are assigned to you yet. Ask your admin.') . '</div>';
    page_footer();
    exit;
}

echo '<form method="get" class="card row-form">';
echo '<select name="site_id">';
foreach ($sites as $s) {
    echo '<option value="' . (int)$s['id'] . '"' . ((int)$s['id'] === $siteId ? ' selected' : '') . '>' . e($s['name']) . '</option>';
}
echo '</select>';
echo '<input type="date" name="date" value="' . e($date) . '" max="' . e($today) . '">';
echo '<button class="btn secondary" type="submit">Show</button></form>';

if (!$editable) {
    echo '<div class="flash info">' . e($why) . ' You can view this day but not change it.</div>';
}

if (!$guards) {
    echo '<div class="card">No active guards at this site.' . ($admin ? ' <a href="guards.php">Add guards</a>.' : '') . '</div>';
    page_footer();
    exit;
}

$dis = $editable ? '' : ' disabled';

echo '<form method="post">' . csrf_field();
echo '<input type="hidden" name="site_id" value="' . $siteId . '"><input type="hidden" name="date" value="' . e($date) . '">';
echo '<p class="muted">' . e(date('l, j F Y', strtotime($date))) . ' · ' . e($siteMap[$siteId]['name']) . '</p>';

foreach ($guards as $g) {
    $gid = (int)$g['id'];
    $ex  = $existing[$gid] ?? null;
    $curStatus = $ex['status'] ?? '';
    $curTask   = $ex ? (int)$ex['task_id'] : 0;

    echo '<div class="card guard-row">';
    echo '<div><strong>' . e($g['name']) . '</strong>';
    echo $g['role_name'] ? '<br><span class="muted">' . e($g['role_name']) . '</span>' : '';
    if ($ex) {
        echo '<br><span class="muted">' . e(money($ex['earned'])) . ' earned (rate ' . e(money($ex['rate_snapshot'])) . ')</span>';
    }
    echo '</div>';

    echo '<select name="status[' . $gid . ']"' . $dis . ' class="status-select"><option value="">- not marked -</option>';
    foreach (STATUSES as $s) {
        echo '<option value="' . $s . '"' . ($curStatus === $s ? ' selected' : '') . '>' . e(status_label($s)) . '</option>';
    }
    echo '</select>';

    if ($tasks) {
        echo '<select name="task[' . $gid . ']"' . $dis . '><option value="0">No task</option>';
        foreach ($tasks as $t) {
            if (!(int)$t['active'] && (int)$t['id'] !== $curTask) {
                continue;
            }
            echo '<option value="' . (int)$t['id'] . '"' . ((int)$t['id'] === $curTask ? ' selected' : '') . '>' . e($t['name']) . '</option>';
        }
        echo '</select>';
    } else {
        echo '<div></div>';
    }

    echo '<input name="note[' . $gid . ']" value="' . e($ex['note'] ?? '') . '" placeholder="Note (optional)" maxlength="255"' . $dis . '>';
    echo '</div>';
}

if ($editable) {
    echo '<p><button class="btn" type="submit">Save register</button> ';
    echo '<button class="btn secondary" type="button" id="all-present">Mark unmarked as present</button></p>';
    echo '<script>document.getElementById("all-present").addEventListener("click",function(){';
    echo 'document.querySelectorAll(".status-select").forEach(function(s){if(s.value===""){s.value="present";}});});</script>';
}
echo '</form>';
page_footer();
