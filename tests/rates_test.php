<?php
// Run: php tests/rates_test.php
require __DIR__ . '/../src/rates.php';

$fail = 0;
function check(string $label, $actual, $expected): void {
    global $fail;
    $ok = ($actual === $expected);
    echo ($ok ? 'PASS' : 'FAIL') . "  {$label}" . ($ok ? '' : '  expected ' . json_encode($expected) . ' got ' . json_encode($actual)) . "\n";
    if (!$ok) $fail++;
}

// Rate precedence: guard > task > site > role > default
check('guard override wins',      resolve_rate(90.0, 80.0, 70.0, 60.0, 50.0), ['rate' => 90.0, 'source' => 'guard']);
check('task beats site/role',     resolve_rate(null, 80.0, 70.0, 60.0, 50.0), ['rate' => 80.0, 'source' => 'task']);
check('site beats role',          resolve_rate(null, null, 70.0, 60.0, 50.0), ['rate' => 70.0, 'source' => 'site']);
check('role beats default',       resolve_rate(null, null, null, 60.0, 50.0), ['rate' => 60.0, 'source' => 'role']);
check('falls back to default',    resolve_rate(null, null, null, null, 50.0), ['rate' => 50.0, 'source' => 'default']);
check('zero is a real rate',      resolve_rate(0.0, 80.0, null, null, 50.0),  ['rate' => 0.0, 'source' => 'guard']);

// Earnings
check('present = full',           compute_earned('present', 100.0, 50.0), 100.0);
check('late at 100% = full',      compute_earned('late', 100.0, 100.0), 100.0);
check('late at 50% = half',       compute_earned('late', 100.0, 50.0), 50.0);
check('late rounding',            compute_earned('late', 33.33, 50.0), 16.67);
check('absent = 0',               compute_earned('absent', 100.0, 100.0), 0.0);
check('off = 0',                  compute_earned('off', 100.0, 100.0), 0.0);

try { compute_earned('bogus', 1.0, 100.0); check('unknown status throws', false, true); }
catch (InvalidArgumentException $e) { check('unknown status throws', true, true); }

check('nullable_float null',      nullable_float(null), null);
check('nullable_float empty',     nullable_float(''), null);
check('nullable_float "0.00"',    nullable_float('0.00'), 0.0);

echo $fail ? "\n{$fail} FAILED\n" : "\nAll passed\n";
exit($fail ? 1 : 0);
