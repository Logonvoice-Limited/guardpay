<?php
/**
 * roster.php: who is rostered on which shift at a site, one week at a time.
 *
 * The page is built around a week strip. Each day shows how many guards are on and one dot per
 * shift (filled when the shift has someone, hollow when it is empty), so gaps show at a glance.
 * Tap a day to see its shifts and the guards on each one.
 *
 * Anyone with shifts.view can look at the sites they are assigned to. Putting a guard on a
 * shift, or cancelling a rostered day, needs shifts.assign. The rules (guard must be linked to
 * the site, one shift per guard per day, no overlaps including nights that run past midnight,
 * no changes in a closed payroll month, nothing in the past) live in src/scheduling.php; this
 * page shows its answers as plain messages. Nothing about those rules changed in the redesign.
 *
 * A rostered shift is what lets a guard work and clock in at a site (Phase 4). Being linked to
 * a site is not enough on its own.
 *
 * Needs migration 004 and src/scheduling.php.
 */
require __DIR__ . '/../src/bootstrap.php';

$user      = require_permission('shifts.view');
$cid       = (int)$user['company_id'];
$canAssign = can('shifts.assign', $user);
$canManage = can('shifts.manage', $user);
$today     = date('Y-m-d');

// Photos are served by photo.php, which only lets some roles see them. Ask for them only when
// this person may, so nobody's browser fires requests that are certain to be refused.
$showPhotos = is_admin($user) || can('guards.view', $user) || can('guards.approve', $user);

$sites   = accessible_sites($user);
$siteMap = array_column($sites, null, 'id');
$siteId  = (int)($_POST['site_id'] ?? $_GET['site'] ?? 0);
if (!isset($siteMap[$siteId])) {
    $siteId = $sites ? (int)$sites[0]['id'] : 0;
}

/** Monday of the week containing a date. */
function roster_monday(string $date): string
{
    return (new DateTimeImmutable($date))->modify('monday this week')->format('Y-m-d');
}

// Photo or initials. The image sits on top of the initials and removes itself if it cannot load.
if (!function_exists('avatar_html')) {
    function avatar_html(string $name, ?int $userId, bool $photo, string $size = ''): string
    {
        $img = ($photo && $userId)
            ? '<img src="photo.php?u=' . (int)$userId . '" alt="" loading="lazy" onerror="this.remove()">'
            : '';
        return '<span class="avatar' . ($size !== '' ? ' ' . e($size) : '') . '" aria-hidden="true">'
            . e(initials($name)) . $img . '</span>';
    }
}

$week    = roster_monday(valid_date($_POST['week'] ?? $_GET['week'] ?? '') ?? $today);
$weekEnd = date('Y-m-d', strtotime($week . ' +6 days'));

// The day being looked at: today if it is in this week, otherwise the Monday.
$day = valid_date($_POST['day'] ?? $_GET['day'] ?? '');
if ($day === null || $day < $week || $day > $weekEnd) {
    $day = ($today >= $week && $today <= $weekEnd) ? $today : $week;
}
$self = 'roster.php?site=' . $siteId . '&week=' . $week . '&day=' . $day;

/* ---------- Actions ---------- */

