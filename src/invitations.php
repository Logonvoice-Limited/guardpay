<?php
declare(strict_types=1);

/**
 * Invitations: how a guard (and later a supervisor or manager) gets an account.
 *
 * Requires migration 002_invitations.sql (and 001 before it).
 *
 * Rules this file enforces:
 *   - The token is 32 random bytes (64 hex characters). Only its SHA-256 hash is
 *     stored, so a leaked database cannot be used to accept an invitation.
 *     The clear token exists once, in the link shown to the inviter. It is never
 *     written to the audit log.
 *   - One open invitation per guard. Creating a new one revokes the old one.
 *   - Single use and expiring. Expiry is decided by the database clock (NOW()),
 *     both when the row is written and when it is checked, so PHP and MySQL
 *     timezone settings can never disagree about whether a link has expired.
 *   - Accepting an invitation creates a PENDING account (status 'pending',
 *     active 0). Nobody can sign in until a supervisor or manager approves them.
 *   - Who may invite: guards.create permission AND access to the guard's site.
 *
 * Functions return ['ok' => bool, 'error' => string, ...] instead of throwing,
 * so pages can show the message directly.
 */

/* ---------- Pure helpers (no database; covered by tests/invitations_test.php) ---------- */

/** A new random invitation token: 64 hex characters. */
function invitation_new_token(): string
{
    return bin2hex(random_bytes(32));
}

/** What is stored in the database for a token. */
function invitation_hash(string $token): string
{
    return hash('sha256', $token);
}

/** True if the string has the shape of a token. Checked before touching the database. */
function invitation_token_shape_ok(string $token): bool
{
    return preg_match('/^[a-f0-9]{64}$/', $token) === 1;
}

/** Usernames are stored lowercase, because login.php lowercases what is typed. */
function invitation_normalize_username(string $raw): string
{
    return strtolower(trim($raw));
}

/** @return string|null error message, or null if the username is acceptable */
function invitation_username_error(string $username): ?string
{
    if (preg_match('/^[a-z0-9][a-z0-9._]{2,29}$/', $username) !== 1) {
        return 'Username must be 3 to 30 characters: letters, numbers, dots or underscores, starting with a letter or number.';
    }
    return null;
}

/**
 * @return string|null error message, or null if the password is acceptable
 * Limits are in bytes: bcrypt ignores everything after 72 bytes.
 */
function invitation_password_error(string $password, string $username = ''): ?string
{
    if (strlen($password) < 8) {
        return 'Password must be at least 8 characters.';
    }
    if (strlen($password) > 72) {
        return 'Password must be 72 characters or fewer.';
    }
    if ($username !== '' && strtolower($password) === $username) {
        return 'Password must not be the same as your username.';
    }
    return null;
}

/** The PIN is optional: an empty string is fine, otherwise exactly four digits. */
function invitation_pin_error(string $pin): ?string
{
    if ($pin === '') {
        return null;
    }
    return preg_match('/^[0-9]{4}$/', $pin) === 1 ? null : 'PIN must be exactly 4 digits, or left blank.';
}

/** Hours an invitation stays valid. config app.invite_ttl_hours, default 72, kept within 1 to 720. */
function invitation_ttl_hours(): int
{
    return max(1, min(720, (int)config('app.invite_ttl_hours', 72)));
}

/**
 * The link the guard opens. Uses config app.url if set (recommended, for example
 * https://guardpay.logoninvoice.com), otherwise the host of the current request.
 */
function invitation_url(string $token): string
{
    $base = rtrim((string)config('app.url', ''), '/');
    if ($base === '') {
        $https = !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off';
        $base  = ($https ? 'https://' : 'http://') . (string)($_SERVER['HTTP_HOST'] ?? 'localhost');
    }
    return $base . '/invite.php?token=' . $token;
}

/* ---------- Creating and revoking ---------- */

/**
 * Creates an invitation for an existing guard record.
 * Returns ['ok' => true, 'id' => int, 'token' => string, 'url' => string, 'expires_at' => string]
 * or ['ok' => false, 'error' => string]. The token is only available in this result.
 */
