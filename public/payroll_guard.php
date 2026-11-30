<?php
require __DIR__ . '/../src/bootstrap.php';
$user = require_admin();
$cid  = (int)$user['company_id'];
$pdo  = db();

$guardId = (int)($_GET['id'] ?? 0);
$period  = valid_period($_GET['m'] ?? '') ?? date('Y-m');
[$from, $to] = period_range($period);

$st = $pdo->prepare('SELECT * FROM guards WHERE id = ? AND company_id = ?');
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

page_header($guard['name'] . ' · ' . $period, $user);
echo '<p><a href="payroll.php?m=' . e($period) . '">&larr; Back to payroll</a></p>';

if (!$rows) {
    echo '<p class="muted">No records this month.</p>';
} else {
    $total = 0.0;
    echo '<div class="table-wrap"><table><thead><tr><th>Date</th><th>Site</th><th>Task</th><th>Status</th><th class="num">Rate</th><th class="num">Earned</th><th>Marked by</th><th>Note</th></tr></thead><tbody>';
    foreach ($rows as $r) {
        $total += (float)$r['earned'];
        echo '<tr><td>' . e($r['work_date']) . '</td><td>' . e($r['site_name']) . '</td><td>' . e($r['task_name'] ?? '-') . '</td>';
        echo '<td><span class="pill ' . e($r['status']) . '">' . e(status_label($r['status'])) . '</span></td>';
        echo '<td class="num">' . e(money($r['rate_snapshot'])) . '</td><td class="num">' . e(money($r['earned'])) . '</td>';
        echo '<td>' . e($r['marker']) . ($r['editor'] ? '<br><span class="muted">edited by ' . e($r['editor']) . ' ' . e($r['updated_at']) . '</span>' : '') . '</td>';
        echo '<td>' . e($r['note'] ?? '') . '</td></tr>';
    }
    echo '</tbody><tfoot><tr><td colspan="5">Total</td><td class="num">' . e(money($total)) . '</td><td colspan="2"></td></tr></tfoot></table></div>';
}
page_footer();
