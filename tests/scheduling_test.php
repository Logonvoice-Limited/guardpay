<?php
// Run: php tests/scheduling_test.php
// Covers the pure helpers only (no database needed): time handling, night shifts that cross
// midnight, overlap, shift form validation and date expansion for repeating rosters.
// The database functions are exercised through shifts.php, guard_sites.php and roster.php.
require __DIR__ . '/../src/helpers.php';
require __DIR__ . '/../src/scheduling.php';

date_default_timezone_set('Africa/Accra');

$fail = 0;
function check(string $label, $actual, $expected): void {
    global $fail;
    $ok = ($actual === $expected);
    echo ($ok ? 'PASS' : 'FAIL') . "  {$label}" . ($ok ? '' : '  expected ' . json_encode($expected) . ' got ' . json_encode($actual)) . "\n";
    if (!$ok) $fail++;
}

// ---- Times of day ----
check('time: HH:MM',                 shift_time_normalize('07:00'), '07:00:00');
check('time: HH:MM:SS',              shift_time_normalize('22:30:15'), '22:30:15');
check('time: trims',                 shift_time_normalize(' 06:05 '), '06:05:00');
check('time: midnight',              shift_time_normalize('00:00'), '00:00:00');
check('time: 24:00 rejected',        shift_time_normalize('24:00'), null);
check('time: 7:00 (no zero) rejected', shift_time_normalize('7:00'), null);
check('time: minutes 60 rejected',   shift_time_normalize('07:60'), null);
check('time: blank rejected',        shift_time_normalize(''), null);
check('time: junk rejected',         shift_time_normalize("07:00'; DROP"), null);
check('time: null rejected',         shift_time_normalize(null), null);

// ---- Crossing midnight and length ----
check('day shift does not cross',    shift_crosses_midnight('07:00:00', '19:00:00'), false);
check('night shift crosses',         shift_crosses_midnight('22:00:00', '06:00:00'), true);
check('ends at midnight crosses',    shift_crosses_midnight('16:00:00', '00:00:00'), true);
check('starts at midnight does not', shift_crosses_midnight('00:00:00', '08:00:00'), false);
check('duration 12h day',            shift_duration_minutes('07:00:00', '19:00:00'), 720);
check('duration 8h night',           shift_duration_minutes('22:00:00', '06:00:00'), 480);
check('duration 8h to midnight',     shift_duration_minutes('16:00:00', '00:00:00'), 480);
check('duration equal is 0',         shift_duration_minutes('07:00:00', '07:00:00'), 0);
check('duration 23h59 crossing',     shift_duration_minutes('07:01:00', '07:00:00'), 1439);

// ---- Real timestamps ----
$tz  = new DateTimeZone('Africa/Accra');
$day = shift_window('2026-12-05', '07:00:00', '19:00:00', $tz);
check('window day: 12 hours',        $day['end'] - $day['start'], 12 * 3600);
$ngt = shift_window('2026-12-05', '22:00:00', '06:00:00', $tz);
check('window night: 8 hours',       $ngt['end'] - $ngt['start'], 8 * 3600);
check('window night ends next day',  date('Y-m-d H:i', $ngt['end']), '2026-12-06 06:00');
check('window night starts same day', date('Y-m-d H:i', $ngt['start']), '2026-12-05 22:00');
$mid = shift_window('2026-12-31', '22:00:00', '06:00:00', $tz);
check('window crosses year end',     date('Y-m-d H:i', $mid['end']), '2027-01-01 06:00');
$feb = shift_window('2028-02-28', '22:00:00', '06:00:00', $tz);
check('window crosses leap day',     date('Y-m-d', $feb['end']), '2028-02-29');
check('window invalid date',         shift_window('2026-02-30', '07:00:00', '19:00:00', $tz), null);
check('window garbage date',         shift_window('nope', '07:00:00', '19:00:00', $tz), null);

// A zone with daylight saving: shifts keep their clock times, and the length is the real elapsed time.
$ny  = new DateTimeZone('America/New_York');
$dst = shift_window('2026-03-07', '22:00:00', '06:00:00', $ny);   // US clocks go forward at 02:00 on 8 March 2026
check('window across DST: 7 real hours', $dst['end'] - $dst['start'], 7 * 3600);
$nor = shift_window('2026-03-09', '22:00:00', '06:00:00', $ny);   // a normal night after the change
check('window after DST: 8 real hours',  $nor['end'] - $nor['start'], 8 * 3600);

