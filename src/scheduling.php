<?php
declare(strict_types=1);

/**
 * Scheduling: a guard's sites, shift definitions and the roster.
 *
 * Requires migration 004_shifts.sql (and 001 to 003 before it).
 *
 * Rules this file enforces:
 *   - Two questions on every action, as everywhere else: WHAT may this user do (can()) and
 *     WHERE (can_access_site()). Every query is also limited to the actor's company.
 *   - A guard's sites are their HOME site (guards.site_id) plus the extra sites in guard_sites.
 *     Being linked to a site is NOT permission to work or clock in there: that needs a
 *     rostered shift assignment for that site and day (Phase 4 relies on this).
 *   - A shift belongs to one site for life. Its times are locked once anyone has been
 *     rostered on it, so history never changes under a payroll month. To change the times,
 *     create a new shift and deactivate the old one.
 *   - A shift crossing midnight (22:00 to 06:00) is ONE assignment dated by the day it
 *     starts. Overlap is decided on real timestamps, never on "same calendar day".
 *   - One assignment per guard per day (attendance and payroll are still one record per
 *     guard per day), and no two of a guard's shifts may overlap.
 *   - Assignments are cancelled, not deleted. Phase 4 must also refuse to cancel an
 *     assignment that already has a clock-in event.
 *   - Everything that changes data is written to the audit log.
 *
 * The write functions return ['ok' => bool, 'error' => string, ...] instead of throwing,
 * so pages can show the message directly. The top half of the file is pure (no database)
 * and is covered by tests/scheduling_test.php.
 */

const SHIFT_MAX_RANGE_DAYS = 93;    // longest span one "repeat" request may cover
const SHIFT_MAX_AHEAD_DAYS = 366;   // furthest ahead a guard may be rostered
const SHIFT_MAX_GRACE      = 120;   // minutes
const SHIFT_MAX_BREAK      = 240;   // minutes

/* ======================================================================================
 * Pure helpers (no database)
 * ==================================================================================== */

/** 'HH:MM' or 'HH:MM:SS' to 'HH:MM:SS', or null if it is not a valid time of day. */
function shift_time_normalize($raw): ?string
{
    if (preg_match('/^([01]\d|2[0-3]):([0-5]\d)(?::([0-5]\d))?$/', trim((string)$raw), $m) !== 1) {
        return null;
    }
    return $m[1] . ':' . $m[2] . ':' . ($m[3] ?? '00');
}

/** Minutes after midnight for a normalized time. */
function shift_minutes(string $time): int
{
    return ((int)substr($time, 0, 2)) * 60 + (int)substr($time, 3, 2);
}

/** True if the shift ends on the next day (end earlier than start). */
function shift_crosses_midnight(string $start, string $end): bool
{
    return shift_minutes($end) < shift_minutes($start);
}

/** Wall-clock length in minutes. 0 means start equals end, which is not a valid shift. */
function shift_duration_minutes(string $start, string $end): int
{
    $d = shift_minutes($end) - shift_minutes($start);
    return $d < 0 ? $d + 1440 : $d;
}

/**
 * The real start and end of a shift on a work date, as Unix timestamps.
 * The work date is the day the shift starts; a shift that crosses midnight ends the next day.
 * Returns null for an invalid date or time. Uses the app timezone unless one is given.
 *
 * @return array{start: int, end: int}|null
 */
function shift_window(string $workDate, string $start, string $end, ?DateTimeZone $tz = null): ?array
{
    $tz = $tz ?? new DateTimeZone(date_default_timezone_get());
    $s  = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $workDate . ' ' . $start, $tz);
    $e  = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $workDate . ' ' . $end, $tz);
    if ($s === false || $e === false || $s->format('Y-m-d') !== $workDate) {
        return null;
    }
    if (shift_minutes($end) <= shift_minutes($start)) {
        $e = $e->modify('+1 day');
    }
    return ['start' => $s->getTimestamp(), 'end' => $e->getTimestamp()];
}

/** Two windows overlap if each starts before the other ends. Touching ends do not overlap. */
function shift_windows_overlap(array $a, array $b): bool
{
    return $a['start'] < $b['end'] && $b['start'] < $a['end'];
}

/**
 * The first of $others that overlaps $window, or null.
 *
 * @param array{start:int,end:int} $window
 * @param array[] $others each with 'start' and 'end' (extra keys are returned untouched)
 */
function shift_find_overlap(array $window, array $others): ?array
{
    foreach ($others as $o) {
        if (shift_windows_overlap($window, $o)) {
            return $o;
        }
    }
    return null;
}

/** The grace period that applies: the shift's own, or the company default if it has none. */
function shift_effective_grace(?int $shiftGrace, int $companyDefault): int
{
    return $shiftGrace ?? $companyDefault;
}

/** '7:00 AM' from a time of day. */
function shift_clock_label(string $time): string
{
    $d = DateTimeImmutable::createFromFormat('!H:i:s', $time);
    return $d ? $d->format('g:i A') : $time;
}

