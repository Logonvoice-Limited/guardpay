<?php
require __DIR__ . '/../src/bootstrap.php';
$user = require_admin();
$cid  = (int)$user['company_id'];
$pdo  = db();

$period = valid_period($_POST['m'] ?? $_GET['m'] ?? '') ?? date('Y-m');
[$from, $to] = period_range($period);
$curPeriod = date('Y-m');

if (is_post()) {
    csrf_check();
    $action = $_POST['action'] ?? '';
    if ($action === 'lock') {
        $pdo->prepare('INSERT IGNORE INTO payroll_months (company_id, period, locked_by) VALUES (?, ?, ?)')
            ->execute([$cid, $period, (int)$user['id']]);
        flash('success', date('F Y', strtotime($from)) . ' is now closed. Attendance for that month can no longer be changed.');
    } elseif ($action === 'unlock') {
        $pdo->prepare('DELETE FROM payroll_months WHERE company_id = ? AND period = ?')->execute([$cid, $period]);
        flash('success', date('F Y', strtotime($from)) . ' reopened. Attendance for that month can be changed again.');
    }
    redirect('payroll.php?m=' . $period);
}

$st = $pdo->prepare(
    'SELECT pm.locked_at, u.name AS locked_by_name
     FROM payroll_months pm JOIN users u ON u.id = pm.locked_by
     WHERE pm.company_id = ? AND pm.period = ?'
);
$st->execute([$cid, $period]);
$lock = $st->fetch();

$st = $pdo->prepare(
    "SELECT g.id, g.name, s.name AS site_name,
            COALESCE(SUM(a.status = 'present'), 0) AS present_days,
            COALESCE(SUM(a.status = 'late'), 0)    AS late_days,
            COALESCE(SUM(a.status = 'absent'), 0)  AS absent_days,
            COALESCE(SUM(a.status = 'off'), 0)     AS off_days,
            COALESCE(SUM(a.earned), 0)             AS total
     FROM guards g
     JOIN attendance a ON a.guard_id = g.id AND a.work_date BETWEEN ? AND ?
     LEFT JOIN sites s ON s.id = g.site_id
     WHERE g.company_id = ?
     GROUP BY g.id, g.name, s.name
     ORDER BY g.name"
);
$st->execute([$from, $to, $cid]);
$rows = $st->fetchAll();

$prev = (new DateTime($from))->modify('-1 month')->format('Y-m');
$next = (new DateTime($from))->modify('+1 month')->format('Y-m');
$monthName = date('F Y', strtotime($from));

page_header('Payroll', $user, ['subtitle' => 'Review earnings, export the numbers, then close the month so attendance can\'t change after pay day.']);

// ---- Month navigation ----
echo '<form method="get" class="card row-form daynav">';
echo '<a class="btn secondary" href="payroll.php?m=' . e($prev) . '" aria-label="Previous month">&larr;</a>';
echo '<input type="month" name="m" value="' . e($period) . '" aria-label="Month" data-auto>';
echo '<a class="btn secondary" href="payroll.php?m=' . e($next) . '" aria-label="Next month">&rarr;</a>';
if ($period !== $curPeriod) {
    echo '<a class="btn link" href="payroll.php?m=' . e($curPeriod) . '">This month</a>';
}
echo '<button class="btn secondary" type="button" onclick="window.print()">Print</button>';
echo '</form>';

// ---- Lock status ----
if ($lock) {
    echo '<div class="flash success">Closed by ' . e($lock['locked_by_name']) . ' on ' . e(date('j M Y', strtotime((string)$lock['locked_at']))) . '. This month is locked.</div>';
}

// ---- Summary tiles ----
if ($rows) {
    $tot = ['present_days' => 0, 'late_days' => 0, 'absent_days' => 0, 'off_days' => 0, 'total' => 0.0];
    foreach ($rows as $r) {
        foreach ($tot as $k => $_) {
            $tot[$k] += (float)$r[$k];
        }
    }
    echo '<div class="tally tally-month">';
    echo '<div class="earned"><span class="n">' . e(money($tot['total'])) . '</span><span class="l">Total earned · ' . e($monthName) . '</span></div>';
    echo '<div class="present"><span class="n">' . (int)$tot['present_days'] . '</span><span class="l">Present days</span></div>';
    echo '<div class="late"><span class="n">' . (int)$tot['late_days'] . '</span><span class="l">Late days</span></div>';
    echo '<div class="absent"><span class="n">' . (int)$tot['absent_days'] . '</span><span class="l">Absent days</span></div>';
    echo '<div class="off"><span class="n">' . (int)$tot['off_days'] . '</span><span class="l">Off days</span></div>';
    echo '</div>';
}