if (is_post()) {
    csrf_check();
    $action = (string)($_POST['action'] ?? '');

    if ($action === 'assign') {
        $weekdays = array_values((array)($_POST['days'] ?? []));
        $from     = (string)($_POST['from'] ?? '');
        $to       = (string)($_POST['to'] ?? '');
        if ($to === '') {
            $to = $from;
        }

        $exp = shift_expand_dates($from, $to, $weekdays);
        if (!$exp['ok']) {
            flash('error', $exp['error']);
            redirect($self . '#assign');
        }

        // The shift decides the site, so a tampered site_id cannot send someone to the wrong place.
        $shift = find_shift($cid, (int)($_POST['shift_id'] ?? 0));
        if ($shift && (int)$shift['site_id'] !== $siteId) {
            $shift = null;
        }
        if (!$shift) {
            flash('error', 'Choose a shift at this site.');
            redirect($self . '#assign');
        }

        $r = assign_shift($user, (int)($_POST['guard_id'] ?? 0), (int)$shift['id'], $exp['dates']);

        $skipped = $r['skipped'] ?? [];
        $detail  = '';
        if ($skipped) {
            $parts = [];
            foreach (array_slice($skipped, 0, 5) as $s) {
                $parts[] = date('D j M', strtotime($s['date'])) . ' (' . rtrim($s['reason'], '.') . ')';
            }
            $more   = count($skipped) - count($parts);
            $detail = ' Skipped ' . count($skipped) . ': ' . implode('; ', $parts) . ($more > 0 ? '; and ' . $more . ' more' : '') . '.';
        }

        if (!empty($r['created'])) {
            flash($skipped ? 'info' : 'success', 'Rostered ' . $r['created'] . ' day' . ($r['created'] === 1 ? '' : 's') . '.' . $detail);
            // Show the first day that was rostered.
            $focus = $exp['dates'][0] >= $today ? $exp['dates'][0] : $today;
            redirect('roster.php?site=' . $siteId . '&week=' . roster_monday($focus) . '&day=' . $focus);
        }
        flash('error', ($r['error'] ?? 'Nobody was rostered.') . $detail);
        redirect($self . '#assign');
    }

    if ($action === 'cancel') {
        $scope = ((string)($_POST['scope'] ?? 'one')) === 'series' ? 'series' : 'one';
        $r     = cancel_assignment($user, (int)($_POST['id'] ?? 0), $scope);
        flash($r['ok'] ? 'success' : 'error',
            $r['ok'] ? ($r['cancelled'] === 1 ? 'Rostered day cancelled.' : $r['cancelled'] . ' rostered days cancelled.') : $r['error']);
        redirect($self);
    }

    redirect($self);
}

/* ---------- Data ---------- */

$rows  = $siteId ? roster_for_site($cid, $siteId, $week, $weekEnd) : [];
$byDay = [];
foreach ($rows as $r) {
    $byDay[(string)$r['work_date']][] = $r;
}

$allShifts = $siteId ? shifts_for_sites($cid, [$siteId], false) : [];
$shifts    = array_values(array_filter($allShifts, static fn(array $s): bool => (int)$s['active'] === 1));
$people    = $siteId ? guards_assignable_at($cid, $siteId) : [];

// A stable colour for each shift at this site: its place among the site's shifts, oldest first.
$shiftById = [];
foreach ($allShifts as $sh) {
    $shiftById[(int)$sh['id']] = $sh;
}
$ids = array_keys($shiftById);
sort($ids);
$rank = array_flip($ids);
$shiftClass = static function (int $id) use ($rank): string {
    return 'sh' . (((int)($rank[$id] ?? 0)) % 5);
};

// Home site and photo for every guard on this week's roster.
$guardInfo = [];
$gids = array_values(array_unique(array_map(static fn(array $r): int => (int)$r['guard_id'], $rows)));
if ($gids) {
    $st = db()->prepare(
        'SELECT g.id, g.site_id, g.user_id, hs.name AS home_name, u.photo_path
         FROM guards g
         LEFT JOIN sites hs ON hs.id = g.site_id
         LEFT JOIN users u ON u.id = g.user_id AND u.company_id = g.company_id
         WHERE g.company_id = ? AND g.id IN (' . implode(',', array_fill(0, count($gids), '?')) . ')'
    );
    $st->execute(array_merge([$cid], $gids));
    foreach ($st->fetchAll() as $g) {
        $guardInfo[(int)$g['id']] = $g;
    }
}

// Which shifts have someone on, day by day (drives the dots on the week strip).
$staffed = [];
foreach ($rows as $r) {
    $staffed[(string)$r['work_date']][(int)$r['shift_id']] = true;
}

/* ---------- Page ---------- */

page_header('Roster', $user, ['subtitle' => 'Who is on which shift. A guard can work and clock in at a site only on a day they are rostered there.']);

