<?php
/**
 * shifts.php: shift definitions (name, times, grace period, break) for the sites you work with.
 *
 * Anyone with shifts.view can look. Creating and editing needs shifts.manage. Everyone is limited
 * to their own sites: an admin sees every site, a manager or supervisor only the sites they are
 * assigned to. The rules (times locked once guards are rostered, no switching off a shift that
 * still has upcoming days, site fixed for life) live in src/scheduling.php and are shown here
 * as plain messages.
 *
 * Needs migration 004 and src/scheduling.php.
 */
require __DIR__ . '/../src/bootstrap.php';

$user      = require_permission('shifts.view');
$cid       = (int)$user['company_id'];
$pdo       = db();
$canManage = can('shifts.manage', $user);

$sites   = accessible_sites($user);
$siteIds = array_map(fn($s) => (int)$s['id'], $sites);

$st = $pdo->prepare('SELECT grace_minutes FROM companies WHERE id = ?');
$st->execute([$cid]);
$companyGrace = (int)$st->fetchColumn();

/** The shift form fields as posted, for the library to validate. */
function shift_post_input(): array
{
    return [
        'name'          => (string)($_POST['name'] ?? ''),
        'start_time'    => (string)($_POST['start_time'] ?? ''),
        'end_time'      => (string)($_POST['end_time'] ?? ''),
        'grace_minutes' => (string)($_POST['grace_minutes'] ?? ''),
        'break_minutes' => (string)($_POST['break_minutes'] ?? ''),
    ];
}

/* ---------- Actions (every one is checked again inside the library) ---------- */

if (is_post()) {
    csrf_check();
    $action = (string)($_POST['action'] ?? '');

    if ($action === 'create') {
        $r = create_shift($user, (int)($_POST['site_id'] ?? 0), shift_post_input());
        flash($r['ok'] ? 'success' : 'error', $r['ok'] ? 'Shift added.' : $r['error']);
    } elseif ($action === 'update') {
        $id = (int)($_POST['id'] ?? 0);
        $r  = update_shift($user, $id, shift_post_input());
        flash($r['ok'] ? 'success' : 'error', $r['ok'] ? 'Shift saved.' : $r['error']);
        if (!$r['ok']) {
            redirect('shifts.php?edit=' . $id);
        }
    } elseif ($action === 'toggle') {
        $id    = (int)($_POST['id'] ?? 0);
        $shift = find_shift($cid, $id);
        if ($shift) {
            $r = set_shift_active($user, $id, !(int)$shift['active']);
            flash($r['ok'] ? 'success' : 'error', $r['ok'] ? 'Shift updated.' : $r['error']);
        } else {
            flash('error', 'Shift not found.');
        }
    }
    redirect('shifts.php');
}

/* ---------- Data ---------- */

$shifts = shifts_for_sites($cid, $siteIds, false);
$edit   = null;
if ($canManage && isset($_GET['edit'])) {
    foreach ($shifts as $sh) {                      // only shifts at the user's own sites are in this list
        if ((int)$sh['id'] === (int)$_GET['edit']) {
            $edit = $sh;
        }
    }
}
$editLocked = $edit !== null && (int)$edit['total'] > 0;

$bySite = [];
foreach ($shifts as $sh) {
    $bySite[(int)$sh['site_id']][] = $sh;
}

/* ---------- Page ---------- */

page_header('Shifts', $user, ['subtitle' => 'When guards work at each site. A shift that ends earlier than it starts runs overnight, for example 10:00 PM to 6:00 AM.']);

if (!$sites) {
    echo '<div class="card"><p class="empty" style="margin:0">'
       . (is_admin($user) ? 'No active sites yet. <a href="sites.php">Add a site</a> first.' : 'No sites are assigned to you yet. Ask your administrator.')
       . '</p></div>';
    page_footer();
    exit;
}