/** '10:00 PM to 6:00 AM (next day)'. Uses an en dash, so it is for display only. */
function shift_range_label(string $start, string $end): string
{
    $s = shift_time_normalize($start) ?? $start;
    $e = shift_time_normalize($end) ?? $end;
    return shift_clock_label($s) . ' – ' . shift_clock_label($e)
        . (shift_crosses_midnight($s, $e) ? ' (next day)' : '');
}

/** '12h', '8h 30m', '45m'. */
function shift_duration_label(int $minutes): string
{
    $h = intdiv($minutes, 60);
    $m = $minutes % 60;
    if ($h > 0 && $m > 0) {
        return $h . 'h ' . $m . 'm';
    }
    return $h > 0 ? $h . 'h' : $m . 'm';
}

/** A random 16-character key that groups the days made by one repeat request. */
function shift_series_key(): string
{
    return bin2hex(random_bytes(8));
}

/**
 * Checks the fields of the shift form.
 * Input keys: name, start_time, end_time, grace_minutes (blank = company default),
 * break_minutes (blank = none).
 *
 * @return array{ok: bool, error?: string, values?: array{name:string,start_time:string,end_time:string,grace_minutes:?int,break_minutes:int}}
 */
function shift_validate_input(array $in): array
{
    $name = trim((string)($in['name'] ?? ''));
    if ($name === '' || text_len($name) > 80) {
        return ['ok' => false, 'error' => 'Enter a shift name (up to 80 characters).'];
    }

    $start = shift_time_normalize($in['start_time'] ?? '');
    $end   = shift_time_normalize($in['end_time'] ?? '');
    if ($start === null || $end === null) {
        return ['ok' => false, 'error' => 'Enter a valid start time and end time.'];
    }
    if ($start === $end) {
        return ['ok' => false, 'error' => 'The start and end times cannot be the same.'];
    }

    $graceRaw = trim((string)($in['grace_minutes'] ?? ''));
    $grace    = null;
    if ($graceRaw !== '') {
        if (preg_match('/^\d{1,4}$/', $graceRaw) !== 1 || (int)$graceRaw > SHIFT_MAX_GRACE) {
            return ['ok' => false, 'error' => 'Grace period must be a whole number of minutes from 0 to ' . SHIFT_MAX_GRACE . ', or blank to use the company default.'];
        }
        $grace = (int)$graceRaw;
    }

    $breakRaw = trim((string)($in['break_minutes'] ?? ''));
    $break    = 0;
    if ($breakRaw !== '') {
        if (preg_match('/^\d{1,4}$/', $breakRaw) !== 1 || (int)$breakRaw > SHIFT_MAX_BREAK) {
            return ['ok' => false, 'error' => 'Break must be a whole number of minutes from 0 to ' . SHIFT_MAX_BREAK . '.'];
        }
        $break = (int)$breakRaw;
    }
    if ($break >= shift_duration_minutes($start, $end)) {
        return ['ok' => false, 'error' => 'The break must be shorter than the shift.'];
    }

    return ['ok' => true, 'values' => [
        'name' => $name, 'start_time' => $start, 'end_time' => $end,
        'grace_minutes' => $grace, 'break_minutes' => $break,
    ]];
}

/**
 * Expands a date range and optional weekdays into a list of dates.
 * $weekdays uses ISO numbers: 1 = Monday ... 7 = Sunday. Empty means every day in the range.
 * The range may span at most SHIFT_MAX_RANGE_DAYS days.
 *
 * @param int[]|string[] $weekdays
 * @return array{ok: bool, error?: string, dates?: string[]}
 */
function shift_expand_dates(string $from, string $to, array $weekdays = []): array
{
    if (valid_date($from) === null || valid_date($to) === null) {
        return ['ok' => false, 'error' => 'Choose a valid start date and end date.'];
    }
    if ($to < $from) {
        return ['ok' => false, 'error' => 'The end date cannot be before the start date.'];
    }

    $want = [];
    foreach ($weekdays as $w) {
        if (!is_int($w) && !(is_string($w) && preg_match('/^\d{1,2}$/', $w) === 1)) {
            return ['ok' => false, 'error' => 'Choose valid days of the week.'];
        }
        $w = (int)$w;
        if ($w < 1 || $w > 7) {
            return ['ok' => false, 'error' => 'Choose valid days of the week.'];
        }
        $want[$w] = true;
    }

    $day   = new DateTimeImmutable($from);
    $last  = new DateTimeImmutable($to);
    $span  = (int)$day->diff($last)->days + 1;
    if ($span > SHIFT_MAX_RANGE_DAYS) {
        return ['ok' => false, 'error' => 'Roster at most ' . SHIFT_MAX_RANGE_DAYS . ' days at a time.'];
    }

    $dates = [];
    for ($i = 0; $i < $span; $i++) {
        if (!$want || isset($want[(int)$day->format('N')])) {
            $dates[] = $day->format('Y-m-d');
        }
        $day = $day->modify('+1 day');
    }
    if (!$dates) {
        return ['ok' => false, 'error' => 'None of the chosen days of the week fall inside that date range.'];
    }
    return ['ok' => true, 'dates' => $dates];
}

