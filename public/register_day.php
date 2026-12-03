<?php
require __DIR__ . '/../src/bootstrap.php';
$user  = require_permission('attendance.view');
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

// Viewing is not marking: a role with attendance.view alone gets a read-only register.
$canMark = can('attendance.mark', $user);
if ($editable && !$canMark) {
    $editable = false;
    $why = 'You can view attendance, but your role is not allowed to mark it.';
}

// ---- Data for this site and date ----
$company = null;
$guards = $tasks = $existing = $rostered = $siteNames = $away = [];
if ($siteId) {
    $st = $pdo->prepare('SELECT * FROM companies WHERE id = ?');
    $st->execute([$cid]);
    $company = $st->fetch();

    // Who is expected here on this date: guards rostered at this site, plus guards whose home
    // is this site and who are not rostered anywhere else that day (see src/scheduling.php).
    $guards = guards_expected_at($cid, $siteId, $date);

    $st = $pdo->prepare('SELECT * FROM tasks WHERE company_id = ? ORDER BY name');
    $st->execute([$cid]);
    $tasks = array_column($st->fetchAll(), null, 'id');

    $st = $pdo->prepare('SELECT * FROM attendance WHERE company_id = ? AND work_date = ?');
    $st->execute([$cid, $date]);
    $existing = array_column($st->fetchAll(), null, 'guard_id');

    // A guard who already has a record at this site on this date stays on the page even if the
    // roster changed afterwards, so a saved record can never become impossible to see or correct.
    $listed = array_flip(array_map('intval', array_column($guards, 'id')));
    $extra  = [];
    foreach ($existing as $exGid => $exRow) {
        if ((int)$exRow['site_id'] === $siteId && !isset($listed[(int)$exGid])) {
            $extra[] = (int)$exGid;
        }
    }
    if ($extra) {
        $in = implode(',', array_fill(0, count($extra), '?'));
        $st = $pdo->prepare(
            "SELECT g.*, r.name AS role_name, r.daily_rate AS role_rate
             FROM guards g LEFT JOIN roles r ON r.id = g.role_id
             WHERE g.company_id = ? AND g.active = 1 AND g.id IN ({$in})"
        );
        $st->execute(array_merge([$cid], $extra));
        $guards = array_merge($guards, $st->fetchAll());
        usort($guards, fn($a, $b) => strcasecmp((string)$a['name'], (string)$b['name']));
    }

    // Labels: today's shift for each rostered guard, and the home site of guards visiting from elsewhere.
    foreach (roster_for_site($cid, $siteId, $date, $date) as $rr) {
        $rostered[(int)$rr['guard_id']] = $rr;
    }
    $st = $pdo->prepare('SELECT id, name FROM sites WHERE company_id = ?');
    $st->execute([$cid]);
    $siteNames = array_column($st->fetchAll(), 'name', 'id');

    // Home-site guards who are rostered at another site on this date are not listed here.
    $st = $pdo->prepare(
        'SELECT g.name AS guard_name, s.name AS site_name
         FROM shift_assignments a
         JOIN guards g ON g.id = a.guard_id
         JOIN sites s ON s.id = a.site_id
         WHERE a.company_id = ? AND a.work_date = ? AND a.cancelled_at IS NULL AND a.site_id <> ?
           AND g.site_id = ? AND g.active = 1
         ORDER BY g.name'
    );
    $st->execute([$cid, $date, $siteId, $siteId]);
    $away = $st->fetchAll();
}

