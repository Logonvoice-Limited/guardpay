<?php
/**
 * guard_sites.php: which sites each guard may work at.
 *
 * A guard always has a HOME site (set on their record). This page adds or removes EXTRA sites.
 * Being linked to a site only makes a guard available to be rostered there; they can work or
 * clock in at a site only on a day they are rostered on one of its shifts.
 *
 * Anyone with guards.view can look. Changing needs guards.edit, access to the site being added
 * or removed, and access to the guard (one of their sites is yours). Sites you cannot reach are
 * shown for information and cannot be changed by you. The checks live in src/scheduling.php.
 *
 * Needs migration 004 and src/scheduling.php.
 */
require __DIR__ . '/../src/bootstrap.php';

$user    = require_permission('guards.view');
$cid     = (int)$user['company_id'];
$canEdit = can('guards.edit', $user);

$sites    = accessible_sites($user);
$siteName = array_column($sites, 'name', 'id');
$siteIds  = array_map('intval', array_keys($siteName));

$filter = (int)($_GET['site'] ?? $_POST['filter'] ?? 0);
if ($filter && !in_array($filter, $siteIds, true)) {
    $filter = 0;
}
$back = 'guard_sites.php' . ($filter ? '?site=' . $filter : '');

/* ---------- Actions ---------- */

if (is_post()) {
    csrf_check();
    $action = (string)($_POST['action'] ?? '');
    $gid    = (int)($_POST['guard_id'] ?? 0);
    $sid    = (int)($_POST['site_id'] ?? 0);

    if ($action === 'add') {
        $r = add_guard_site($user, $gid, $sid);
        flash($r['ok'] ? 'success' : 'error', $r['ok'] ? 'Site added. The guard can now be rostered there.' : $r['error']);
    } elseif ($action === 'remove') {
        $r = remove_guard_site($user, $gid, $sid);
        flash($r['ok'] ? 'success' : 'error', $r['ok'] ? 'Site removed.' : $r['error']);
    }
    redirect($back);
}

/* ---------- Data ---------- */

$scope  = $filter ? [$filter] : $siteIds;
$guards = guards_with_sites($cid, $scope);

/* ---------- Page ---------- */

page_header('Guard sites', $user, ['subtitle' => 'Which sites each guard can be rostered at. The home site comes from the guard\'s record; add extra sites here.']);

if (!$sites) {
    echo '<div class="card"><p class="empty" style="margin:0">No sites are assigned to you yet. Ask your administrator.</p></div>';
    page_footer();
    exit;
}

if (count($sites) > 1) {
    echo '<form method="get" class="card" style="display:flex;flex-wrap:wrap;gap:.6rem;align-items:end">';
    echo '<div style="flex:1;min-width:180px"><label>Site</label><select name="site" onchange="this.form.submit()"><option value="0">All my sites</option>';
    foreach ($sites as $s) {
        echo '<option value="' . (int)$s['id'] . '"' . ($filter === (int)$s['id'] ? ' selected' : '') . '>' . e($s['name']) . '</option>';
    }
    echo '</select></div><noscript><button class="btn" type="submit">Show</button></noscript></form>';
}

if (!$guards) {
    echo '<div class="card"><p class="empty" style="margin:0">No active guards at ' . ($filter ? 'this site' : 'your sites') . ' yet.</p></div>';
    page_footer();
    exit;
}

echo '<div class="table-wrap"><table><thead><tr><th>Guard</th><th>Home site</th><th>Also works at</th>'
   . ($canEdit ? '<th>Add a site</th>' : '') . '</tr></thead><tbody>';

foreach ($guards as $gid => $row) {
    $g     = $row['guard'];
    $home  = $row['home'];
    $extra = array_diff_key($row['sites'], [$home => true]);

    echo '<tr>';
    echo '<td><span class="person" style="border:0;padding:0"><span class="avatar" aria-hidden="true">' . e(initials((string)$g['name'])) . '</span>'
       . '<span class="who"><strong>' . e($g['name']) . '</strong>' . ($g['phone'] ? '<small>' . e($g['phone']) . '</small>' : '') . '</span></span></td>';
    echo '<td>' . e($row['sites'][$home] ?? '-') . '</td>';

    echo '<td>';
    if (!$extra) {
        echo '<span class="muted">None</span>';
    }
    foreach ($extra as $sid => $name) {
        $mine = in_array((int)$sid, $siteIds, true);
        echo '<span style="display:inline-flex;align-items:center;gap:.25rem;margin:0 .35rem .25rem 0">';
        echo '<span class="pill ' . ($mine ? 'present' : 'off') . '">' . e($name) . '</span>';
        if ($canEdit && $mine) {
            echo '<form method="post" class="inline">' . csrf_field()
               . '<input type="hidden" name="action" value="remove"><input type="hidden" name="filter" value="' . $filter . '">'
               . '<input type="hidden" name="guard_id" value="' . (int)$gid . '"><input type="hidden" name="site_id" value="' . (int)$sid . '">'
               . '<button class="btn link" type="submit" aria-label="Remove ' . e($name) . ' from ' . e($g['name']) . '">Remove</button></form>';
        }
        echo '</span>';
    }
    echo '</td>';

    if ($canEdit) {
        $options = array_filter($siteName, fn($n, $sid) => !isset($row['sites'][$sid]), ARRAY_FILTER_USE_BOTH);
        echo '<td>';
        if ($options) {
            echo '<form method="post" class="row-form" style="flex-wrap:nowrap">' . csrf_field()
               . '<input type="hidden" name="action" value="add"><input type="hidden" name="filter" value="' . $filter . '">'
               . '<input type="hidden" name="guard_id" value="' . (int)$gid . '">'
               . '<select name="site_id" required aria-label="Site to add for ' . e($g['name']) . '"><option value="">Choose…</option>';
            foreach ($options as $sid => $name) {
                echo '<option value="' . (int)$sid . '">' . e($name) . '</option>';
            }
            echo '</select><button class="btn small secondary" type="submit">Add</button></form>';
        } else {
            echo '<span class="muted">Already at all your sites</span>';
        }
        echo '</td>';
    }
    echo '</tr>';
}
echo '</tbody></table></div>';

echo '<p class="muted">Green sites are yours to change; grey ones belong to someone else. '
   . 'A site cannot be removed while the guard still has rostered days there, and the home site is changed on the guard\'s own record.'
   . ($canEdit ? '' : ' Your role can view this page but not change it.') . '</p>';

page_footer();