/* ======================================================================================
 * Database functions
 * ==================================================================================== */

/** Logs a denied action and returns the standard failure result. */
function sched_denied(array $actor, string $action, ?string $entityType, ?int $entityId, string $message): array
{
    audit_log('access.denied', $entityType, $entityId, ['action' => $action], $actor);
    return ['ok' => false, 'error' => $message];
}

/** In-clause placeholders for a list of ids: '?,?,?'. The list must not be empty. */
function sched_in(array $ids): string
{
    return implode(',', array_fill(0, count($ids), '?'));
}

/* ---------- A guard's sites ---------- */

/**
 * Every site a guard is linked to: the home site first, then any extra sites.
 * Empty if the guard is not in this company.
 *
 * @return int[]
 */
function guard_site_ids(int $companyId, int $guardId): array
{
    $st = db()->prepare('SELECT site_id FROM guards WHERE id = ? AND company_id = ? LIMIT 1');
    $st->execute([$guardId, $companyId]);
    $home = $st->fetchColumn();
    if ($home === false) {
        return [];
    }

    // The guard is known to belong to this company, so the extras can be read by guard id.
    $st = db()->prepare('SELECT site_id FROM guard_sites WHERE guard_id = ? ORDER BY site_id');
    $st->execute([$guardId]);
    $extra = array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));

    return array_values(array_unique(array_merge([(int)$home], $extra)));
}

function guard_works_at_site(int $companyId, int $guardId, int $siteId): bool
{
    return in_array($siteId, guard_site_ids($companyId, $guardId), true);
}

/** True if the actor can reach at least one of the guard's sites, so they may see the guard. */
function sched_guard_visible(array $actor, int $guardId): bool
{
    foreach (guard_site_ids((int)$actor['company_id'], $guardId) as $sid) {
        if (can_access_site($actor, $sid)) {
            return true;
        }
    }
    return false;
}

/**
 * Guards the actor may see (home or extra site inside $siteIds), with all their sites.
 *
 * @param int[] $siteIds
 * @return array<int, array{guard: array, home: int, sites: array<int,string>}> keyed by guard id
 */
function guards_with_sites(int $companyId, array $siteIds, bool $includeInactive = false): array
{
    if (!$siteIds) {
        return [];
    }
    $in  = sched_in($siteIds);
    $st  = db()->prepare(
        "SELECT g.id, g.name, g.phone, g.site_id, g.active
         FROM guards g
         WHERE g.company_id = ? " . ($includeInactive ? '' : 'AND g.active = 1 ') . "
           AND (g.site_id IN ({$in})
                OR EXISTS (SELECT 1 FROM guard_sites gs WHERE gs.guard_id = g.id AND gs.site_id IN ({$in})))
         ORDER BY g.active DESC, g.name"
    );
    $st->execute(array_merge([$companyId], $siteIds, $siteIds));
    $guards = $st->fetchAll();
    if (!$guards) {
        return [];
    }

    $ids = array_map(fn($g) => (int)$g['id'], $guards);
    $in2 = sched_in($ids);
    $st  = db()->prepare(
        "SELECT g.id AS guard_id, s.id AS site_id, s.name FROM guards g JOIN sites s ON s.id = g.site_id
         WHERE g.id IN ({$in2}) AND g.company_id = ?
         UNION
         SELECT gs.guard_id, s.id, s.name FROM guard_sites gs JOIN sites s ON s.id = gs.site_id
         WHERE gs.guard_id IN ({$in2})"
    );
    $st->execute(array_merge($ids, [$companyId], $ids));
    $sitesOf = [];
    foreach ($st->fetchAll() as $r) {
        $sitesOf[(int)$r['guard_id']][(int)$r['site_id']] = (string)$r['name'];
    }

    $out = [];
    foreach ($guards as $g) {
        $gid = (int)$g['id'];
        $out[$gid] = ['guard' => $g, 'home' => (int)$g['site_id'], 'sites' => $sitesOf[$gid] ?? []];
    }
    return $out;
}

/** Adds an extra site to a guard. Needs guards.edit, access to the new site and to the guard. */
function add_guard_site(array $actor, int $guardId, int $siteId): array
{
    if (!can('guards.edit', $actor)) {
        return sched_denied($actor, 'guard_site.add', 'guard', $guardId, 'You do not have permission to change a guard\'s sites.');
    }
    $cid = (int)$actor['company_id'];

    $st = db()->prepare('SELECT id, site_id, active FROM guards WHERE id = ? AND company_id = ? LIMIT 1');
    $st->execute([$guardId, $cid]);
    $guard = $st->fetch();
    if (!$guard) {
        return ['ok' => false, 'error' => 'Guard not found.'];
    }
    if (!sched_guard_visible($actor, $guardId)) {
        return sched_denied($actor, 'guard_site.add', 'guard', $guardId, 'You do not have access to this guard.');
    }
    if (!can_access_site($actor, $siteId)) {
        return sched_denied($actor, 'guard_site.add', 'site', $siteId, 'You do not have access to that site.');
    }
    if ((int)$guard['site_id'] === $siteId) {
        return ['ok' => false, 'error' => 'That is already this guard\'s home site.'];
    }

    $ins = db()->prepare('INSERT IGNORE INTO guard_sites (guard_id, site_id, assigned_by) VALUES (?, ?, ?)');
    $ins->execute([$guardId, $siteId, (int)$actor['id']]);
    if ($ins->rowCount() === 0) {
        return ['ok' => false, 'error' => 'The guard is already linked to that site.'];
    }

    audit_log('guard.site_added', 'guard', $guardId, ['site_id' => $siteId], $actor);
    return ['ok' => true];
}