if (!$sites) {
    echo '<div class="empty-state">' . icon('sites') . '<h2>No sites yet</h2><p>'
       . (is_admin($user) ? 'Add a site first, then create its shifts and roster guards on them.' : 'No sites are assigned to you yet. Ask your administrator.')
       . '</p>' . (is_admin($user) ? '<p style="margin-top:.9rem"><a class="btn" href="sites.php">Add a site</a></p>' : '') . '</div>';
    page_footer();
    exit;
}

$prev = date('Y-m-d', strtotime($week . ' -7 days'));
$next = date('Y-m-d', strtotime($week . ' +7 days'));
$base = 'roster.php?site=' . $siteId . '&week=';

// ---- Site and week ----
echo '<form method="get" class="toolbar">';
echo '<div class="grow"><select name="site" aria-label="Site" data-auto>';
foreach ($sites as $s) {
    echo '<option value="' . (int)$s['id'] . '"' . ((int)$s['id'] === $siteId ? ' selected' : '') . '>' . e($s['name']) . '</option>';
}
echo '</select></div>';
echo '<div class="stepper">';
echo '<a class="btn secondary" href="' . e($base . $prev) . '" aria-label="Previous week">&larr;</a>';
echo '<input type="date" name="week" value="' . e($week) . '" aria-label="Show the week containing" data-auto>';
echo '<a class="btn secondary" href="' . e($base . $next) . '" aria-label="Next week">&rarr;</a>';
echo '</div>';
if ($week !== roster_monday($today)) {
    echo '<a class="btn ghost" href="' . e($base . $today) . '">This week</a>';
}
if ($canAssign) {
    echo '<a class="btn accent" href="#assign">Roster a guard</a>';
}
echo '<noscript><button class="btn secondary" type="submit">Show</button></noscript></form>';

echo '<p class="week-label">' . e(date('D j M', strtotime($week))) . ' to ' . e(date('D j M Y', strtotime($weekEnd))) . '</p>';

// ---- Week strip ----
echo '<nav class="week" aria-label="Days of the week">';
for ($i = 0; $i < 7; $i++) {
    $d     = date('Y-m-d', strtotime($week . " +{$i} days"));
    $n     = count($byDay[$d] ?? []);
    $empty = 0;
    $dots  = '';
    foreach ($shifts as $sh) {
        $has   = !empty($staffed[$d][(int)$sh['id']]);
        $empty += $has ? 0 : 1;
        $dots .= '<i class="' . $shiftClass((int)$sh['id']) . ($has ? '' : ' gap') . '" title="' . e($sh['name']) . ($has ? '' : ': nobody yet') . '"></i>';
    }
    $label = date('l j F', strtotime($d)) . ', ' . ($n === 0 ? 'nobody rostered' : $n . ' rostered')
           . ($shifts && $empty > 0 && $n > 0 ? ', ' . $empty . ' shift' . ($empty === 1 ? '' : 's') . ' empty' : '');
    $cls = 'day-tile' . ($d === $day ? ' sel' : '') . ($d === $today ? ' today' : '') . ($d < $today ? ' past' : '');
    echo '<a class="' . $cls . '" href="' . e($base . $week . '&day=' . $d) . '" aria-label="' . e($label) . '"' . ($d === $day ? ' aria-current="date"' : '') . '>';
    echo '<span class="dow">' . e(date('D', strtotime($d))) . '</span>';
    echo '<span class="num">' . e(date('j', strtotime($d))) . '</span>';
    echo '<span class="cnt">' . ($n === 0 ? 'No one' : $n . ($n === 1 ? ' guard' : ' guards')) . '</span>';
    echo '<span class="dots" aria-hidden="true">' . $dots . '</span>';
    echo '</a>';
}
echo '</nav>';

// ---- The chosen day, shift by shift ----
$dayRows = $byDay[$day] ?? [];
$group   = [];
foreach ($dayRows as $r) {
    $group[(int)$r['shift_id']][] = $r;
}
$isPast = $day < $today;

echo '<div class="day-head"><h2>' . e(date('l j F', strtotime($day)))
   . ($day === $today ? ' <span class="pill present">Today</span>' : '') . '</h2>'
   . '<span class="muted">' . ($isPast ? 'Past day, view only. ' : '') . count($dayRows) . ' rostered</span></div>';

