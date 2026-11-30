<?php
require __DIR__ . '/../src/bootstrap.php';
$user = require_admin();
$cid  = (int)$user['company_id'];
$pdo  = db();

$guardId = (int)($_GET['id'] ?? 0);
$period  = valid_period($_GET['m'] ?? '') ?? date('Y-m');
[$from, $to] = period_range($period);

$st = $pdo->prepare(
    'SELECT g.*, s.name AS site_name, r.name AS role_name
     FROM guards g
     LEFT JOIN sites s ON s.id = g.site_id
     LEFT JOIN roles r ON r.id = g.role_id
     WHERE g.id = ? AND g.company_id = ?'
);
$st->execute([$guardId, $cid]);
$guard = $st->fetch();
if (!$guard) {
    http_response_code(404);
    exit('Guard not found.');
}

$st = $pdo->prepare(
    'SELECT a.*, s.name AS site_name, t.name AS task_name, u.name AS marker, u2.name AS editor
     FROM attendance a
     JOIN sites s ON s.id = a.site_id
     LEFT JOIN tasks t ON t.id = a.task_id
     JOIN users u ON u.id = a.marked_by
     LEFT JOIN users u2 ON u2.id = a.updated_by
     WHERE a.guard_id = ? AND a.company_id = ? AND a.work_date BETWEEN ? AND ?
     ORDER BY a.work_date'
);
$st->execute([$guardId, $cid, $from, $to]);
$rows = $st->fetchAll();

$st = $pdo->prepare('SELECT pm.locked_at, u.name AS by_name FROM payroll_months pm JOIN users u ON u.id = pm.locked_by WHERE pm.company_id = ? AND pm.period = ?');
$st->execute([$cid, $period]);
$lock = $st->fetch();

$count = ['present' => 0, 'late' => 0, 'absent' => 0, 'off' => 0];
$total = 0.0;
foreach ($rows as $r) {
    $count[$r['status']]++;
    $total += (float)$r['earned'];
}

$prev = (new DateTime($from))->modify('-1 month')->format('Y-m');
$next = (new DateTime($from))->modify('+1 month')->format('Y-m');
$monthName = date('F Y', strtotime($from));
$self = 'payroll_guard.php?id=' . $guardId . '&m=';

page_header($guard['name'], $user, [
    'crumbs'   => [['Payroll', 'payroll.php'], [$guard['name']]],
    'subtitle' => trim(($guard['site_name'] ?? '') . ($guard['role_name'] ? ' · ' . $guard['role_name'] : '') . ' · ' . $monthName, ' ·'),
    'active'   => 'payroll.php',
]);

// ---- Month navigation ----
echo '<form method="get" class="card row-form daynav">';
echo '<input type="hidden" name="id" value="' . $guardId . '">';
echo '<a class="btn secondary" href="' . e($self . $prev) . '" aria-label="Previous month">&larr;</a>';
echo '<input type="month" name="m" value="' . e($period) . '" aria-label="Month" data-auto>';
echo '<a class="btn secondary" href="' . e($self . $next) . '" aria-label="Next month">&rarr;</a>';
if ($period !== date('Y-m')) {
    echo '<a class="btn link" href="' . e($self . date('Y-m')) . '">This month</a>';
}
echo '<button class="btn secondary" type="button" onclick="window.print()">Print</button>';
echo '</form>';

if ($lock) {
    echo '<div class="flash info">This month was closed by ' . e($lock['by_name']) . ' on ' . e(date('j M Y', strtotime((string)$lock['locked_at']))) . '.</div>';
}

// ---- Summary tiles ----
if ($rows) {
    echo '<div class="tally tally-month">';
    echo '<div class="earned"><span class="n">' . e(money($total)) . '</span><span class="l">Earned in ' . e($monthName) . '</span></div>';
    foreach (['present' => 'Present', 'late' => 'Late', 'absent' => 'Absent', 'off' => 'Off day'] as $k => $l) {
        echo '<div class="' . $k . '"><span class="n">' . (int)$count[$k] . '</span><span class="l">' . e($l) . '</span></div>';
    }
    echo '</div>';
}

// ---- Payslip table ----
if (!$rows) {
    echo '<div class="card"><p class="empty" style="margin:0">No records for ' . e($guard['name']) . ' in ' . e($monthName) . '.</p></div>';
} else {
    echo '<div class="table-wrap"><table><thead><tr><th>Date</th><th>Site</th><th>Task</th><th>Status</th><th class="num">Rate</th><th class="num">Earned</th><th>Marked by</th><th>Note</th></tr></thead><tbody>';
    foreach ($rows as $r) {
        echo '<tr><td>' . e(date('D j M', strtotime($r['work_date']))) . '</td><td>' . e($r['site_name']) . '</td><td>' . e($r['task_name'] ?? '-') . '</td>';
        echo '<td><span class="pill ' . e($r['status']) . '">' . e(status_label($r['status'])) . '</span></td>';
        echo '<td class="num">' . e(money($r['rate_snapshot'])) . '</td><td class="num"><strong>' . e(money($r['earned'])) . '</strong></td>';
        echo '<td>' . e($r['marker']) . ($r['editor'] ? '<br><span class="muted">edited by ' . e($r['editor']) . ' ' . e($r['updated_at']) . '</span>' : '') . '</td>';
        echo '<td>' . e($r['note'] ?? '') . '</td></tr>';
    }
    echo '</tbody><tfoot><tr><td colspan="5">Total</td><td class="num">' . e(money($total)) . '</td><td colspan="2"></td></tr></tfoot></table></div>';

    echo '<p class="muted">See this guard\'s full calendar with day-by-day amounts on their <a href="guard_calendar.php?id=' . $guardId . '&m=' . e($period) . '">calendar page</a>.</p>';
}
page_footer();