/**
 * Removes an extra site from a guard. The home site cannot be removed here (change it on the
 * guard's record). Refused while the guard still has rostered days at that site from today on:
 * cancel those first, so nobody is left with a shift at a site they no longer belong to.
 */
function remove_guard_site(array $actor, int $guardId, int $siteId): array
{
    if (!can('guards.edit', $actor)) {
        return sched_denied($actor, 'guard_site.remove', 'guard', $guardId, 'You do not have permission to change a guard\'s sites.');
    }
    $cid = (int)$actor['company_id'];

    $st = db()->prepare('SELECT id, site_id FROM guards WHERE id = ? AND company_id = ? LIMIT 1');
    $st->execute([$guardId, $cid]);
    $guard = $st->fetch();
    if (!$guard) {
        return ['ok' => false, 'error' => 'Guard not found.'];
    }
    if (!sched_guard_visible($actor, $guardId) || !can_access_site($actor, $siteId)) {
        return sched_denied($actor, 'guard_site.remove', 'guard', $guardId, 'You do not have access to that guard and site.');
    }
    if ((int)$guard['site_id'] === $siteId) {
        return ['ok' => false, 'error' => 'That is the guard\'s home site. Change the home site on the guard\'s record instead.'];
    }

    $st = db()->prepare(
        'SELECT COUNT(*) FROM shift_assignments
         WHERE guard_id = ? AND site_id = ? AND cancelled_at IS NULL AND work_date >= ?'
    );
    $st->execute([$guardId, $siteId, date('Y-m-d')]);
    $n = (int)$st->fetchColumn();
    if ($n > 0) {
        return ['ok' => false, 'error' => 'This guard still has ' . $n . ' rostered day' . ($n === 1 ? '' : 's')
            . ' at that site. Cancel them on the roster first.'];
    }

    $del = db()->prepare('DELETE FROM guard_sites WHERE guard_id = ? AND site_id = ?');
    $del->execute([$guardId, $siteId]);
    if ($del->rowCount() === 0) {
        return ['ok' => false, 'error' => 'The guard was not linked to that site.'];
    }

    audit_log('guard.site_removed', 'guard', $guardId, ['site_id' => $siteId], $actor);
    return ['ok' => true];
}

/* ---------- Shift definitions ---------- */

/** One shift in the company, or null. */
function find_shift(int $companyId, int $shiftId): ?array
{
    $st = db()->prepare('SELECT * FROM shifts WHERE id = ? AND company_id = ? LIMIT 1');
    $st->execute([$shiftId, $companyId]);
    return $st->fetch() ?: null;
}

/**
 * Shifts at the given sites, each with the site name, how many rostered days it has from
 * today on ('upcoming') and how many in total ('total', which decides whether its times are locked).
 *
 * @param int[] $siteIds
 */
function shifts_for_sites(int $companyId, array $siteIds, bool $activeOnly = false): array
{
    if (!$siteIds) {
        return [];
    }
    $in = sched_in($siteIds);
    $st = db()->prepare(
        "SELECT sh.*, s.name AS site_name,
                (SELECT COUNT(*) FROM shift_assignments a
                  WHERE a.shift_id = sh.id AND a.cancelled_at IS NULL AND a.work_date >= ?) AS upcoming,
                (SELECT COUNT(*) FROM shift_assignments a WHERE a.shift_id = sh.id) AS total
         FROM shifts sh JOIN sites s ON s.id = sh.site_id
         WHERE sh.company_id = ? AND sh.site_id IN ({$in})" . ($activeOnly ? ' AND sh.active = 1' : '') . '
         ORDER BY s.name, sh.active DESC, sh.start_time, sh.name'
    );
    $st->execute(array_merge([date('Y-m-d'), $companyId], $siteIds));
    return $st->fetchAll();
}