$blocks = 0;
foreach ($allShifts as $sh) {
    $sid    = (int)$sh['id'];
    $active = (int)$sh['active'] === 1;
    $items  = $group[$sid] ?? [];
    if (!$active && !$items) {
        continue;
    }
    $blocks++;
    $minutes = shift_duration_minutes(shift_time_normalize($sh['start_time']) ?? (string)$sh['start_time'], shift_time_normalize($sh['end_time']) ?? (string)$sh['end_time']);

    echo '<section class="shift-block ' . $shiftClass($sid) . '">';
    echo '<div class="shift-head"><strong>' . e($sh['name']) . '</strong>'
       . '<span class="time">' . e(shift_range_label((string)$sh['start_time'], (string)$sh['end_time'])) . ' &middot; ' . e(shift_duration_label($minutes)) . '</span>'
       . (!$active ? '<span class="tag">Switched off</span>' : '')
       . '<span class="count">' . count($items) . ' on</span></div>';

    echo '<div class="shift-body">';
    if (!$items) {
        echo '<div class="slot-empty">Nobody is on this shift yet.</div>';
    }
    foreach ($items as $it) {
        $gi    = $guardInfo[(int)$it['guard_id']] ?? null;
        $uid   = $gi && $gi['user_id'] !== null ? (int)$gi['user_id'] : null;
        $other = $gi && (int)$gi['site_id'] !== $siteId && !empty($gi['home_name']);
        echo '<div class="slot-row">';
        echo avatar_html((string)$it['guard_name'], $uid, $showPhotos && $gi && !empty($gi['photo_path']), 'md');
        echo '<div class="who"><strong>' . e($it['guard_name']) . '</strong>';
        $sub = [];
        if ($other) {
            $sub[] = 'From ' . e($gi['home_name']);
        }
        if ($it['series_key'] !== null) {
            $sub[] = 'Repeating roster';
        }
        echo $sub ? '<small>' . implode(' &middot; ', $sub) . '</small>' : '';
        echo '</div>';

        if ($canAssign && !$isPast) {
            $hid = '<input type="hidden" name="site_id" value="' . $siteId . '"><input type="hidden" name="week" value="' . e($week) . '">'
                 . '<input type="hidden" name="day" value="' . e($day) . '"><input type="hidden" name="action" value="cancel">'
                 . '<input type="hidden" name="id" value="' . (int)$it['id'] . '">';
            echo '<div class="slot-actions">';
            if ($it['series_key'] === null) {
                echo '<form method="post">' . csrf_field() . $hid . '<input type="hidden" name="scope" value="one">'
                   . '<button class="btn small ghost" type="submit" aria-label="Remove ' . e($it['guard_name']) . ' from ' . e(date('j M', strtotime($day))) . '">Remove</button></form>';
            } else {
                echo '<details class="pop"><summary class="btn small ghost" aria-label="Remove ' . e($it['guard_name']) . '">Remove</summary><div class="pop-in">';
                echo '<form method="post">' . csrf_field() . $hid . '<input type="hidden" name="scope" value="one"><button class="btn small" type="submit">Just this day</button></form>';
                echo '<form method="post" onsubmit="return confirm(\'Cancel this day and every later day from the same roster entry?\')">' . csrf_field() . $hid . '<input type="hidden" name="scope" value="series"><button class="btn small warn" type="submit">This and all later days</button></form>';
                echo '</div></details>';
            }
            echo '</div>';
        }
        echo '</div>';
    }
    echo '</div>';

    if ($canAssign && !$isPast && $active) {
        echo '<div class="shift-foot"><a class="btn small secondary" href="' . e($self . '&shift=' . $sid) . '#assign">+ Add a guard</a></div>';
    }
    echo '</section>';
}

if ($blocks === 0) {
    echo '<div class="empty-state">' . icon('shift') . '<h2>This site has no shifts yet</h2><p>A shift is a set of working hours, like Morning or Night. Create one first, then roster guards on it.</p>'
       . ($canManage ? '<p style="margin-top:.9rem"><a class="btn" href="shifts.php">Add a shift</a></p>' : '<p>Ask an administrator or manager to add one.</p>') . '</div>';
}