// ---- Overlap ----
$a = shift_window('2026-12-05', '22:00:00', '06:00:00', $tz);       // night of the 5th
$b = shift_window('2026-12-06', '06:00:00', '14:00:00', $tz);       // morning of the 6th: touches
$c = shift_window('2026-12-06', '05:00:00', '13:00:00', $tz);       // morning of the 6th: starts an hour early
$d = shift_window('2026-12-05', '07:00:00', '19:00:00', $tz);       // the day of the 5th: before the night
check('night then morning touching: ok', shift_windows_overlap($a, $b), false);
check('night then early morning overlaps', shift_windows_overlap($a, $c), true);
check('day then night same date: ok',    shift_windows_overlap($d, $a), false);
check('overlap is symmetric',            shift_windows_overlap($c, $a), true);
check('same window overlaps itself',     shift_windows_overlap($a, $a), true);
check('find overlap: none',              shift_find_overlap($a, [$b, $d]), null);
$hit = shift_find_overlap($a, [$d, $c + ['label' => 'Early']]);
check('find overlap: returns the match', $hit['label'] ?? null, 'Early');
check('find overlap: empty list',        shift_find_overlap($a, []), null);

// ---- Grace period ----
check('grace: shift value wins',     shift_effective_grace(5, 10), 5);
check('grace: zero is a real value', shift_effective_grace(0, 10), 0);
check('grace: blank uses company',   shift_effective_grace(null, 10), 10);

// ---- Labels ----
check('clock label morning',         shift_clock_label('07:00:00'), '7:00 AM');
check('clock label evening',         shift_clock_label('19:30:00'), '7:30 PM');
check('clock label midnight',        shift_clock_label('00:00:00'), '12:00 AM');
check('clock label noon',            shift_clock_label('12:00:00'), '12:00 PM');
check('range label day',             shift_range_label('07:00:00', '19:00:00'), '7:00 AM – 7:00 PM');
check('range label night',           shift_range_label('22:00:00', '06:00:00'), '10:00 PM – 6:00 AM (next day)');
check('range label accepts HH:MM',   shift_range_label('06:00', '14:00'), '6:00 AM – 2:00 PM');
check('duration label hours',        shift_duration_label(720), '12h');
check('duration label mixed',        shift_duration_label(510), '8h 30m');
check('duration label minutes',      shift_duration_label(45), '45m');

// ---- Series key ----
$k1 = shift_series_key(); $k2 = shift_series_key();
check('series key is 16 hex chars',  preg_match('/^[a-f0-9]{16}$/', $k1) === 1, true);
check('series keys differ',          $k1 !== $k2, true);

// ---- Shift form ----
$ok = shift_validate_input(['name' => ' Morning ', 'start_time' => '06:00', 'end_time' => '14:00', 'grace_minutes' => '10', 'break_minutes' => '30']);
check('form ok',                     $ok['ok'], true);
check('form trims the name',         $ok['values']['name'], 'Morning');
check('form normalizes times',       [$ok['values']['start_time'], $ok['values']['end_time']], ['06:00:00', '14:00:00']);
check('form grace and break',        [$ok['values']['grace_minutes'], $ok['values']['break_minutes']], [10, 30]);
$bl = shift_validate_input(['name' => 'Night', 'start_time' => '22:00', 'end_time' => '06:00', 'grace_minutes' => '', 'break_minutes' => '']);
check('form: night shift ok',        $bl['ok'], true);
check('form: blank grace is null',   $bl['values']['grace_minutes'], null);
check('form: blank break is 0',      $bl['values']['break_minutes'], 0);
check('form: grace 0 is kept',       shift_validate_input(['name' => 'A', 'start_time' => '06:00', 'end_time' => '14:00', 'grace_minutes' => '0'])['values']['grace_minutes'], 0);
check('form: name missing',          shift_validate_input(['name' => '  ', 'start_time' => '06:00', 'end_time' => '14:00'])['ok'], false);
check('form: name 80 ok',            shift_validate_input(['name' => str_repeat('a', 80), 'start_time' => '06:00', 'end_time' => '14:00'])['ok'], true);
check('form: name 81 rejected',      shift_validate_input(['name' => str_repeat('a', 81), 'start_time' => '06:00', 'end_time' => '14:00'])['ok'], false);
check('form: bad start',             shift_validate_input(['name' => 'A', 'start_time' => 'x', 'end_time' => '14:00'])['ok'], false);
check('form: missing end',           shift_validate_input(['name' => 'A', 'start_time' => '06:00'])['ok'], false);
check('form: same start and end',    shift_validate_input(['name' => 'A', 'start_time' => '06:00', 'end_time' => '06:00'])['ok'], false);
check('form: grace 120 ok',          shift_validate_input(['name' => 'A', 'start_time' => '06:00', 'end_time' => '14:00', 'grace_minutes' => '120'])['ok'], true);
check('form: grace 121 rejected',    shift_validate_input(['name' => 'A', 'start_time' => '06:00', 'end_time' => '14:00', 'grace_minutes' => '121'])['ok'], false);
check('form: grace negative',        shift_validate_input(['name' => 'A', 'start_time' => '06:00', 'end_time' => '14:00', 'grace_minutes' => '-5'])['ok'], false);
check('form: grace letters',         shift_validate_input(['name' => 'A', 'start_time' => '06:00', 'end_time' => '14:00', 'grace_minutes' => '5m'])['ok'], false);
check('form: grace decimal',         shift_validate_input(['name' => 'A', 'start_time' => '06:00', 'end_time' => '14:00', 'grace_minutes' => '2.5'])['ok'], false);
check('form: grace huge number',     shift_validate_input(['name' => 'A', 'start_time' => '06:00', 'end_time' => '14:00', 'grace_minutes' => '99999999999'])['ok'], false);
check('form: break 240 ok',          shift_validate_input(['name' => 'A', 'start_time' => '06:00', 'end_time' => '22:00', 'break_minutes' => '240'])['ok'], true);
check('form: break 241 rejected',    shift_validate_input(['name' => 'A', 'start_time' => '06:00', 'end_time' => '22:00', 'break_minutes' => '241'])['ok'], false);
check('form: break as long as shift', shift_validate_input(['name' => 'A', 'start_time' => '06:00', 'end_time' => '07:00', 'break_minutes' => '60'])['ok'], false);
check('form: break just under shift', shift_validate_input(['name' => 'A', 'start_time' => '06:00', 'end_time' => '07:00', 'break_minutes' => '59'])['ok'], true);
check('form: night break uses real length', shift_validate_input(['name' => 'A', 'start_time' => '22:00', 'end_time' => '06:00', 'break_minutes' => '60'])['ok'], true);