/** Creates a shift at a site. Needs shifts.manage and access to the site. */
function create_shift(array $actor, int $siteId, array $input): array
{
    if (!can('shifts.manage', $actor)) {
        return sched_denied($actor, 'shift.create', 'site', $siteId, 'You do not have permission to create shifts.');
    }
    if (!can_access_site($actor, $siteId)) {
        return sched_denied($actor, 'shift.create', 'site', $siteId, 'You do not have access to that site.');
    }
    $v = shift_validate_input($input);
    if (!$v['ok']) {
        return $v;
    }
    $x = $v['values'];

    try {
        db()->prepare(
            'INSERT INTO shifts (company_id, site_id, name, start_time, end_time, grace_minutes, break_minutes, created_by)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
        )->execute([
            (int)$actor['company_id'], $siteId, $x['name'], $x['start_time'], $x['end_time'],
            $x['grace_minutes'], $x['break_minutes'], (int)$actor['id'],
        ]);
    } catch (PDOException $ex) {
        if ($ex->getCode() === '23000') {
            return ['ok' => false, 'error' => 'A shift with that name already exists at this site.'];
        }
        throw $ex;
    }
    $id = (int)db()->lastInsertId();

    audit_log('shift.created', 'shift', $id, ['site_id' => $siteId] + $x, $actor);
    return ['ok' => true, 'id' => $id];
}

/**
 * Edits a shift: name, grace and break any time; start and end only while nobody has been
 * rostered on it. The site cannot change.
 */
function update_shift(array $actor, int $shiftId, array $input): array
{
    if (!can('shifts.manage', $actor)) {
        return sched_denied($actor, 'shift.update', 'shift', $shiftId, 'You do not have permission to edit shifts.');
    }
    $cid   = (int)$actor['company_id'];
    $shift = find_shift($cid, $shiftId);
    if (!$shift) {
        return ['ok' => false, 'error' => 'Shift not found.'];
    }
    if (!can_access_site($actor, (int)$shift['site_id'])) {
        return sched_denied($actor, 'shift.update', 'shift', $shiftId, 'You do not have access to that site.');
    }
    $v = shift_validate_input($input);
    if (!$v['ok']) {
        return $v;
    }
    $x = $v['values'];

    $timesChanged = $x['start_time'] !== (string)$shift['start_time'] || $x['end_time'] !== (string)$shift['end_time'];
    if ($timesChanged) {
        $st = db()->prepare('SELECT COUNT(*) FROM shift_assignments WHERE shift_id = ?');
        $st->execute([$shiftId]);
        if ((int)$st->fetchColumn() > 0) {
            return ['ok' => false, 'error' => 'Guards have already been rostered on this shift, so its times are locked '
                . 'to keep past records correct. Create a new shift with the new times and deactivate this one.'];
        }
    }

    try {
        db()->prepare(
            'UPDATE shifts SET name = ?, start_time = ?, end_time = ?, grace_minutes = ?, break_minutes = ?
             WHERE id = ? AND company_id = ?'
        )->execute([$x['name'], $x['start_time'], $x['end_time'], $x['grace_minutes'], $x['break_minutes'], $shiftId, $cid]);
    } catch (PDOException $ex) {
        if ($ex->getCode() === '23000') {
            return ['ok' => false, 'error' => 'A shift with that name already exists at this site.'];
        }
        throw $ex;
    }

    audit_log('shift.updated', 'shift', $shiftId, [
        'from' => [
            'name' => $shift['name'], 'start_time' => $shift['start_time'], 'end_time' => $shift['end_time'],
            'grace_minutes' => $shift['grace_minutes'], 'break_minutes' => (int)$shift['break_minutes'],
        ],
        'to' => $x,
    ], $actor);
    return ['ok' => true];
}

/**
 * Switches a shift on or off. A shift cannot be switched off while guards are still rostered
 * on it from today on (cancel those first), and cannot be switched on at an inactive site.
 */
function set_shift_active(array $actor, int $shiftId, bool $active): array
{
    if (!can('shifts.manage', $actor)) {
        return sched_denied($actor, 'shift.toggle', 'shift', $shiftId, 'You do not have permission to change shifts.');
    }
    $cid   = (int)$actor['company_id'];
    $shift = find_shift($cid, $shiftId);
    if (!$shift) {
        return ['ok' => false, 'error' => 'Shift not found.'];
    }
    if (!can_access_site($actor, (int)$shift['site_id'])) {
        return sched_denied($actor, 'shift.toggle', 'shift', $shiftId, 'You do not have access to that site.');
    }
    if ((int)$shift['active'] === ($active ? 1 : 0)) {
        return ['ok' => true];
    }

    if (!$active) {
        $st = db()->prepare(
            'SELECT COUNT(*) FROM shift_assignments WHERE shift_id = ? AND cancelled_at IS NULL AND work_date >= ?'
        );
        $st->execute([$shiftId, date('Y-m-d')]);
        $n = (int)$st->fetchColumn();
        if ($n > 0) {
            return ['ok' => false, 'error' => 'Guards are still rostered on this shift for ' . $n . ' upcoming day'
                . ($n === 1 ? '' : 's') . '. Cancel those on the roster before deactivating it.'];
        }
    }

    db()->prepare('UPDATE shifts SET active = ? WHERE id = ? AND company_id = ?')
        ->execute([$active ? 1 : 0, $shiftId, $cid]);
    audit_log($active ? 'shift.activated' : 'shift.deactivated', 'shift', $shiftId, [], $actor);
    return ['ok' => true];
}

/* ---------- The roster ---------- */

