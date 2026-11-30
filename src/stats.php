<?php
declare(strict_types=1);

/**
 * Attendance counting shared by Payroll and Reports.
 */

/** Whole days from $from to $to, both included. 0 if $to is before $from. */
function days_inclusive(string $from, string $to): int
{
    if ($to < $from) {
        return 0;
    }
    $a = new DateTime($from);
    $b = new DateTime($to);
    return (int)$a->diff($b)->days + 1;
}

/**
 * "Not marked" days: for each ACTIVE guard, the days in [from, to] that have already passed,
 * fall on or after the day the guard was added, and have no attendance record.
 * A gap in the register is a gap in someone's pay, so these are worth showing.
 *
 * @return array<int, array{site_id: int, n: int}>  guard_id => unmarked day count (only guards with n > 0)
 */
function unmarked_by_guard(PDO $pdo, int $companyId, string $from, string $to, ?int $siteId = null, ?int $guardId = null): array
{
    $last = min($to, date('Y-m-d'));
    if ($last < $from) {
        return [];
    }

    $sql    = 'SELECT id, site_id, created_at FROM guards WHERE company_id = ? AND active = 1';
    $params = [$companyId];
    if ($siteId !== null) {
        $sql .= ' AND site_id = ?';
        $params[] = $siteId;
    }
    if ($guardId !== null) {
        $sql .= ' AND id = ?';
        $params[] = $guardId;
    }
    $st = $pdo->prepare($sql);
    $st->execute($params);
    $guards = $st->fetchAll();
    if (!$guards) {
        return [];
    }

    $st = $pdo->prepare(
        'SELECT guard_id, COUNT(*) AS n FROM attendance
         WHERE company_id = ? AND work_date BETWEEN ? AND ? GROUP BY guard_id'
    );
    $st->execute([$companyId, $from, $last]);
    $marked = array_column($st->fetchAll(), 'n', 'guard_id');

    $out = [];
    foreach ($guards as $g) {
        $start    = max($from, substr((string)$g['created_at'], 0, 10));
        $expected = days_inclusive($start, $last);
        $n        = $expected - (int)($marked[$g['id']] ?? 0);
        if ($n > 0) {
            $out[(int)$g['id']] = ['site_id' => (int)$g['site_id'], 'n' => $n];
        }
    }
    return $out;
}

/** Share of worked days that were on time, as a whole percent. Null when nobody worked or was absent. */
function attendance_rate(int $present, int $late, int $absent): ?int
{
    $base = $present + $late + $absent;
    return $base > 0 ? (int)round(($present + $late) / $base * 100) : null;
}