// ---- Table ----
if (!$rows) {
    echo '<div class="card"><p class="empty" style="margin:0">No attendance has been recorded for ' . e($monthName) . ' yet.</p>'
       . '<p style="margin:.6rem 0 0"><a class="btn" href="register_day.php?date=' . e($to) . '">Open the daily register</a></p></div>';
} else {
    echo '<div class="table-wrap"><table><thead><tr><th>Guard</th><th>Site</th>';
    echo '<th class="num">Present</th><th class="num">Late</th><th class="num">Absent</th><th class="num">Off</th><th class="num">Earned</th>';
    echo '</tr></thead><tbody>';
    foreach ($rows as $r) {
        echo '<tr><td><a href="payroll_guard.php?id=' . (int)$r['id'] . '&m=' . e($period) . '">' . e($r['name']) . '</a></td>';
        echo '<td>' . e($r['site_name'] ?? '-') . '</td>';
        echo '<td class="num"><span class="pill present">' . (int)$r['present_days'] . '</span></td>';
        echo '<td class="num"><span class="pill late">' . (int)$r['late_days'] . '</span></td>';
        echo '<td class="num"><span class="pill absent">' . (int)$r['absent_days'] . '</span></td>';
        echo '<td class="num"><span class="pill off">' . (int)$r['off_days'] . '</span></td>';
        echo '<td class="num"><strong>' . e(money($r['total'])) . '</strong></td></tr>';
    }
    echo '</tbody><tfoot><tr><td colspan="2">Total</td>';
    echo '<td class="num">' . (int)$tot['present_days'] . '</td><td class="num">' . (int)$tot['late_days'] . '</td>';
    echo '<td class="num">' . (int)$tot['absent_days'] . '</td><td class="num">' . (int)$tot['off_days'] . '</td>';
    echo '<td class="num">' . e(money($tot['total'])) . '</td></tr></tfoot></table></div>';

    // ---- Export / pay actions ----
    echo '<div class="actionbar"><div class="livetally"><span>Ready to pay <b>' . e(money($tot['total'])) . '</b> to <b>' . count($rows) . '</b> guard' . (count($rows) === 1 ? '' : 's') . '</span></div>';
    echo '<div class="row-form">';
    echo '<a class="btn secondary" href="payroll_export.php?m=' . e($period) . '&type=summary">Summary CSV</a>';
    echo '<a class="btn secondary" href="payroll_export.php?m=' . e($period) . '&type=detail">Daily detail CSV</a>';
    echo '</div></div>';
}

// ---- Close / reopen ----
echo '<form method="post" class="card">' . csrf_field() . '<input type="hidden" name="m" value="' . e($period) . '">';
if ($lock) {
    echo '<input type="hidden" name="action" value="unlock">';
    echo '<div class="card-head"><h2 style="margin:0">Reopen ' . e($monthName) . '</h2><span class="pill closed">Closed</span></div>';
    echo '<p class="muted" style="margin:0 0 .8rem">Only reopen a month if a correction is genuinely needed after pay day. Supervisors and admins will be able to change attendance again.</p>';
    echo '<button class="btn danger" type="submit" onclick="return confirm(\'Reopen ' . e($monthName) . '?\')">Reopen month</button>';
} else {
    echo '<input type="hidden" name="action" value="lock">';
    echo '<div class="card-head"><h2 style="margin:0">Close ' . e($monthName) . '</h2>' . ($rows ? '<span class="pill open">Still open</span>' : '') . '</div>';
    echo '<p class="muted" style="margin:0 0 .8rem">Check the numbers above and the CSV files, then close the month. Closing locks its attendance so nothing changes after salaries are paid.</p>';
    echo '<button class="btn" type="submit" ' . ($rows ? '' : 'disabled ') . 'onclick="return confirm(\'Close ' . e($monthName) . '? Attendance for this month will be locked.\')">Close month</button>';
}
echo '</form>';
page_footer();