/** The 'YYYY-MM' periods among these dates that are already closed for payroll. */
function sched_locked_periods(int $companyId, array $dates): array
{
    $periods = array_values(array_unique(array_map(fn($d) => substr($d, 0, 7), $dates)));
    if (!$periods) {
        return [];
    }
    $st = db()->prepare('SELECT period FROM payroll_months WHERE company_id = ? AND period IN (' . sched_in($periods) . ')');
    $st->execute(array_merge([$companyId], $periods));
    return array_map('strval', $st->fetchAll(PDO::FETCH_COLUMN));
}

/**
 * Rosters a guard on a shift for the given dates (see shift_expand_dates()).
 *
 * Needs shifts.assign and access to the shift's site. The guard must be active and linked to
 * that site. Each date is checked on its own: dates that cannot be rostered are skipped with a
 * reason and the rest go ahead, so the page can say exactly what happened.
 *
 * A date is skipped if it is in the past or too far ahead, falls in a closed payroll month,
 * the guard already has a shift that day, or the new shift would overlap another of the
 * guard's shifts (including a night shift running into the next morning).
 *
 * @param string[] $dates 'Y-m-d' values
 * @return array{ok: bool, error?: string, created?: int, skipped?: array<int, array{date:string, reason:string}>}
 */
function assign_shift(array $actor, int $guardId, int $shiftId, array $dates): array
{
    if (!can('shifts.assign', $actor)) {
        return sched_denied($actor, 'shift.assign', 'shift', $shiftId, 'You do not have permission to roster guards.');
    }
    $cid   = (int)$actor['company_id'];
    $shift = find_shift($cid, $shiftId);
    if (!$shift) {
        return ['ok' => false, 'error' => 'Shift not found.'];
    }
    $siteId = (int)$shift['site_id'];
    if (!can_access_site($actor, $siteId)) {
        return sched_denied($actor, 'shift.assign', 'shift', $shiftId, 'You do not have access to that site.');
    }
    if (!(int)$shift['active']) {
        return ['ok' => false, 'error' => 'That shift is switched off.'];
    }

    $clean = [];
    foreach ($dates as $d) {
        if (is_string($d) && valid_date($d) !== null) {
            $clean[$d] = true;
        }
    }
    $dates = array_keys($clean);
    sort($dates);
    if (!$dates) {
        return ['ok' => false, 'error' => 'Choose at least one date.'];
    }
    if (count($dates) > SHIFT_MAX_RANGE_DAYS) {
        return ['ok' => false, 'error' => 'Roster at most ' . SHIFT_MAX_RANGE_DAYS . ' days at a time.'];
    }

    $pdo = db();
    $st  = $pdo->prepare('SELECT id, name, active FROM guards WHERE id = ? AND company_id = ? LIMIT 1');
    $st->execute([$guardId, $cid]);
    $guard = $st->fetch();
    if (!$guard) {
        return ['ok' => false, 'error' => 'Guard not found.'];
    }
    if (!(int)$guard['active']) {
        return ['ok' => false, 'error' => 'That guard is inactive.'];
    }
    if (!guard_works_at_site($cid, $guardId, $siteId)) {
        return ['ok' => false, 'error' => 'This guard is not linked to that site. Add the site to the guard first.'];
    }

    $today   = date('Y-m-d');
    $horizon = date('Y-m-d', strtotime($today . ' +' . SHIFT_MAX_AHEAD_DAYS . ' days'));
    $locked  = sched_locked_periods($cid, $dates);

    $series  = count($dates) > 1 ? shift_series_key() : null;
    $created = [];
    $skipped = [];

    try {
        $pdo->beginTransaction();

        // Serialise everything that touches this guard's roster, so two supervisors rostering the
        // same guard at once cannot both pass the overlap check.
        $st = $pdo->prepare('SELECT id FROM guards WHERE id = ? AND company_id = ? FOR UPDATE');
        $st->execute([$guardId, $cid]);

        $lo = date('Y-m-d', strtotime($dates[0] . ' -1 day'));
        $hi = date('Y-m-d', strtotime($dates[count($dates) - 1] . ' +1 day'));
        $st = $pdo->prepare(
            'SELECT a.work_date, a.shift_id, sh.name AS shift_name, sh.start_time, sh.end_time, s.name AS site_name
             FROM shift_assignments a
             JOIN shifts sh ON sh.id = a.shift_id
             JOIN sites s ON s.id = a.site_id
             WHERE a.guard_id = ? AND a.cancelled_at IS NULL AND a.work_date BETWEEN ? AND ?'
        );
        $st->execute([$guardId, $lo, $hi]);
        $existing = [];   // keyed by date
        foreach ($st->fetchAll() as $r) {
            $w = shift_window((string)$r['work_date'], (string)$r['start_time'], (string)$r['end_time']);
            if ($w) {
                $existing[(string)$r['work_date']] = $w + [
                    'date' => (string)$r['work_date'], 'shift_id' => (int)$r['shift_id'],
                    'label' => (string)$r['shift_name'] . ' at ' . (string)$r['site_name'],
                ];
            }
        }

        $ins = $pdo->prepare(
            'INSERT INTO shift_assignments (company_id, guard_id, shift_id, site_id, work_date, series_key, assigned_by)
             VALUES (?, ?, ?, ?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE shift_id = VALUES(shift_id), site_id = VALUES(site_id),
                 series_key = VALUES(series_key), assigned_by = VALUES(assigned_by),
                 created_at = CURRENT_TIMESTAMP, cancelled_at = NULL, cancelled_by = NULL'
        );

        $accepted = [];   // windows made in this request
        foreach ($dates as $d) {
            if ($d < $today) {
                $skipped[] = ['date' => $d, 'reason' => 'That date is in the past.'];
                continue;
            }
            if ($d > $horizon) {
                $skipped[] = ['date' => $d, 'reason' => 'That is more than ' . SHIFT_MAX_AHEAD_DAYS . ' days ahead.'];
                continue;
            }
            if (in_array(substr($d, 0, 7), $locked, true)) {
                $skipped[] = ['date' => $d, 'reason' => 'That month is closed for payroll.'];
                continue;
            }
            if (isset($existing[$d])) {
                $skipped[] = ['date' => $d, 'reason' => $existing[$d]['shift_id'] === $shiftId
                    ? 'Already rostered on this shift.'
                    : 'Already rostered that day: ' . $existing[$d]['label'] . '.'];
                continue;
            }
            $w = shift_window($d, (string)$shift['start_time'], (string)$shift['end_time']);
            if ($w === null) {
                $skipped[] = ['date' => $d, 'reason' => 'Could not work out the shift times.'];
                continue;
            }
            // Other days only: a same-day clash was handled above.
            $others = array_merge(array_values($existing), $accepted);
            $hit    = shift_find_overlap($w, $others);
            if ($hit !== null) {
                $skipped[] = ['date' => $d, 'reason' => 'Overlaps ' . ($hit['label'] ?? 'another shift') . ' on ' . $hit['date'] . '.'];
                continue;
            }

            $ins->execute([$cid, $guardId, $shiftId, $siteId, $d, $series, (int)$actor['id']]);
            $accepted[] = $w + ['date' => $d, 'label' => (string)$shift['name'] . ' at this site'];
            $created[]  = $d;
        }

        $pdo->commit();
    } catch (Throwable $ex) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('assign_shift failed: ' . $ex->getMessage());
        return ['ok' => false, 'error' => 'Could not save the roster. Nothing was changed. Please try again.'];
    }

    if ($created) {
        audit_log('shift.assigned', 'guard', $guardId, [
            'shift_id' => $shiftId, 'site_id' => $siteId, 'series' => $series,
            'dates' => $created, 'skipped' => count($skipped),
        ], $actor);
    }

    if (!$created) {
        return ['ok' => false, 'error' => 'Nobody was rostered.', 'created' => 0, 'skipped' => $skipped];
    }
    return ['ok' => true, 'created' => count($created), 'skipped' => $skipped];
}

