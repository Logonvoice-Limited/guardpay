<?php
// Run: php tests/registration_codes_test.php
// Covers the pure helpers only (no database needed). The database functions are
// exercised through codes.php, join.php and approvals.php.
require __DIR__ . '/../src/registration_codes.php';

$fail = 0;
function check(string $label, $actual, $expected): void {
    global $fail;
    $ok = ($actual === $expected);
    echo ($ok ? 'PASS' : 'FAIL') . "  {$label}" . ($ok ? '' : '  expected ' . json_encode($expected) . ' got ' . json_encode($actual)) . "\n";
    if (!$ok) $fail++;
}

// Generating
$c1 = reg_code_generate(); $c2 = reg_code_generate();
check('code is 8 chars',                strlen($c1), 8);
check('code passes shape check',        reg_code_shape_ok($c1), true);
check('two codes differ',               $c1 !== $c2, true);
$allOk = true;
for ($i = 0; $i < 500; $i++) {
    $c = reg_code_generate();
    if (!reg_code_shape_ok($c) || strpbrk($c, '01ILO') !== false) { $allOk = false; break; }
}
check('500 codes: valid, no 0 1 I L O', $allOk, true);

// Normalizing what a person types
check('normalize: dash and case',       reg_code_normalize('abcd-2345'), 'ABCD2345');
check('normalize: spaces',              reg_code_normalize('  abcd 2345 '), 'ABCD2345');
check('normalize: junk stripped',       reg_code_normalize("ab'cd;2345--"), 'ABCD2345');
check('normalize: empty',               reg_code_normalize(''), '');

// Shape
check('shape ok',                       reg_code_shape_ok('ABCD2345'), true);
check('shape: too short',               reg_code_shape_ok('ABCD234'), false);
check('shape: too long',                reg_code_shape_ok('ABCD23456'), false);
check('shape: lowercase rejected',      reg_code_shape_ok('abcd2345'), false);
check('shape: letter O rejected',       reg_code_shape_ok('ABCDO345'), false);
check('shape: digit 0 rejected',        reg_code_shape_ok('ABCD0345'), false);
check('shape: digit 1 rejected',        reg_code_shape_ok('ABCD1345'), false);
check('shape: sql junk rejected',       reg_code_shape_ok("' OR 1=1 --"), false);

// Hash, display and hint
check('hash known value',               reg_code_hash('ABCD2345'), 'cc0f0b79171cccb0e9fd880ac8ea0283dc78e03852dc7b04a92e8392409c8b98');
check('hash is 64 hex chars',           preg_match('/^[a-f0-9]{64}$/', reg_code_hash('ABCD2345')) === 1, true);
check('hash differs from bare sha256',  reg_code_hash('ABCD2345') !== hash('sha256', 'ABCD2345'), true);
check('format',                         reg_code_format('ABCD2345'), 'ABCD-2345');
check('format then normalize',          reg_code_normalize(reg_code_format('ABCD2345')), 'ABCD2345');
check('hint is first 2 chars',          reg_code_hint('ABCD2345'), 'AB');

// Phone numbers
check('phone local ok',                 reg_code_phone_ok('024 123 4567'), true);
check('phone international ok',         reg_code_phone_ok('+233241234567'), true);
check('phone with brackets ok',         reg_code_phone_ok('(024) 123-4567'), true);
check('phone too short',                reg_code_phone_ok('12345'), false);
check('phone letters rejected',         reg_code_phone_ok('024abc4567'), false);
check('phone blank rejected',           reg_code_phone_ok(''), false);
check('phone 31 chars rejected',        reg_code_phone_ok(str_repeat('1', 31)), false);

echo $fail === 0 ? "\nAll passed.\n" : "\n{$fail} FAILED.\n";
exit($fail === 0 ? 0 : 1);
