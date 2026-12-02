<?php
declare(strict_types=1);

/**
 * Registration codes: the second way a guard gets an account (invitations are the first).
 *
 * Requires migrations 002 and 003 (and 001 before them).
 *
 * How it works: a supervisor makes a code for ONE site, with an expiry and a use limit, and
 * gives it to guards (WhatsApp, in person). A guard opens join.php, enters the code with
 * their details and photo, and lands as a PENDING account. Nobody can sign in until a
 * supervisor or manager approves them on approvals.php.
 *
 * Rules this file enforces:
 *   - A code is bound to one company and one site, expires, has a use limit and can be
 *     revoked. All of that is decided by the database clock (NOW()), as with invitations.
 *   - Only a SHA-256 hash is stored. The clear code is shown once, to the person who made it,
 *     and is never written to the audit log. code_hint keeps the first 2 characters only,
 *     so a list can tell codes apart without revealing enough to guess the rest.
 *   - Codes are short enough to type from a message (8 characters), so they are weaker than
 *     invitation tokens. Online guessing is slowed by join.php (attempt limit) and a guessed
 *     code still only produces a pending registration that a human must approve.
 *   - Using a code claims one of its uses inside the same transaction that creates the
 *     account, so a failed registration never burns a use and two guards cannot share the
 *     last one.
 *   - The guard record created for a code registration is INACTIVE until approval, so an
 *     unapproved person never appears in the daily register or payroll.
 *
 * Functions return ['ok' => bool, 'error' => string, ...] instead of throwing.
 */

/* ---------- Pure helpers (no database; covered by tests/registration_codes_test.php) ---------- */

/** 31 characters. I, L, O, 0 and 1 are left out because they are easy to misread. */
const REG_CODE_ALPHABET = 'ABCDEFGHJKMNPQRSTUVWXYZ23456789';
const REG_CODE_LENGTH   = 8;

/** How long a code may live, in hours (the longest a supervisor can pick is 7 days). */
const REG_CODE_MAX_HOURS = 168;
const REG_CODE_MAX_USES  = 50;

/** A new random code: 8 characters from the alphabet above. */
function reg_code_generate(): string
{
    $out = '';
    $max = strlen(REG_CODE_ALPHABET) - 1;
    for ($i = 0; $i < REG_CODE_LENGTH; $i++) {
        $out .= REG_CODE_ALPHABET[random_int(0, $max)];
    }
    return $out;
}

/** What a person typed, reduced to the bare code: upper case, letters and digits only. */
function reg_code_normalize(string $raw): string
{
    return preg_replace('/[^A-Z0-9]/', '', strtoupper($raw)) ?? '';
}

/** Is this a well-formed code? Checked before the database is asked anything. */
function reg_code_shape_ok(string $code): bool
{
    return preg_match('/^[' . REG_CODE_ALPHABET . ']{' . REG_CODE_LENGTH . '}$/', $code) === 1;
}

/** The stored fingerprint of a normalized code. The label keeps it apart from other hashes. */
function reg_code_hash(string $code): string
{
    return hash('sha256', 'regcode:' . $code);
}

/** ABCDEFGH becomes ABCD-EFGH, which is easier to read out and type. */
function reg_code_format(string $code): string
{
    return substr($code, 0, 4) . '-' . substr($code, 4);
}

/** The first two characters, kept so a list of codes can be told apart. */
function reg_code_hint(string $code): string
{
    return substr($code, 0, 2);
}

/** A guard's phone number: digits with an optional leading +, spaces, brackets and dashes. */
function reg_code_phone_ok(string $phone): bool
{
    return preg_match('/^\+?[0-9 ()\-]{7,30}$/', $phone) === 1
        && strlen(preg_replace('/\D/', '', $phone) ?? '') >= 7;
}

/** The page guards open. Uses config app.url if set, otherwise the host of the current request. */
function reg_code_join_url(): string
{
    $base = rtrim((string)config('app.url', ''), '/');
    if ($base === '') {
        $https = !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off';
        $base  = ($https ? 'https://' : 'http://') . (string)($_SERVER['HTTP_HOST'] ?? 'localhost');
    }
    return $base . '/join.php';
}

/* ---------- Creating and revoking ---------- */

/**
 * Makes a code for one site.
 * Returns ['ok' => true, 'id' => int, 'code' => 'ABCD-EFGH', 'expires_at' => string, 'max_uses' => int, 'url' => string]
 * or ['ok' => false, 'error' => string]. The code is only available in this result.
 */