// ---- Save ----
if (is_post()) {
    csrf_check();

    if (!$canMark) {
        deny_access();
    }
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
                audit_log('attendance.updated', 'attendance', (int)$ex['id'], [
                    'guard_id' => $gid, 'date' => $date,
                    'from' => $ex['status'], 'to' => $status,
                ], $user);
            } else {
                $pdo->prepare(
                    "INSERT INTO attendance (company_id, guard_id, site_id, task_id, work_date, status, rate_snapshot, earned, marked_by, marked_method, note)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 'manual', ?)"
                )->execute([$cid, $gid, $siteId, $taskId ?: null, $date, $status, $rate, $earned, (int)$user['id'], $note]);
                audit_log('attendance.marked', 'attendance', (int)$pdo->lastInsertId(), [
                    'guard_id' => $gid, 'date' => $date, 'status' => $status,
                ], $user);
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

$prevDate = date('Y-m-d', strtotime($date . ' -1 day'));
$nextDate = date('Y-m-d', strtotime($date . ' +1 day'));
$base     = 'register_day.php?site_id=' . $siteId . '&date=';

echo '<form method="get" class="card row-form daynav">';
echo '<select name="site_id" aria-label="Site" data-auto>';
foreach ($sites as $s) {
    echo '<option value="' . (int)$s['id'] . '"' . ((int)$s['id'] === $siteId ? ' selected' : '') . '>' . e($s['name']) . '</option>';
}
echo '</select>';
echo '<a class="btn secondary" href="' . e($base . $prevDate) . '" aria-label="Previous day">&larr;</a>';
echo '<input type="date" name="date" value="' . e($date) . '" max="' . e($today) . '" aria-label="Date" data-auto>';
if ($date < $today) {
    echo '<a class="btn secondary" href="' . e($base . $nextDate) . '" aria-label="Next day">&rarr;</a>';
} else {
    echo '<span class="btn secondary" aria-disabled="true" style="opacity:.4;cursor:default">&rarr;</span>';
}
if ($date !== $today) {
    echo '<a class="btn link" href="' . e($base . $today) . '">Today</a>';
}
echo '<noscript><button class="btn secondary" type="submit">Show</button></noscript></form>';

if (!$editable) {
    echo '<div class="flash info">' . e($why) . ' You can view this day but not change it.</div>';
}

// Home-site guards rostered at another site this day are marked there, so say so.
$awayHtml = '';
if ($away) {
    $awayText = [];
    foreach ($away as $aw) {
        $awayText[] = e($aw['guard_name']) . ' (' . e($aw['site_name']) . ')';
    }
    $awayHtml = '<p class="muted">Rostered at another site this day, so marked there: ' . implode(', ', $awayText) . '.</p>';
}

if (!$guards) {
    echo $awayHtml;
    echo '<div class="card">No active guards at this site.' . ($admin ? ' <a href="guards.php">Add guards</a>.' : '') . '</div>';
    page_footer();
    exit;
}

$dis = $editable ? '' : ' disabled';
$letters = ['present' => 'P', 'late' => 'L', 'absent' => 'A', 'off' => 'O'];
$short   = ['present' => 'Present', 'late' => 'Late', 'absent' => 'Absent', 'off' => 'Off'];

echo '<form method="post" id="regForm">' . csrf_field();
echo '<input type="hidden" name="site_id" value="' . $siteId . '"><input type="hidden" name="date" value="' . e($date) . '">';
echo '<h2 style="margin-top:.2rem">' . e(date('l, j F Y', strtotime($date))) . '</h2>';
echo '<p class="muted" style="margin-top:-.3rem">' . e($siteMap[$siteId]['name']) . '. Tap a status for each guard, then save.</p>';
echo $awayHtml;

foreach ($guards as $g) {
    $gid = (int)$g['id'];
    $ex  = $existing[$gid] ?? null;
    $curStatus = $ex['status'] ?? '';
    $curTask   = $ex ? (int)$ex['task_id'] : 0;
    $hasMore   = $curTask || !empty($ex['note']);

    echo '<div class="card g-card">';
    echo '<div class="g-top"><span class="avatar" aria-hidden="true">' . e(initials((string)$g['name'])) . '</span>';
    echo '<div class="g-id"><strong>' . e($g['name']) . '</strong><small>';
    $bits = [];
    if ($g['role_name']) {
        $bits[] = e($g['role_name']);
    }
    if (isset($rostered[$gid])) {
        $bits[] = e($rostered[$gid]['shift_name']) . ' ' . e(shift_range_label((string)$rostered[$gid]['start_time'], (string)$rostered[$gid]['end_time']));
    }
    if ((int)$g['site_id'] !== $siteId) {
        $bits[] = 'From ' . e($siteNames[(int)$g['site_id']] ?? 'another site');
    }
    if ($ex) {
        $bits[] = e(money($ex['earned'])) . ' earned (rate ' . e(money($ex['rate_snapshot'])) . ')';
    }
    echo $bits ? implode(' · ', $bits) : 'Not marked yet';
    echo '</small></div>';
    if ($admin) {
        echo '<a class="btn link" href="guard_calendar.php?id=' . $gid . '&m=' . e(substr($date, 0, 7)) . '">Calendar</a>';
    }
    echo '</div>';

    echo '<div class="seg" role="radiogroup" aria-label="Status for ' . e($g['name']) . '">';
    foreach (STATUSES as $s) {
        echo '<label class="seg-opt ' . $s . '"><input type="radio" name="status[' . $gid . ']" value="' . $s . '"'
           . ($curStatus === $s ? ' checked' : '') . $dis . '><span><b>' . $letters[$s] . '</b>' . e($short[$s]) . '</span></label>';
    }
    echo '</div>';

    echo '<details class="more"' . ($hasMore ? ' open' : '') . '><summary>Task and note</summary><div class="more-in">';
    if ($tasks) {
        echo '<select name="task[' . $gid . ']" aria-label="Task"' . $dis . '><option value="0">No task</option>';
        foreach ($tasks as $t) {
            if (!(int)$t['active'] && (int)$t['id'] !== $curTask) {
                continue;
            }
            echo '<option value="' . (int)$t['id'] . '"' . ((int)$t['id'] === $curTask ? ' selected' : '') . '>' . e($t['name']) . '</option>';
        }
        echo '</select>';
    }
    echo '<input name="note[' . $gid . ']" value="' . e($ex['note'] ?? '') . '" placeholder="Note (optional)" aria-label="Note" maxlength="255"' . $dis . '>';
    echo '</div></details>';
    echo '</div>';
}

if ($editable) {
    echo '<div class="actionbar"><div class="livetally" id="liveTally" aria-live="polite"></div><div class="row-form">';
    echo '<button class="btn secondary" type="button" id="all-present">Mark unmarked as present</button>';
    echo '<button class="btn" type="submit">Save register</button></div></div>';
}
echo '</form>';
?>
<script>
(function () {
  Array.prototype.forEach.call(document.querySelectorAll('[data-auto]'), function (el) {
    el.addEventListener('change', function () { el.form.submit(); });
  });

  var form = document.getElementById('regForm');
  var out  = document.getElementById('liveTally');
  if (!form || !out) return;
  var cards = Array.prototype.slice.call(form.querySelectorAll('.g-card'));
  var names = { present: 'Present', late: 'Late', absent: 'Absent', off: 'Off', none: 'Not marked' };
  var submitting = false;

  function tally() {
    var c = { present: 0, late: 0, absent: 0, off: 0, none: 0 };
    cards.forEach(function (card) {
      var r = card.querySelector('input[type=radio]:checked');
      c[r ? r.value : 'none']++;
    });
    out.textContent = '';
    Object.keys(names).forEach(function (k) {
      var s = document.createElement('span');
      var b = document.createElement('b');
      b.textContent = c[k];
      s.appendChild(b);
      s.appendChild(document.createTextNode(' ' + names[k]));
      out.appendChild(s);
    });
  }
  tally();

  form.addEventListener('change', function (e) {
    var card = e.target.closest('.g-card');
    if (card) card.classList.add('changed');
    tally();
  });
  form.addEventListener('input', function (e) {
    var card = e.target.closest('.g-card');
    if (card) card.classList.add('changed');
  });

  var all = document.getElementById('all-present');
  if (all) all.addEventListener('click', function () {
    cards.forEach(function (card) {
      if (!card.querySelector('input[type=radio]:checked')) {
        var p = card.querySelector('input[value=present]');
        if (p) { p.checked = true; card.classList.add('changed'); }
      }
    });
    tally();
  });

  form.addEventListener('submit', function () { submitting = true; });
  window.addEventListener('beforeunload', function (e) {
    if (!submitting && form.querySelector('.changed')) { e.preventDefault(); e.returnValue = ''; }
  });
})();
</script>
<?php
page_footer();