// ---- Week at a glance: one row per guard ----
$map = [];
foreach ($rows as $r) {
    $gid = (int)$r['guard_id'];
    $map[$gid]['name'] = (string)$r['guard_name'];
    $map[$gid]['days'][(string)$r['work_date']] = $r;
}
if ($map) {
    uasort($map, static fn(array $a, array $b): int => strcasecmp($a['name'], $b['name']));

    echo '<h2>Week at a glance</h2>';
    echo '<div class="legend">';
    foreach ($allShifts as $sh) {
        $has = false;
        foreach ($rows as $r) {
            if ((int)$r['shift_id'] === (int)$sh['id']) {
                $has = true;
                break;
            }
        }
        if ((int)$sh['active'] === 1 || $has) {
            $letter = function_exists('mb_substr') ? mb_strtoupper(mb_substr((string)$sh['name'], 0, 1, 'UTF-8'), 'UTF-8') : strtoupper(substr((string)$sh['name'], 0, 1));
            echo '<span class="' . $shiftClass((int)$sh['id']) . '"><i class="sdot">' . e($letter) . '</i>' . e($sh['name']) . ', ' . e(shift_range_label((string)$sh['start_time'], (string)$sh['end_time'])) . '</span>';
        }
    }
    echo '</div>';

    echo '<div class="table-wrap"><table class="weekmap"><thead><tr><th>Guard</th>';
    for ($i = 0; $i < 7; $i++) {
        $d = date('Y-m-d', strtotime($week . " +{$i} days"));
        echo '<th' . ($d === $day ? ' class="is-sel"' : '') . '><a href="' . e($base . $week . '&day=' . $d) . '" style="color:inherit;text-decoration:none">'
           . e(date('D', strtotime($d))) . '<br>' . e(date('j', strtotime($d))) . '</a></th>';
    }
    echo '</tr></thead><tbody>';
    foreach ($map as $gid => $m) {
        $gi  = $guardInfo[$gid] ?? null;
        $uid = $gi && $gi['user_id'] !== null ? (int)$gi['user_id'] : null;
        echo '<tr><td><span class="who">' . avatar_html($m['name'], $uid, $showPhotos && $gi && !empty($gi['photo_path']), 'sm')
           . '<span class="n">' . e($m['name']) . '</span></span></td>';
        for ($i = 0; $i < 7; $i++) {
            $d  = date('Y-m-d', strtotime($week . " +{$i} days"));
            $it = $m['days'][$d] ?? null;
            echo '<td' . ($d === $day ? ' class="is-sel"' : '') . '>';
            if ($it) {
                $letter = function_exists('mb_substr') ? mb_strtoupper(mb_substr((string)$it['shift_name'], 0, 1, 'UTF-8'), 'UTF-8') : strtoupper(substr((string)$it['shift_name'], 0, 1));
                echo '<a href="' . e($base . $week . '&day=' . $d) . '" title="' . e($it['shift_name']) . ', ' . e(shift_range_label((string)$it['start_time'], (string)$it['end_time'])) . '">'
                   . '<span class="sdot ' . $shiftClass((int)$it['shift_id']) . '">' . e($letter) . '</span></a>';
            } else {
                echo '<span class="muted" aria-hidden="true">&middot;</span>';
            }
            echo '</td>';
        }
        echo '</tr>';
    }
    echo '</tbody></table></div>';
}