function create_guard_invitation(array $actor, int $guardId): array
{
    if (!can('guards.create', $actor)) {
        audit_log('access.denied', 'guard', $guardId, ['action' => 'invitation.create'], $actor);
        return ['ok' => false, 'error' => 'You do not have permission to invite guards.'];
    }

    $pdo = db();

    $st = $pdo->prepare('SELECT id, name, phone, site_id, active, user_id FROM guards WHERE id = ? AND company_id = ? LIMIT 1');
    $st->execute([$guardId, (int)$actor['company_id']]);
    $guard = $st->fetch();

    if (!$guard) {
        return ['ok' => false, 'error' => 'Guard not found.'];
    }
    if (!can_access_site($actor, (int)$guard['site_id'])) {
        audit_log('access.denied', 'guard', $guardId, ['action' => 'invitation.create', 'site_id' => (int)$guard['site_id']], $actor);
        return ['ok' => false, 'error' => 'You do not have access to this guard\'s site.'];
    }
    if (!(int)$guard['active']) {
        return ['ok' => false, 'error' => 'This guard is inactive. Reactivate the guard first.'];
    }
    if ($guard['user_id'] !== null) {
        return ['ok' => false, 'error' => 'This guard already has an account.'];
    }

    $st = $pdo->prepare('SELECT id FROM access_roles WHERE company_id = ? AND is_system = 1 AND name = ? LIMIT 1');
    $st->execute([(int)$actor['company_id'], 'Guard']);
    $roleId = (int)$st->fetchColumn();
    if ($roleId === 0) {
        return ['ok' => false, 'error' => 'The Guard access role is missing. Run migration 001 and check access_roles.'];
    }

    $token = invitation_new_token();
    $hours = invitation_ttl_hours(); // an int, so it is safe to place in the SQL text

    try {
        $pdo->beginTransaction();

        $pdo->prepare(
            'UPDATE user_invitations SET revoked_at = NOW()
             WHERE guard_id = ? AND accepted_at IS NULL AND revoked_at IS NULL'
        )->execute([$guardId]);

        $pdo->prepare(
            "INSERT INTO user_invitations
                (company_id, invited_by, role, access_role_id, guard_id, name, phone, token_hash, expires_at)
             VALUES (?, ?, 'guard', ?, ?, ?, ?, ?, DATE_ADD(NOW(), INTERVAL {$hours} HOUR))"
        )->execute([
            (int)$actor['company_id'], (int)$actor['id'], $roleId, $guardId,
            $guard['name'], $guard['phone'], invitation_hash($token),
        ]);
        $id = (int)$pdo->lastInsertId();

        $st = $pdo->prepare('SELECT expires_at FROM user_invitations WHERE id = ?');
        $st->execute([$id]);
        $expires = (string)$st->fetchColumn();

        $pdo->commit();
    } catch (Throwable $ex) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('create_guard_invitation failed: ' . $ex->getMessage());
        return ['ok' => false, 'error' => 'Could not create the invitation. Please try again.'];
    }

    audit_log('invitation.created', 'invitation', $id, ['guard_id' => $guardId, 'expires_at' => $expires], $actor);

    return ['ok' => true, 'id' => $id, 'token' => $token, 'url' => invitation_url($token), 'expires_at' => $expires];
}

/** Revokes an open invitation. Same permission and site checks as creating one. */
function revoke_invitation(array $actor, int $invitationId): array
{
    if (!can('guards.create', $actor)) {
        audit_log('access.denied', 'invitation', $invitationId, ['action' => 'invitation.revoke'], $actor);
        return ['ok' => false, 'error' => 'You do not have permission to revoke invitations.'];
    }

    $pdo = db();
    $st  = $pdo->prepare(
        'SELECT i.id, i.guard_id, g.site_id
         FROM user_invitations i
         LEFT JOIN guards g ON g.id = i.guard_id
         WHERE i.id = ? AND i.company_id = ? LIMIT 1'
    );
    $st->execute([$invitationId, (int)$actor['company_id']]);
    $inv = $st->fetch();

    if (!$inv) {
        return ['ok' => false, 'error' => 'Invitation not found.'];
    }
    // Guard invitations are limited to the inviter's sites. Others (supervisor, manager) need admin.
    if ($inv['site_id'] !== null) {
        if (!can_access_site($actor, (int)$inv['site_id'])) {
            audit_log('access.denied', 'invitation', $invitationId, ['action' => 'invitation.revoke'], $actor);
            return ['ok' => false, 'error' => 'You do not have access to this guard\'s site.'];
        }
    } elseif (!is_admin($actor)) {
        return ['ok' => false, 'error' => 'Only an admin can revoke this invitation.'];
    }

    $st = $pdo->prepare('UPDATE user_invitations SET revoked_at = NOW() WHERE id = ? AND accepted_at IS NULL AND revoked_at IS NULL');
    $st->execute([$invitationId]);
    if ($st->rowCount() !== 1) {
        return ['ok' => false, 'error' => 'That invitation is no longer open.'];
    }

    audit_log('invitation.revoked', 'invitation', $invitationId, ['guard_id' => $inv['guard_id']], $actor);
    return ['ok' => true];
}

/* ---------- Opening and accepting ---------- */

