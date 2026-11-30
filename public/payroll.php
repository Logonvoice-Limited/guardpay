<?php
require __DIR__ . '/../src/bootstrap.php';
$user = require_admin();
$cid  = (int)$user['company_id'];
$pdo  = db();

$period = valid_period($_POST['m'] ?? $_GET['m'] ?? '') ?? date('Y-m');
[$from, $to] = period_range($period);

if (is_post()) {
    csrf_check();
    $action = $_POST['action'] ?? '';
    if ($action === 'lock') {
        $pdo->prepare('INSERT IGNORE INTO payroll_months (company_id, period, locked_by) VALUES (?, ?, ?)')
            ->execute([$cid, $period, (int)$user['id']]);
        flash('success', "{$period} is now closed. Attendance for that month can no longer be changed.");
    } elseif ($action === 'unlock') {
        $pdo->prepare('DELETE FROM payroll_months WHERE company_id = ? AND period = ?')->execute([$cid, $period]);
        flash('success', "{$period} reopened. Attendance for that month can be changed again.");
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

page_header('Payroll', $user);

echo '<form method="get" class="card row-form">';
echo '<a class="btn secondary" href="payroll.php?m=' . e($prev) . '">&larr;</a>';
echo '<input type="month" name="m" value="' . e($period) . '">';
echo '<button class="btn secondary" type="submit">Show</button>';
echo '<a class="btn secondary" href="payroll.php?m=' . e($next) . '">&rarr;</a></form>';

if ($lock) {
    echo '<div class="flash info">Closed by ' . e($lock['locked_by_name']) . ' on ' . e($lock['locked_at']) . '.</div>';
}

if (!$rows) {
    echo '<p class="muted">No attendance has been recorded for ' . e($period) . '.</p>';
} else {
    $tot = ['present_days' => 0, 'late_days' => 0, 'absent_days' => 0, 'off_days' => 0, 'total' => 0.0];
    echo '<div class="table-wrap"><table><thead><tr><th>Guard</th><th>Site</th>';
    echo '<th class="num">Present</th><th class="num">Late</th><th class="num">Absent</th><th class="num">Off</th><th class="num">Earned</th>';
    echo '</tr></thead><tbody>';
    foreach ($rows as $r) {
        foreach ($tot as $k => $_) {
            $tot[$k] += (float)$r[$k];
        }
        echo '<tr><td><a href="payroll_guard.php?id=' . (int)$r['id'] . '&m=' . e($period) . '">' . e($r['name']) . '</a></td>';
        echo '<td>' . e($r['site_name'] ?? '-') . '</td>';
        echo '<td class="num">' . (int)$r['present_days'] . '</td><td class="num">' . (int)$r['late_days'] . '</td>';
        echo '<td class="num">' . (int)$r['absent_days'] . '</td><td class="num">' . (int)$r['off_days'] . '</td>';
        echo '<td class="num">' . e(money($r['total'])) . '</td></tr>';
    }
    echo '</tbody><tfoot><tr><td colspan="2">Total</td>';
    echo '<td class="num">' . (int)$tot['present_days'] . '</td><td class="num">' . (int)$tot['late_days'] . '</td>';
    echo '<td class="num">' . (int)$tot['absent_days'] . '</td><td class="num">' . (int)$tot['off_days'] . '</td>';
    echo '<td class="num">' . e(money($tot['total'])) . '</td></tr></tfoot></table></div>';

    echo '<p><a class="btn secondary" href="payroll_export.php?m=' . e($period) . '&type=summary">Download summary (CSV)</a> ';
    echo '<a class="btn secondary" href="payroll_export.php?m=' . e($period) . '&type=detail">Download daily detail (CSV)</a></p>';
}

echo '<form method="post" class="card">' . csrf_field() . '<input type="hidden" name="m" value="' . e($period) . '">';
if ($lock) {
    echo '<input type="hidden" name="action" value="unlock">';
    echo '<p class="muted">Reopening lets admins change this month\'s attendance again.</p>';
    echo '<button class="btn danger" type="submit" onclick="return confirm(\'Reopen ' . e($period) . '?\')">Reopen month</button>';
} else {
    echo '<input type="hidden" name="action" value="lock">';
    echo '<p class="muted">Closing a month locks its attendance so nothing changes after salaries are paid.</p>';
    echo '<button class="btn" type="submit" onclick="return confirm(\'Close ' . e($period) . '? Attendance for this month will be locked.\')">Close month</button>';
}
echo '</form>';
page_footer();