function create_registration_code(array $actor, int $siteId, int $maxUses, int $hours): array
{
    if (!can('guards.create', $actor)) {
        audit_log('access.denied', 'site', $siteId, ['action' => 'regcode.create'], $actor);
        return ['ok' => false, 'error' => 'You do not have permission to make registration codes.'];
    }
    if (!can_access_site($actor, $siteId)) {
        audit_log('access.denied', 'site', $siteId, ['action' => 'regcode.create'], $actor);
        return ['ok' => false, 'error' => 'Choose one of your sites.'];
    }
    if ($maxUses < 1 || $maxUses > REG_CODE_MAX_USES) {
        return ['ok' => false, 'error' => 'A code can be used between 1 and ' . REG_CODE_MAX_USES . ' times.'];
    }
    if ($hours < 1 || $hours > REG_CODE_MAX_HOURS) {
        return ['ok' => false, 'error' => 'A code can last between 1 hour and 7 days.'];
    }

    $pdo = db();

    // $hours was just checked to be an int from 1 to 168, so it is safe in the SQL text.
    $sql = "INSERT INTO registration_codes
                (company_id, site_id, created_by, code_hash, code_hint, max_uses, expires_at)
            VALUES (?, ?, ?, ?, ?, ?, DATE_ADD(NOW(), INTERVAL {$hours} HOUR))";

    $id   = 0;
    $code = '';
    for ($try = 0; $try < 5 && $id === 0; $try++) {
        $code = reg_code_generate();
        try {
            $pdo->prepare($sql)->execute([
                (int)$actor['company_id'], $siteId, (int)$actor['id'],
                reg_code_hash($code), reg_code_hint($code), $maxUses,
            ]);
            $id = (int)$pdo->lastInsertId();
        } catch (PDOException $ex) {
            if ((int)($ex->errorInfo[1] ?? 0) !== 1062) { // 1062 = that code already exists: draw another
                error_log('create_registration_code failed: ' . $ex->getMessage());
                return ['ok' => false, 'error' => 'Could not make the code. Please try again.'];
            }
        }
    }
    if ($id === 0) {
        return ['ok' => false, 'error' => 'Could not make the code. Please try again.'];
    }

    $st = $pdo->prepare('SELECT expires_at FROM registration_codes WHERE id = ?');
    $st->execute([$id]);
    $expires = (string)$st->fetchColumn();

    audit_log('regcode.created', 'registration_code', $id, [
        'site_id' => $siteId, 'max_uses' => $maxUses, 'hours' => $hours,
    ], $actor);

    return [
        'ok' => true, 'id' => $id, 'code' => reg_code_format($code),
        'expires_at' => $expires, 'max_uses' => $maxUses, 'url' => reg_code_join_url(),
    ];
}

/** Revokes a code. Same permission and site checks as making one. */
function revoke_registration_code(array $actor, int $codeId): array
{
    if (!can('guards.create', $actor)) {
        audit_log('access.denied', 'registration_code', $codeId, ['action' => 'regcode.revoke'], $actor);
        return ['ok' => false, 'error' => 'You do not have permission to revoke registration codes.'];
    }

    $pdo = db();
    $st  = $pdo->prepare('SELECT id, site_id FROM registration_codes WHERE id = ? AND company_id = ? LIMIT 1');
    $st->execute([$codeId, (int)$actor['company_id']]);
    $row = $st->fetch();

    if (!$row) {
        return ['ok' => false, 'error' => 'Code not found.'];
    }
    if (!can_access_site($actor, (int)$row['site_id'])) {
        audit_log('access.denied', 'registration_code', $codeId, ['action' => 'regcode.revoke'], $actor);
        return ['ok' => false, 'error' => 'You do not have access to that code\'s site.'];
    }

    $st = $pdo->prepare('UPDATE registration_codes SET revoked_at = NOW() WHERE id = ? AND revoked_at IS NULL');
    $st->execute([$codeId]);
    if ($st->rowCount() !== 1) {
        return ['ok' => false, 'error' => 'That code is already revoked.'];
    }

    audit_log('regcode.revoked', 'registration_code', $codeId, ['site_id' => (int)$row['site_id']], $actor);
    return ['ok' => true];
}

/* ---------- Checking and using ---------- */

/**
 * The open code for what a person typed, or null if it is malformed, unknown, expired,
 * used up, revoked, or its site has been switched off. The caller must not say which:
 * all of them look the same to a visitor.
 */
function find_open_registration_code(string $raw): ?array
{
    $code = reg_code_normalize($raw);
    if (!reg_code_shape_ok($code)) {
        return null;
    }
    $st = db()->prepare(
        'SELECT rc.id, rc.company_id, rc.site_id, s.name AS site_name, c.name AS company_name
         FROM registration_codes rc
         JOIN sites s     ON s.id = rc.site_id AND s.active = 1
         JOIN companies c ON c.id = rc.company_id
         WHERE rc.code_hash = ? AND rc.revoked_at IS NULL AND rc.expires_at > NOW()
           AND rc.used_count < rc.max_uses
         LIMIT 1'
    );
    $st->execute([reg_code_hash($code)]);
    $row = $st->fetch();
    return $row ?: null;
}