/**
 * Cancels a rostered day. $scope 'one' cancels just that day; 'series' cancels that day and
 * every later day made by the same repeat request. Past days cannot be cancelled.
 * Needs shifts.assign and access to the shift's site.
 */
function cancel_assignment(array $actor, int $assignmentId, string $scope = 'one'): array
{
    if (!can('shifts.assign', $actor)) {
        return sched_denied($actor, 'shift.cancel', 'shift_assignment', $assignmentId, 'You do not have permission to change the roster.');
    }
    $cid = (int)$actor['company_id'];
    $st  = db()->prepare('SELECT * FROM shift_assignments WHERE id = ? AND company_id = ? LIMIT 1');
    $st->execute([$assignmentId, $cid]);
    $a = $st->fetch();
    if (!$a) {
        return ['ok' => false, 'error' => 'Rostered day not found.'];
    }
    if (!can_access_site($actor, (int)$a['site_id'])) {
        return sched_denied($actor, 'shift.cancel', 'shift_assignment', $assignmentId, 'You do not have access to that site.');
    }
    if ($a['cancelled_at'] !== null) {
        return ['ok' => false, 'error' => 'That day is already cancelled.'];
    }
    $today = date('Y-m-d');
    if ((string)$a['work_date'] < $today) {
        return ['ok' => false, 'error' => 'A shift that has already started on a past day cannot be cancelled.'];
    }
    if (sched_locked_periods($cid, [(string)$a['work_date']])) {
        return ['ok' => false, 'error' => 'That month is closed for payroll.'];
    }

    if ($scope === 'series' && $a['series_key'] !== null) {
        $up = db()->prepare(
            'UPDATE shift_assignments SET cancelled_at = NOW(), cancelled_by = ?
             WHERE company_id = ? AND guard_id = ? AND series_key = ? AND cancelled_at IS NULL
               AND work_date >= ? AND work_date >= ?'
        );
        $up->execute([(int)$actor['id'], $cid, (int)$a['guard_id'], $a['series_key'], (string)$a['work_date'], $today]);
    } else {
        $scope = 'one';
        $up = db()->prepare(
            'UPDATE shift_assignments SET cancelled_at = NOW(), cancelled_by = ?
             WHERE id = ? AND company_id = ? AND cancelled_at IS NULL'
        );
        $up->execute([(int)$actor['id'], $assignmentId, $cid]);
    }
    $n = $up->rowCount();
    if ($n === 0) {
        return ['ok' => false, 'error' => 'Nothing was cancelled.'];
    }

    audit_log('shift.cancelled', 'shift_assignment', $assignmentId, [
        'guard_id' => (int)$a['guard_id'], 'shift_id' => (int)$a['shift_id'], 'site_id' => (int)$a['site_id'],
        'from_date' => (string)$a['work_date'], 'scope' => $scope, 'days' => $n,
    ], $actor);
    return ['ok' => true, 'cancelled' => $n];
}

