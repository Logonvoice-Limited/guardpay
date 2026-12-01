<?php
// Run: php tests/invitations_test.php
// Covers the pure helpers only (no database needed). The database functions are
// exercised through the pages in the next steps.
require __DIR__ . '/../src/invitations.php';

$fail = 0;
function check(string $label, $actual, $expected): void {
    global $fail;
    $ok = ($actual === $expected);
    echo ($ok ? 'PASS' : 'FAIL') . "  {$label}" . ($ok ? '' : '  expected ' . json_encode($expected) . ' got ' . json_encode($actual)) . "\n";
    if (!$ok) $fail++;
}

// Tokens
$t1 = invitation_new_token(); $t2 = invitation_new_token();
check('token is 64 chars',            strlen($t1), 64);
check('token passes shape check',     invitation_token_shape_ok($t1), true);
check('two tokens differ',            $t1 !== $t2, true);
check('hash is 64 hex chars',         preg_match('/^[a-f0-9]{64}$/', invitation_hash($t1)) === 1, true);
check('hash is not the token',        invitation_hash($t1) !== $t1, true);
check('hash is stable',               invitation_hash($t1), invitation_hash($t1));
check('hash known value',             invitation_hash('abc'), 'ba7816bf8f01cfea414140de5dae2223b00361a396177a9cb410ff61f20015ad');
check('shape: too short',             invitation_token_shape_ok('abc'), false);
check('shape: uppercase rejected',    invitation_token_shape_ok(strtoupper($t1)), false);
check('shape: non-hex rejected',      invitation_token_shape_ok(str_repeat('g', 64)), false);
check('shape: sql junk rejected',     invitation_token_shape_ok("' OR 1=1 --"), false);

// Usernames
check('normalize',                    invitation_normalize_username('  Kwame.M  '), 'kwame.m');
check('username ok',                  invitation_username_error('kwame.m'), null);
check('username ok digits first',     invitation_username_error('7guard'), null);
check('username too short',           invitation_username_error('ab') !== null, true);
check('username 30 chars ok',         invitation_username_error(str_repeat('a', 30)), null);
check('username 31 chars rejected',   invitation_username_error(str_repeat('a', 31)) !== null, true);
check('username with @ rejected',     invitation_username_error('a@b.com') !== null, true);
check('username with space rejected', invitation_username_error('kwame m') !== null, true);
check('username leading dot rejected',invitation_username_error('.kwame') !== null, true);
check('username uppercase rejected',  invitation_username_error('Kwame') !== null, true);

// Passwords
check('password ok',                  invitation_password_error('longenough1'), null);
check('password 7 chars rejected',    invitation_password_error('1234567') !== null, true);
check('password 8 chars ok',          invitation_password_error('12345678'), null);
check('password 72 bytes ok',         invitation_password_error(str_repeat('a', 72)), null);
check('password 73 bytes rejected',   invitation_password_error(str_repeat('a', 73)) !== null, true);
check('password = username rejected', invitation_password_error('kwamemensah', 'kwamemensah') !== null, true);

// PIN
check('pin blank ok',                 invitation_pin_error(''), null);
check('pin 4 digits ok',              invitation_pin_error('0427'), null);
check('pin 3 digits rejected',        invitation_pin_error('123') !== null, true);
check('pin 5 digits rejected',        invitation_pin_error('12345') !== null, true);
check('pin letters rejected',         invitation_pin_error('12a4') !== null, true);

echo $fail === 0 ? "\nAll passed.\n" : "\n{$fail} FAILED.\n";
exit($fail === 0 ? 0 : 1);
