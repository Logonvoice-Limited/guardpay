<?php
/**
 * roster.php: who is rostered on which shift at a site, one week at a time.
 *
 * Anyone with shifts.view can look at the sites they are assigned to. Putting a guard on a
 * shift, or cancelling a rostered day, needs shifts.assign. The rules (guard must be linked to
 * the site, one shift per guard per day, no overlaps including nights that run past midnight,
 * no changes in a closed payroll month, nothing in the past) live in src/scheduling.php; this
 * page shows its answers as plain messages.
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

$week = roster_monday(valid_date($_POST['week'] ?? $_GET['week'] ?? '') ?? $today);
$self = 'roster.php?site=' . $siteId . '&week=' . $week;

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
            redirect($self);
        }

        // The shift decides the site, so a tampered site_id cannot send someone to the wrong place.
        $shift = find_shift($cid, (int)($_POST['shift_id'] ?? 0));
        if ($shift && (int)$shift['site_id'] !== $siteId) {
            $shift = null;
        }
        if (!$shift) {
            flash('error', 'Choose a shift at this site.');
            redirect($self);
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
            // Show the week of the first day that was rostered.
            $week = roster_monday($exp['dates'][0] >= $today ? $exp['dates'][0] : $today);
            redirect('roster.php?site=' . $siteId . '&week=' . $week);
        }
        flash('error', ($r['error'] ?? 'Nobody was rostered.') . $detail);
        redirect($self);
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

$weekEnd = date('Y-m-d', strtotime($week . ' +6 days'));
$rows    = $siteId ? roster_for_site($cid, $siteId, $week, $weekEnd) : [];
$byDay   = [];
foreach ($rows as $r) {
    $byDay[(string)$r['work_date']][] = $r;
}
$shifts = $siteId ? shifts_for_sites($cid, [$siteId], true) : [];
$people = $siteId ? guards_assignable_at($cid, $siteId) : [];

/* ---------- Page ---------- */

page_header('Roster', $user, ['subtitle' => 'Who is on which shift. A guard can work and clock in at a site only on a day they are rostered there.']);

if (!$sites) {
    echo '<div class="card"><p class="empty" style="margin:0">'
       . (is_admin($user) ? 'No active sites yet. <a href="sites.php">Add a site</a> first.' : 'No sites are assigned to you yet. Ask your administrator.')
       . '</p></div>';
    page_footer();
    exit;
}

$prev = date('Y-m-d', strtotime($week . ' -7 days'));
$next = date('Y-m-d', strtotime($week . ' +7 days'));
$base = 'roster.php?site=' . $siteId . '&week=';

echo '<form method="get" class="card row-form daynav">';
echo '<select name="site" aria-label="Site" data-auto>';
foreach ($sites as $s) {
    echo '<option value="' . (int)$s['id'] . '"' . ((int)$s['id'] === $siteId ? ' selected' : '') . '>' . e($s['name']) . '</option>';
}
echo '</select>';
echo '<a class="btn secondary" href="' . e($base . $prev) . '" aria-label="Previous week">&larr;</a>';
echo '<input type="date" name="week" value="' . e($week) . '" aria-label="Week containing" data-auto>';
echo '<a class="btn secondary" href="' . e($base . $next) . '" aria-label="Next week">&rarr;</a>';
if ($week !== roster_monday($today)) {
    echo '<a class="btn link" href="' . e($base . $today) . '">This week</a>';
}
echo '<noscript><button class="btn secondary" type="submit">Show</button></noscript></form>';