/* ---------- Reading the roster (callers check permission and site scope first) ---------- */

/**
 * Rostered days at one site between two dates, with guard and shift details.
 *
 * @return array[] rows: id, guard_id, guard_name, work_date, shift_id, shift_name, start_time,
 *                 end_time, series_key, cancelled_at
 */
function roster_for_site(int $companyId, int $siteId, string $from, string $to, bool $includeCancelled = false): array
{
    $st = db()->prepare(
        'SELECT a.id, a.guard_id, g.name AS guard_name, a.work_date, a.shift_id, sh.name AS shift_name,
                sh.start_time, sh.end_time, a.series_key, a.cancelled_at
         FROM shift_assignments a
         JOIN guards g  ON g.id = a.guard_id
         JOIN shifts sh ON sh.id = a.shift_id
         WHERE a.company_id = ? AND a.site_id = ? AND a.work_date BETWEEN ? AND ?'
        . ($includeCancelled ? '' : ' AND a.cancelled_at IS NULL') . '
         ORDER BY a.work_date, sh.start_time, g.name'
    );
    $st->execute([$companyId, $siteId, $from, $to]);
    return $st->fetchAll();
}

/**
 * Active guards who may be rostered at a site: home site here, or this site added as an extra.
 *
 * @return array[] rows: id, name, phone, site_id (home)
 */
function guards_assignable_at(int $companyId, int $siteId): array
{
    $st = db()->prepare(
        'SELECT g.id, g.name, g.phone, g.site_id
         FROM guards g
         WHERE g.company_id = ? AND g.active = 1
           AND (g.site_id = ? OR EXISTS (SELECT 1 FROM guard_sites gs WHERE gs.guard_id = g.id AND gs.site_id = ?))
         ORDER BY g.name'
    );
    $st->execute([$companyId, $siteId, $siteId]);
    return $st->fetchAll();
}

/**
 * The guards a site's daily register should list on a date:
 *   - everyone rostered at this site that day, and
 *   - guards whose home is this site and who are not rostered anywhere that day (so a company
 *     that has not started using the roster sees exactly what it saw before).
 * A guard rostered at another site that day is not listed here, so nobody is marked twice.
 * Same columns as the old register query (guard columns plus role_name and role_rate).
 */
function guards_expected_at(int $companyId, int $siteId, string $date): array
{
    $st = db()->prepare(
        'SELECT g.*, r.name AS role_name, r.daily_rate AS role_rate
         FROM guards g LEFT JOIN roles r ON r.id = g.role_id
         WHERE g.company_id = ? AND g.active = 1
           AND (
                EXISTS (SELECT 1 FROM shift_assignments a
                         WHERE a.guard_id = g.id AND a.work_date = ? AND a.site_id = ? AND a.cancelled_at IS NULL)
                OR (g.site_id = ? AND NOT EXISTS (SELECT 1 FROM shift_assignments a
                         WHERE a.guard_id = g.id AND a.work_date = ? AND a.cancelled_at IS NULL))
           )
         ORDER BY g.name'
    );
    $st->execute([$companyId, $date, $siteId, $siteId, $date]);
    return $st->fetchAll();
}

/**
 * A guard's own upcoming rostered days, soonest first. For the guard's home page: the caller
 * passes the guard id found through the logged-in user, never one taken from the URL.
 *
 * @return array[] rows: id, work_date, shift_name, start_time, end_time, site_id, site_name
 */
function upcoming_assignments_for_guard(int $companyId, int $guardId, string $fromDate, int $limit = 14): array
{
    $limit = max(1, min(60, $limit));
    $st = db()->prepare(
        "SELECT a.id, a.work_date, sh.name AS shift_name, sh.start_time, sh.end_time, a.site_id, s.name AS site_name
         FROM shift_assignments a
         JOIN shifts sh ON sh.id = a.shift_id
         JOIN sites s   ON s.id = a.site_id
         WHERE a.company_id = ? AND a.guard_id = ? AND a.cancelled_at IS NULL AND sh.active = 1 AND a.work_date >= ?
         ORDER BY a.work_date, sh.start_time
         LIMIT {$limit}"
    );
    $st->execute([$companyId, $guardId, $fromDate]);
    return $st->fetchAll();
}