// ---- Roster a guard ----
if ($canAssign) {
    echo '<section class="panel-static" id="assign">';
    echo '<h2><span class="plus" aria-hidden="true">' . icon('roster') . '</span>Roster a guard</h2>';

    if (!$shifts || !$people) {
        echo '<div class="panel-body"><p class="muted" style="margin:1rem 0 0">';
        if (!$shifts) {
            echo 'This site has no active shifts yet. ' . ($canManage ? '<a href="shifts.php">Add a shift</a>.' : 'Ask an administrator or manager to add one.');
        } else {
            echo 'No active guards are linked to this site yet. '
               . (can('guards.edit', $user) ? '<a href="guard_sites.php">Link a guard to this site</a>.' : 'Ask an administrator or manager to link guards to it.');
        }
        echo '</p></div></section>';
    } else {
        $startDefault = $day >= $today ? $day : $today;
        $preShift     = (int)($_GET['shift'] ?? 0);
        $activeIds    = array_map(static fn(array $s): int => (int)$s['id'], $shifts);
        if (!in_array($preShift, $activeIds, true)) {
            $preShift = 0;
        }

        echo '<form method="post" class="panel-body">' . csrf_field();
        echo '<input type="hidden" name="action" value="assign"><input type="hidden" name="site_id" value="' . $siteId . '"><input type="hidden" name="week" value="' . e($week) . '"><input type="hidden" name="day" value="' . e($day) . '">';

        echo '<div class="form-section"><h3>Who and which shift</h3><div class="form-grid">';
        echo '<div><label for="r-guard">Guard</label><select id="r-guard" name="guard_id" required><option value="">Choose a guard</option>';
        foreach ($people as $p) {
            echo '<option value="' . (int)$p['id'] . '">' . e($p['name']) . ((int)$p['site_id'] !== $siteId ? ' (from another site)' : '') . '</option>';
        }
        echo '</select></div>';
        echo '<div><label for="r-shift">Shift</label><select id="r-shift" name="shift_id" required><option value="">Choose a shift</option>';
        foreach ($shifts as $sh) {
            echo '<option value="' . (int)$sh['id'] . '"' . ((int)$sh['id'] === $preShift ? ' selected' : '') . '>'
               . e($sh['name']) . ', ' . e(shift_range_label((string)$sh['start_time'], (string)$sh['end_time'])) . '</option>';
        }
        echo '</select></div></div></div>';

        echo '<div class="form-section"><h3>When</h3><p class="hint">For one day, leave the end date as it is.</p><div class="form-grid">';
        echo '<div><label for="r-from">From</label><input id="r-from" type="date" name="from" required min="' . e($today) . '" value="' . e($startDefault) . '"></div>';
        echo '<div><label for="r-to">Until</label><input id="r-to" type="date" name="to" min="' . e($today) . '" value="' . e($startDefault) . '"></div>';
        echo '</div></div>';

        echo '<div class="form-section"><h3>Repeat only on these days</h3><p class="hint">Tick nothing to roster every day between the two dates.</p>';
        echo '<div class="chip-row" style="margin-top:.5rem">';
        foreach ([1 => 'Mon', 2 => 'Tue', 3 => 'Wed', 4 => 'Thu', 5 => 'Fri', 6 => 'Sat', 7 => 'Sun'] as $n => $label) {
            echo '<label class="chip-check"><input type="checkbox" name="days[]" value="' . $n . '"><span>' . $label . '</span></label>';
        }
        echo '</div>';
        echo '<div class="presets" id="dayPresets" hidden>'
           . '<button type="button" class="btn small secondary" data-days="1,2,3,4,5">Weekdays</button>'
           . '<button type="button" class="btn small secondary" data-days="6,7">Weekend</button>'
           . '<button type="button" class="btn small ghost" data-days="">Clear</button></div>';
        echo '<p class="hint">Up to ' . SHIFT_MAX_RANGE_DAYS . ' days at a time. Days that cannot be rostered are skipped and explained; the rest go ahead.</p></div>';

        echo '<div class="form-actions"><button class="btn" type="submit">Add to roster</button></div>';
        echo '</form></section>';
    }
}

?>
<script>
(function () {
  Array.prototype.forEach.call(document.querySelectorAll('[data-auto]'), function (el) {
    el.addEventListener('change', function () { el.form.submit(); });
  });
  var presets = document.getElementById('dayPresets');
  if (presets) {
    presets.hidden = false;
    presets.addEventListener('click', function (ev) {
      var b = ev.target.closest('button[data-days]');
      if (!b) { return; }
      var on = b.getAttribute('data-days').split(',');
      Array.prototype.forEach.call(document.querySelectorAll('input[name="days[]"]'), function (c) {
        c.checked = on.indexOf(c.value) > -1;
      });
    });
  }
})();
</script>
<?php
page_footer();
