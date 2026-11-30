<?php
declare(strict_types=1);

/**
 * Pure pay logic (no database access), so it can be tested on its own.
 */

/**
 * Picks ONE daily rate, most specific rule first:
 * guard override > task > site > role > company default.
 * A null value means "no rate set at that level".
 *
 * @return array{rate: float, source: string}
 */
function resolve_rate(
    ?float $guardOverride,
    ?float $taskRate,
    ?float $siteRate,
    ?float $roleRate,
    float $companyDefault
): array {
    if ($guardOverride !== null) {
        return ['rate' => round($guardOverride, 2), 'source' => 'guard'];
    }
    if ($taskRate !== null) {
        return ['rate' => round($taskRate, 2), 'source' => 'task'];
    }
    if ($siteRate !== null) {
        return ['rate' => round($siteRate, 2), 'source' => 'site'];
    }
    if ($roleRate !== null) {
        return ['rate' => round($roleRate, 2), 'source' => 'role'];
    }
    return ['rate' => round($companyDefault, 2), 'source' => 'default'];
}

/**
 * Earning for one day.
 * present = 100%, late = company late_pay_percent, absent/off = 0.
 */
function compute_earned(string $status, float $rate, float $latePercent): float
{
    switch ($status) {
        case 'present':
            return round($rate, 2);
        case 'late':
            return round($rate * $latePercent / 100, 2);
        case 'absent':
        case 'off':
            return 0.0;
    }
    throw new InvalidArgumentException("Unknown status: {$status}");
}

/** Converts a DB value (string|null) to float|null. */
function nullable_float($v): ?float
{
    return ($v === null || $v === '') ? null : (float)$v;
}