// ---- Assign form ----
if ($canAssign) {
    echo '<form method="post" class="card">' . csrf_field();
    echo '<input type="hidden" name="action" value="assign"><input type="hidden" name="site_id" value="' . $siteId . '"><input type="hidden" name="week" value="' . e($week) . '">';
    echo '<div class="card-head"><h2 style="margin:0">Roster a guard</h2></div>';

    if (!$shifts || !$people) {
        echo '<p class="muted" style="margin:0">';
        if (!$shifts) {
            echo 'This site has no active shifts yet. ' . ($canManage ? '<a href="shifts.php">Add a shift</a>.' : 'Ask an administrator or manager to add one.');
        } else {
            echo 'No active guards are linked to this site yet. '
               . (can('guards.edit', $user) ? '<a href="guard_sites.php">Link a guard to this site</a>.' : 'Ask an administrator or manager to link guards to it.');
        }
        echo '</p></form>';
    } else {
        $startDefault = $week > $today ? $week : $today;
        echo '<div class="grid-2">';
        echo '<div><label>Guard</label><select name="guard_id" required><option value="">Choose…</option>';
        foreach ($people as $p) {
            echo '<option value="' . (int)$p['id'] . '">' . e($p['name']) . ((int)$p['site_id'] !== $siteId ? ' (from another site)' : '') . '</option>';
        }
        echo '</select></div>';
        echo '<div><label>Shift</label><select name="shift_id" required><option value="">Choose…</option>';
        foreach ($shifts as $sh) {
            echo '<option value="' . (int)$sh['id'] . '">' . e($sh['name']) . ', ' . e(shift_range_label((string)$sh['start_time'], (string)$sh['end_time'])) . '</option>';
        }
        echo '</select></div>';
        echo '<div><label>From</label><input type="date" name="from" required min="' . e($today) . '" value="' . e($startDefault) . '"></div>';
        echo '<div><label>To (leave the same for one day)</label><input type="date" name="to" min="' . e($today) . '" value="' . e($startDefault) . '"></div>';
        echo '</div>';

        echo '<fieldset style="border:0;padding:0;margin:.8rem 0 0"><legend class="muted" style="padding:0 0 .3rem">Only on these days (none ticked = every day in the range)</legend>';
        echo '<div style="display:flex;flex-wrap:wrap;gap:.2rem .9rem">';
        foreach ([1 => 'Mon', 2 => 'Tue', 3 => 'Wed', 4 => 'Thu', 5 => 'Fri', 6 => 'Sat', 7 => 'Sun'] as $n => $label) {
            echo '<label style="display:inline-flex;align-items:center;margin:0"><input type="checkbox" name="days[]" value="' . $n . '">' . $label . '</label>';
        }
        echo '</div></fieldset>';
        echo '<p class="muted" style="margin:.7rem 0 0">Up to ' . SHIFT_MAX_RANGE_DAYS . ' days at a time. Days that cannot be rostered are skipped and explained; the rest go ahead.</p>';
        echo '<p style="margin:.9rem 0 0"><button class="btn" type="submit">Add to roster</button></p></form>';
    }
}

// ---- The week, day by day ----
echo '<h2 style="margin:1rem 0 .4rem">' . e(date('j M', strtotime($week))) . ' to ' . e(date('j M Y', strtotime($weekEnd))) . '</h2>';

for ($i = 0; $i < 7; $i++) {
    $day   = date('Y-m-d', strtotime($week . " +{$i} days"));
    $items = $byDay[$day] ?? [];
    $past  = $day < $today;

    echo '<div class="card"' . ($day === $today ? ' style="border-color:var(--hivis)"' : '') . '>';
    echo '<div class="card-head"><h3 style="margin:0">' . e(date('l j M', strtotime($day))) . ($day === $today ? ' <span class="pill present">Today</span>' : '') . '</h3>'
       . '<span class="muted">' . count($items) . ' rostered</span></div>';

    if (!$items) {
        echo '<p class="muted" style="margin:0">Nobody rostered.</p>';
    }

    $lastShift = null;
    foreach ($items as $it) {
        if ($lastShift !== (int)$it['shift_id']) {
            $lastShift = (int)$it['shift_id'];
            echo '<div class="muted" style="margin:.6rem 0 .2rem;font-weight:650">' . e($it['shift_name']) . ', '
               . e(shift_range_label((string)$it['start_time'], (string)$it['end_time'])) . '</div>';
        }
        echo '<div class="row-form" style="justify-content:space-between;padding:.25rem 0;border-top:1px solid var(--line)">';
        echo '<span style="display:flex;align-items:center;gap:.6rem"><span class="avatar" aria-hidden="true">' . e(initials((string)$it['guard_name'])) . '</span>' . e($it['guard_name']) . '</span>';
        if ($canAssign && !$past) {
            echo '<span class="row-form">';
            echo '<form method="post" class="inline">' . csrf_field()
               . '<input type="hidden" name="action" value="cancel"><input type="hidden" name="site_id" value="' . $siteId . '"><input type="hidden" name="week" value="' . e($week) . '">'
               . '<input type="hidden" name="id" value="' . (int)$it['id'] . '"><input type="hidden" name="scope" value="one">'
               . '<button class="btn link" type="submit" aria-label="Cancel ' . e($it['guard_name']) . ' on ' . e(date('j M', strtotime($day))) . '">Cancel</button></form>';
            if ($it['series_key'] !== null) {
                echo '<form method="post" class="inline" onsubmit="return confirm(\'Cancel this day and every later day from the same roster entry?\')">' . csrf_field()
                   . '<input type="hidden" name="action" value="cancel"><input type="hidden" name="site_id" value="' . $siteId . '"><input type="hidden" name="week" value="' . e($week) . '">'
                   . '<input type="hidden" name="id" value="' . (int)$it['id'] . '"><input type="hidden" name="scope" value="series">'
                   . '<button class="btn link" type="submit">Cancel this and later days</button></form>';
            }
            echo '</span>';
        }
        echo '</div>';
    }
    echo '</div>';
}

echo '<script>(function(){Array.prototype.forEach.call(document.querySelectorAll("[data-auto]"),function(el){el.addEventListener("change",function(){el.form.submit()})})})();</script>';
page_footer();