/**
 * The open invitation for a token, or null if it is unknown, expired, used or revoked.
 * The caller must not say which of those it was: all of them look the same to a visitor.
 */
function find_open_invitation(string $token): ?array
{
    if (!invitation_token_shape_ok($token)) {
        return null;
    }
    $st = db()->prepare(
        'SELECT i.id, i.company_id, i.role, i.access_role_id, i.guard_id, i.name, i.phone, i.email,
                i.expires_at, c.name AS company_name
         FROM user_invitations i
         JOIN companies c ON c.id = i.company_id
         WHERE i.token_hash = ? AND i.accepted_at IS NULL AND i.revoked_at IS NULL AND i.expires_at > NOW()
         LIMIT 1'
    );
    $st->execute([invitation_hash($token)]);
    $row = $st->fetch();
    return $row ?: null;
}

/**
 * Turns an open guard invitation into a pending account.
 *
 * $input keys: username, password, pin (optional), photo_path (optional, already saved by the page).
 * Returns ['ok' => true, 'user_id' => int] or ['ok' => false, 'error' => string].
 *
 * The invitation is claimed with a conditional UPDATE inside the transaction, so
 * two people opening the same link at once cannot both succeed.
 */
function accept_guard_invitation(array $invitation, array $input): array
{
    if ($invitation['role'] !== 'guard' || $invitation['guard_id'] === null) {
        return ['ok' => false, 'error' => 'This invitation cannot be accepted here.'];
    }

    $username = invitation_normalize_username((string)($input['username'] ?? ''));
    $password = (string)($input['password'] ?? '');
    $pin      = trim((string)($input['pin'] ?? ''));
    $photo    = isset($input['photo_path']) && $input['photo_path'] !== '' ? (string)$input['photo_path'] : null;

    $error = invitation_username_error($username)
          ?? invitation_password_error($password, $username)
          ?? invitation_pin_error($pin);
    if ($error !== null) {
        return ['ok' => false, 'error' => $error];
    }

    $pdo = db();

    try {
        $pdo->beginTransaction();

        $claim = $pdo->prepare(
            'UPDATE user_invitations SET accepted_at = NOW()
             WHERE id = ? AND accepted_at IS NULL AND revoked_at IS NULL AND expires_at > NOW()'
        );
        $claim->execute([(int)$invitation['id']]);
        if ($claim->rowCount() !== 1) {
            $pdo->rollBack();
            return ['ok' => false, 'error' => 'This invitation is no longer valid. Ask your supervisor for a new one.'];
        }

        $pdo->prepare(
            "INSERT INTO users
                (company_id, name, username, phone, password_hash, pin_hash, role, access_role_id, active, status, photo_path)
             VALUES (?, ?, ?, ?, ?, ?, 'guard', ?, 0, 'pending', ?)"
        )->execute([
            (int)$invitation['company_id'],
            $invitation['name'],
            $username,
            $invitation['phone'],
            password_hash($password, PASSWORD_DEFAULT),
            $pin !== '' ? password_hash($pin, PASSWORD_DEFAULT) : null,
            $invitation['access_role_id'] !== null ? (int)$invitation['access_role_id'] : null,
            $photo,
        ]);
        $userId = (int)$pdo->lastInsertId();

        // active = 1: a guard deactivated after being invited must not be able to register.
        $link = $pdo->prepare('UPDATE guards SET user_id = ? WHERE id = ? AND company_id = ? AND user_id IS NULL AND active = 1');
        $link->execute([$userId, (int)$invitation['guard_id'], (int)$invitation['company_id']]);
        if ($link->rowCount() !== 1) {
            $pdo->rollBack();
            return ['ok' => false, 'error' => 'This guard already has an account or is no longer active. Ask your supervisor for help.'];
        }

        $pdo->prepare('UPDATE user_invitations SET accepted_user_id = ? WHERE id = ?')
            ->execute([$userId, (int)$invitation['id']]);

        $pdo->commit();
    } catch (PDOException $ex) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        // MySQL error 1062 = duplicate key. The only unique value the guard chose is the username.
        if ((int)($ex->errorInfo[1] ?? 0) === 1062) {
            return ['ok' => false, 'error' => 'That username is already taken. Choose another.'];
        }
        error_log('accept_guard_invitation failed: ' . $ex->getMessage());
        return ['ok' => false, 'error' => 'Could not complete registration. Please try again.'];
    }

    audit_log('registration.submitted', 'user', $userId, [
        'invitation_id' => (int)$invitation['id'],
        'guard_id'      => (int)$invitation['guard_id'],
    ], ['id' => $userId, 'company_id' => (int)$invitation['company_id']]);

    return ['ok' => true, 'user_id' => $userId];
}
