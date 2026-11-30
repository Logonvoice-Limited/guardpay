<?php
require __DIR__ . '/../src/bootstrap.php';
$user = require_admin();
$cid  = (int)$user['company_id'];
$pdo  = db();

$period = valid_period($_GET['m'] ?? '');
$type   = ($_GET['type'] ?? '') === 'detail' ? 'detail' : 'summary';
if (!$period) {
    http_response_code(400);
    exit('Invalid month.');
}
[$from, $to] = period_range($period);

header('Content-Type: text/csv; charset=utf-8');
header('Content-Disposition: attachment; filename="payroll-' . $type . '-' . $period . '.csv"');

$out = fopen('php://output', 'w');
fwrite($out, "\xEF\xBB\xBF"); // UTF-8 BOM so Excel reads names correctly

if ($type === 'summary') {
    fputcsv($out, ['Guard', 'Site', 'Present', 'Late', 'Absent', 'Off', 'Earned']);
    $st = $pdo->prepare(
        "SELECT g.name, s.name AS site_name,
                COALESCE(SUM(a.status = 'present'), 0) AS p, COALESCE(SUM(a.status = 'late'), 0) AS l,
                COALESCE(SUM(a.status = 'absent'), 0) AS ab, COALESCE(SUM(a.status = 'off'), 0) AS o,
                COALESCE(SUM(a.earned), 0) AS total
         FROM guards g
         JOIN attendance a ON a.guard_id = g.id AND a.work_date BETWEEN ? AND ?
         LEFT JOIN sites s ON s.id = g.site_id
         WHERE g.company_id = ?
         GROUP BY g.id, g.name, s.name ORDER BY g.name"
    );
    $st->execute([$from, $to, $cid]);
    foreach ($st as $r) {
        fputcsv($out, [csv_safe($r['name']), csv_safe($r['site_name'] ?? ''), (int)$r['p'], (int)$r['l'], (int)$r['ab'], (int)$r['o'], number_format((float)$r['total'], 2, '.', '')]);
    }
} else {
    fputcsv($out, ['Date', 'Guard', 'Site', 'Task', 'Status', 'Rate', 'Earned', 'Marked by', 'Note']);
    $st = $pdo->prepare(
        'SELECT a.work_date, g.name AS guard, s.name AS site_name, t.name AS task_name, a.status,
                a.rate_snapshot, a.earned, u.name AS marker, a.note
         FROM attendance a
         JOIN guards g ON g.id = a.guard_id
         JOIN sites s ON s.id = a.site_id
         LEFT JOIN tasks t ON t.id = a.task_id
         JOIN users u ON u.id = a.marked_by
         WHERE a.company_id = ? AND a.work_date BETWEEN ? AND ?
         ORDER BY a.work_date, g.name'
    );
    $st->execute([$cid, $from, $to]);
    foreach ($st as $r) {
        fputcsv($out, [
            $r['work_date'], csv_safe($r['guard']), csv_safe($r['site_name']), csv_safe($r['task_name'] ?? ''),
            $r['status'], number_format((float)$r['rate_snapshot'], 2, '.', ''), number_format((float)$r['earned'], 2, '.', ''),
            csv_safe($r['marker']), csv_safe($r['note'] ?? ''),
        ]);
    }
}
fclose($out);