/**
 * Turns an open code plus the guard's details into a pending account.
 *
 * $input keys: code, name, phone, username, password, pin (optional), photo_path (optional,
 * already saved by the page). Returns ['ok' => true, 'user_id' => int, 'guard_id' => int]
 * or ['ok' => false, 'error' => string, 'bad_code' => bool]; bad_code is true only when the
 * code itself was refused, so the page can count it as a failed guess.
 */
function register_with_code(array $input): array
{
    $code     = reg_code_normalize((string)($input['code'] ?? ''));
    $name     = trim((string)($input['name'] ?? ''));
    $phone    = trim((string)($input['phone'] ?? ''));
    $username = invitation_normalize_username((string)($input['username'] ?? ''));
    $password = (string)($input['password'] ?? '');
    $pin      = trim((string)($input['pin'] ?? ''));
    $photo    = isset($input['photo_path']) && $input['photo_path'] !== '' ? (string)$input['photo_path'] : null;

    $error = (text_len($name) < 2 || text_len($name) > 120 ? 'Enter your full name.' : null)
          ?? (!reg_code_phone_ok($phone) ? 'Enter a phone number your supervisor can reach you on.' : null)
          ?? invitation_username_error($username)
          ?? invitation_password_error($password, $username)
          ?? invitation_pin_error($pin);
    if ($error !== null) {
        return ['ok' => false, 'error' => $error, 'bad_code' => false];
    }
    if (!reg_code_shape_ok($code)) {
        return ['ok' => false, 'error' => 'That code is not valid or has expired.', 'bad_code' => true];
    }

    $pdo = db();

    try {
        $pdo->beginTransaction();

        // Lock the code row so two guards cannot both take the last use.
        $st = $pdo->prepare(
            'SELECT rc.id, rc.company_id, rc.site_id
             FROM registration_codes rc
             JOIN sites s ON s.id = rc.site_id AND s.active = 1
             WHERE rc.code_hash = ? AND rc.revoked_at IS NULL AND rc.expires_at > NOW()
               AND rc.used_count < rc.max_uses
             LIMIT 1 FOR UPDATE'
        );
        $st->execute([reg_code_hash($code)]);
        $rc = $st->fetch();
        if (!$rc) {
            $pdo->rollBack();
            return ['ok' => false, 'error' => 'That code is not valid or has expired.', 'bad_code' => true];
        }
        $companyId = (int)$rc['company_id'];

        $st = $pdo->prepare('SELECT id FROM access_roles WHERE company_id = ? AND is_system = 1 AND name = ? LIMIT 1');
        $st->execute([$companyId, 'Guard']);
        $roleId = (int)$st->fetchColumn();
        if ($roleId === 0) {
            $pdo->rollBack();
            error_log('register_with_code: the Guard access role is missing for company ' . $companyId);
            return ['ok' => false, 'error' => 'Registration is not available right now. Please tell your supervisor.', 'bad_code' => false];
        }

        $pdo->prepare('UPDATE registration_codes SET used_count = used_count + 1 WHERE id = ?')
            ->execute([(int)$rc['id']]);

        // The guard record starts INACTIVE. approvals.php switches it on when a supervisor approves.
        $pdo->prepare('INSERT INTO guards (company_id, name, phone, site_id, active) VALUES (?, ?, ?, ?, 0)')
            ->execute([$companyId, $name, $phone, (int)$rc['site_id']]);
        $guardId = (int)$pdo->lastInsertId();

        $pdo->prepare(
            "INSERT INTO users
                (company_id, name, username, phone, password_hash, pin_hash, role, access_role_id,
                 active, status, photo_path, registration_code_id)
             VALUES (?, ?, ?, ?, ?, ?, 'guard', ?, 0, 'pending', ?, ?)"
        )->execute([
            $companyId, $name, $username, $phone,
            password_hash($password, PASSWORD_DEFAULT),
            $pin !== '' ? password_hash($pin, PASSWORD_DEFAULT) : null,
            $roleId, $photo, (int)$rc['id'],
        ]);
        $userId = (int)$pdo->lastInsertId();

        $pdo->prepare('UPDATE guards SET user_id = ? WHERE id = ?')->execute([$userId, $guardId]);

        $pdo->commit();
    } catch (PDOException $ex) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        // 1062 = duplicate key. The only unique value the guard chose is the username.
        if ((int)($ex->errorInfo[1] ?? 0) === 1062) {
            return ['ok' => false, 'error' => 'That username is already taken. Choose another.', 'bad_code' => false];
        }
        error_log('register_with_code failed: ' . $ex->getMessage());
        return ['ok' => false, 'error' => 'Could not complete registration. Please try again.', 'bad_code' => false];
    }

    audit_log('registration.submitted', 'user', $userId, [
        'via' => 'code', 'code_id' => (int)$rc['id'], 'guard_id' => $guardId, 'site_id' => (int)$rc['site_id'],
    ], ['id' => $userId, 'company_id' => $companyId]);

    return ['ok' => true, 'user_id' => $userId, 'guard_id' => $guardId];
}