// ---- Add / edit form ----
if ($canManage) {
    echo '<form method="post" class="card">' . csrf_field();
    echo '<input type="hidden" name="action" value="' . ($edit ? 'update' : 'create') . '">';
    if ($edit) {
        echo '<input type="hidden" name="id" value="' . (int)$edit['id'] . '">';
    }
    echo '<div class="card-head"><h2 style="margin:0">' . ($edit ? 'Edit shift' : 'Add a shift') . '</h2>'
       . ($edit ? '<a class="btn link" href="shifts.php">Cancel</a>' : '') . '</div>';

    echo '<div class="grid-2">';
    if ($edit) {
        echo '<div><label>Site</label><input value="' . e($edit['site_name']) . '" disabled><small class="muted">A shift stays at its site.</small></div>';
    } else {
        echo '<div><label>Site</label><select name="site_id" required><option value="">Choose…</option>';
        foreach ($sites as $s) {
            echo '<option value="' . (int)$s['id'] . '">' . e($s['name']) . '</option>';
        }
        echo '</select></div>';
    }
    echo '<div><label>Shift name</label><input name="name" required maxlength="80" placeholder="e.g. Morning" value="' . e($edit['name'] ?? '') . '"></div>';

    $ro = $editLocked ? ' readonly' : '';
    $startV = $edit ? substr((string)$edit['start_time'], 0, 5) : '';
    $endV   = $edit ? substr((string)$edit['end_time'], 0, 5) : '';
    echo '<div><label>Starts</label><input type="time" name="start_time" required value="' . e($startV) . '"' . $ro . '></div>';
    echo '<div><label>Ends</label><input type="time" name="end_time" required value="' . e($endV) . '"' . $ro . '></div>';
    echo '<div><label>Grace period, minutes (optional)</label><input name="grace_minutes" inputmode="numeric" maxlength="3" '
       . 'placeholder="Blank = company default (' . $companyGrace . ')" value="' . e($edit['grace_minutes'] ?? '') . '"></div>';
    echo '<div><label>Break, minutes (optional)</label><input name="break_minutes" inputmode="numeric" maxlength="3" placeholder="0" '
       . 'value="' . e($edit && (int)$edit['break_minutes'] > 0 ? $edit['break_minutes'] : '') . '"></div>';
    echo '</div>';

    if ($editLocked) {
        echo '<p class="muted" style="margin:.7rem 0 0">Guards have been rostered on this shift, so its start and end times are locked to keep past records correct. '
           . 'To change the times, add a new shift and deactivate this one.</p>';
    } else {
        echo '<p class="muted" style="margin:.7rem 0 0">A guard counts as late after the start time plus the grace period. '
           . 'Times lock once guards are rostered on the shift.</p>';
    }
    echo '<p style="margin:.9rem 0 0"><button class="btn" type="submit">' . ($edit ? 'Save changes' : 'Add shift') . '</button></p></form>';
}

// ---- Shifts by site ----
if (!$shifts) {
    echo '<div class="card"><p class="empty" style="margin:0">No shifts yet.'
       . ($canManage ? ' Add the first one above.' : ' Ask an administrator or manager to set them up.') . '</p></div>';
}

foreach ($sites as $s) {
    $sid = (int)$s['id'];
    if (empty($bySite[$sid])) {
        continue;
    }
    echo '<h2 style="margin:1rem 0 .4rem">' . e($s['name']) . '</h2>';
    echo '<div class="table-wrap"><table><thead><tr><th>Shift</th><th>Hours</th><th>Grace</th><th>Status</th><th></th></tr></thead><tbody>';
    foreach ($bySite[$sid] as $sh) {
        $start = (string)$sh['start_time'];
        $end   = (string)$sh['end_time'];
        $dur   = shift_duration_label(shift_duration_minutes($start, $end));
        $grace = $sh['grace_minutes'] !== null ? (int)$sh['grace_minutes'] : null;
        $isOn  = (int)$sh['active'] === 1;
        $upc   = (int)$sh['upcoming'];

        echo '<tr' . ($isOn ? '' : ' class="inactive"') . '>';
        echo '<td><strong>' . e($sh['name']) . '</strong></td>';
        echo '<td>' . e(shift_range_label($start, $end)) . '<br><span class="muted">' . e($dur)
           . ((int)$sh['break_minutes'] > 0 ? ', ' . (int)$sh['break_minutes'] . ' min break' : '') . '</span></td>';
        echo '<td>' . ($grace !== null ? $grace . ' min' : '<span class="muted">' . shift_effective_grace(null, $companyGrace) . ' min (company)</span>') . '</td>';
        echo '<td><span class="pill ' . ($isOn ? 'present' : 'off') . '">' . ($isOn ? 'Active' : 'Off') . '</span>'
           . ($upc > 0 ? '<br><span class="muted">' . $upc . ' upcoming day' . ($upc === 1 ? '' : 's') . '</span>' : '') . '</td>';
        echo '<td>';
        if ($canManage) {
            echo '<a href="shifts.php?edit=' . (int)$sh['id'] . '">Edit</a> ';
            echo '<form method="post" class="inline">' . csrf_field()
               . '<input type="hidden" name="action" value="toggle"><input type="hidden" name="id" value="' . (int)$sh['id'] . '">'
               . '<button class="btn link" type="submit">' . ($isOn ? 'Deactivate' : 'Activate') . '</button></form>';
        }
        echo '</td></tr>';
    }
    echo '</tbody></table></div>';
}

if ($shifts) {
    echo '<p class="muted">Guards are put on shifts from the roster. A shift with upcoming rostered days cannot be deactivated until those days are cancelled.</p>';
}

page_footer();