// ---- Expanding dates for a repeating roster ----
$one = shift_expand_dates('2026-12-07', '2026-12-07');
check('expand: single day',          $one['dates'] ?? null, ['2026-12-07']);
$wk = shift_expand_dates('2026-12-07', '2026-12-13');             // Monday to Sunday
check('expand: a week, every day',   count($wk['dates'] ?? []), 7);
$wd = shift_expand_dates('2026-12-07', '2026-12-20', [1, 2, 3, 4, 5]);   // two weeks, weekdays
check('expand: two weeks weekdays',  count($wd['dates'] ?? []), 10);
check('expand: first is Monday',     $wd['dates'][0] ?? null, '2026-12-07');
check('expand: weekend skipped',     in_array('2026-12-12', $wd['dates'] ?? [], true), false);
$ws = shift_expand_dates('2026-12-07', '2026-12-20', ['6', '7']);        // strings from a form post
check('expand: string weekdays',     $ws['dates'] ?? null, ['2026-12-12', '2026-12-13', '2026-12-19', '2026-12-20']);
check('expand: keeps order',         $ws['dates'] === ['2026-12-12', '2026-12-13', '2026-12-19', '2026-12-20'], true);
$ye = shift_expand_dates('2026-12-30', '2027-01-02');
check('expand: crosses year end',    $ye['dates'] ?? null, ['2026-12-30', '2026-12-31', '2027-01-01', '2027-01-02']);
check('expand: 93 days ok',          shift_expand_dates('2026-12-01', '2027-03-03')['ok'], true);
check('expand: 94 days rejected',    shift_expand_dates('2026-12-01', '2027-03-04')['ok'], false);
check('expand: end before start',    shift_expand_dates('2026-12-10', '2026-12-09')['ok'], false);
check('expand: bad from',            shift_expand_dates('2026-13-01', '2026-12-09')['ok'], false);
check('expand: bad to',              shift_expand_dates('2026-12-01', 'soon')['ok'], false);
check('expand: weekday 0 rejected',  shift_expand_dates('2026-12-07', '2026-12-13', [0])['ok'], false);
check('expand: weekday 8 rejected',  shift_expand_dates('2026-12-07', '2026-12-13', [8])['ok'], false);
check('expand: weekday junk',        shift_expand_dates('2026-12-07', '2026-12-13', ['mon'])['ok'], false);
check('expand: no matching day',     shift_expand_dates('2026-12-07', '2026-12-08', [6])['ok'], false);
check('expand: leap day included',   in_array('2028-02-29', shift_expand_dates('2028-02-27', '2028-03-01')['dates'] ?? [], true), true);

echo "\n" . ($fail === 0 ? 'All passed.' : "{$fail} FAILED.") . "\n";
exit($fail === 0 ? 0 : 1);
