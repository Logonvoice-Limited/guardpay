<?php
require __DIR__ . '/../src/bootstrap.php';
$user = require_admin();
$cid  = (int)$user['company_id'];
$pdo  = db();

// Active sites and roles for the dropdowns.
$st = $pdo->prepare('SELECT id, name FROM sites WHERE company_id = ? AND active = 1 ORDER BY name');
$st->execute([$cid]);
$sites = array_column($st->fetchAll(), 'name', 'id');

$st = $pdo->prepare('SELECT id, name FROM roles WHERE company_id = ? AND active = 1 ORDER BY name');
$st->execute([$cid]);
$roles = array_column($st->fetchAll(), 'name', 'id');

if (is_post()) {
    csrf_check();
    $action = $_POST['action'] ?? '';

    if ($action === 'save') {
        $id     = (int)($_POST['id'] ?? 0);
        $name   = trim((string)($_POST['name'] ?? ''));
        $phone  = trim((string)($_POST['phone'] ?? ''));
        $siteId = (int)($_POST['site_id'] ?? 0);
        $roleId = (int)($_POST['role_id'] ?? 0);
        $rate   = parse_rate($_POST['daily_rate_override'] ?? '');

        if ($name === '' || text_len($name) > 120) {
            flash('error', 'Enter the guard\'s name (up to 120 characters).');
        } elseif (text_len($phone) > 30) {
            flash('error', 'Phone number is too long.');
        } elseif (!isset($sites[$siteId])) {
            flash('error', 'Choose an active site.');
        } elseif ($roleId !== 0 && !isset($roles[$roleId])) {
            flash('error', 'Choose an active role, or leave it blank.');
        } elseif ($rate === false) {
            flash('error', 'Personal rate must be a number of 0 or more, or blank.');
        } else {
            $params = [$name, $phone === '' ? null : $phone, $siteId, $roleId ?: null, $rate];
            if ($id > 0) {
                $params[] = $id;
                $params[] = $cid;
                $pdo->prepare('UPDATE guards SET name = ?, phone = ?, site_id = ?, role_id = ?, daily_rate_override = ?
                               WHERE id = ? AND company_id = ?')->execute($params);
                flash('success', 'Guard saved.');
            } else {
                array_unshift($params, $cid);
                $pdo->prepare('INSERT INTO guards (company_id, name, phone, site_id, role_id, daily_rate_override)
                               VALUES (?, ?, ?, ?, ?, ?)')->execute($params);
                flash('success', 'Guard added.');
            }
            redirect('guards.php');
        }
        redirect('guards.php' . ($id > 0 ? '?id=' . $id : ''));
    }

    if ($action === 'toggle') {
        $pdo->prepare('UPDATE guards SET active = 1 - active WHERE id = ? AND company_id = ?')
            ->execute([(int)($_POST['id'] ?? 0), $cid]);
        flash('success', 'Guard updated.');
        redirect('guards.php');
    }
    redirect('guards.php');
}

// Company default (for showing each guard's base rate).
$st = $pdo->prepare('SELECT default_daily_rate FROM companies WHERE id = ?');
$st->execute([$cid]);
$companyDefault = (float)$st->fetchColumn();

$st = $pdo->prepare(
    'SELECT g.*, s.name AS site_name, s.daily_rate AS site_rate, r.name AS role_name, r.daily_rate AS role_rate
     FROM guards g
     JOIN sites s ON s.id = g.site_id
     LEFT JOIN roles r ON r.id = g.role_id
     WHERE g.company_id = ?
     ORDER BY g.active DESC, g.name'
);
$st->execute([$cid]);
$guards = $st->fetchAll();

$edit = null;
if (isset($_GET['id'])) {
    foreach ($guards as $g) {
        if ((int)$g['id'] === (int)$_GET['id']) {
            $edit = $g;
        }
    }
}

page_header('Guards', $user, ['subtitle' => 'Everyone on your books. Tap a name for their month calendar; tap Edit to change details or rate.']);

// ---- Add / edit form ----
echo '<form method="post" class="card">' . csrf_field();
echo '<input type="hidden" name="action" value="save">';
echo '<input type="hidden" name="id" value="' . ($edit ? (int)$edit['id'] : 0) . '">';
echo '<div class="card-head"><h2 style="margin:0">' . ($edit ? 'Edit guard' : 'Add guard') . '</h2>';
echo $edit ? '<a class="btn link" href="guards.php">Cancel</a>' : '';
echo '</div>';

if (!$sites) {
    echo '<div class="flash info" style="margin:0 0 .6rem">Add at least one <a href="sites.php">site</a> before adding guards.</div>';
}

echo '<div class="grid-2">';
echo '<div><label>Name</label><input name="name" value="' . e($edit['name'] ?? '') . '" required maxlength="120"></div>';
echo '<div><label>Phone (optional)</label><input name="phone" value="' . e($edit['phone'] ?? '') . '" maxlength="30" inputmode="tel"></div>';

echo '<div><label>Site</label><select name="site_id" required><option value="">Choose…</option>';
foreach ($sites as $sid => $sname) {
    $sel = ($edit && (int)$edit['site_id'] === (int)$sid) ? ' selected' : '';
    echo '<option value="' . (int)$sid . '"' . $sel . '>' . e($sname) . '</option>';
}
echo '</select></div>';

echo '<div><label>Role (optional)</label><select name="role_id"><option value="0">None</option>';
foreach ($roles as $rid => $rname) {
    $sel = ($edit && (int)$edit['role_id'] === (int)$rid) ? ' selected' : '';
    echo '<option value="' . (int)$rid . '"' . $sel . '>' . e($rname) . '</option>';
}
echo '</select></div>';

echo '<div><label>Personal daily rate (optional, overrides everything)</label>';
echo '<input name="daily_rate_override" value="' . e($edit['daily_rate_override'] ?? '') . '" inputmode="decimal" placeholder="Blank = use site, role or company rate"></div>';
echo '</div>';
echo '<p style="margin:.9rem 0 0"><button class="btn" type="submit">' . ($edit ? 'Save changes' : 'Add guard') . '</button></p></form>';

// ---- List ----
if (!$guards) {
    echo '<div class="card"><p class="empty" style="margin:0">No guards yet. Add your first guard above.</p></div>';
} else {
    echo '<div class="table-wrap"><table><thead><tr><th>Guard</th><th>Site</th><th>Role</th><th class="num">Base rate</th><th></th></tr></thead><tbody>';
    foreach ($guards as $g) {
        $r = resolve_rate(
            nullable_float($g['daily_rate_override']),
            null,
            nullable_float($g['site_rate']),
            nullable_float($g['role_rate']),
            $companyDefault
        );
        $sourceLabel = ['guard' => 'personal rate', 'task' => 'task', 'site' => 'site', 'role' => 'role', 'default' => 'company default'];
        echo '<tr' . ($g['active'] ? '' : ' class="inactive"') . '>';
        echo '<td><span class="person"><span class="avatar" aria-hidden="true">' . e(initials((string)$g['name'])) . '</span>';
        echo '<span class="who"><strong><a href="guard_calendar.php?id=' . (int)$g['id'] . '">' . e($g['name']) . '</a></strong>'
           . ($g['phone'] ? '<small>' . e($g['phone']) . '</small>' : '') . '</span></span></td>';
        echo '<td>' . e($g['site_name']) . '</td>';
        echo '<td>' . e($g['role_name'] ?? '-') . '</td>';
        echo '<td class="num"><strong>' . e(money($r['rate'])) . '</strong><br><span class="muted">from ' . e($sourceLabel[$r['source']]) . '</span></td>';
        echo '<td><a href="guards.php?id=' . (int)$g['id'] . '">Edit</a> ';
        echo '<form method="post" class="inline">' . csrf_field();
        echo '<input type="hidden" name="action" value="toggle"><input type="hidden" name="id" value="' . (int)$g['id'] . '">';
        echo '<button class="btn link" type="submit">' . ($g['active'] ? 'Deactivate' : 'Activate') . '</button></form></td>';
        echo '</tr>';
    }
    echo '</tbody></table></div>';
    echo '<p class="muted">Base rate is before any task rate. A task chosen in the daily register can override it. Inactive guards stay in history but disappear from the register.</p>';
}
page_footer();
