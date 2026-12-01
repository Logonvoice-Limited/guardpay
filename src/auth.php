<?php
declare(strict_types=1);

/**
 * Authentication, permissions, site scoping, audit log and login throttling.
 *
 * Requires migration 001_foundation.sql. Backward compatible: is_admin(),
 * require_admin(), require_login(), current_user() and accessible_sites() keep
 * their old names and behaviour, so existing pages keep working.
 *
 * Two separate questions are asked on every protected action:
 *   1. WHAT may this user do?    can() / require_permission()
 *   2. WHERE may they do it?     accessible_sites() / can_access_site()
 * Hiding a menu item is not security: every handler must check both on the server.
 */

/* ---------- Current user ---------- */

/**
 * Returns the logged-in user or null.
 * Re-reads the user on every request, so deactivating a user takes effect immediately.
 */
function current_user(): ?array
{
    static $user = false;

    if ($user !== false) {
        return $user;
    }

    $id = $_SESSION['user_id'] ?? null;
    if (!$id) {
        return $user = null;
    }

    $st = db()->prepare(
        'SELECT id, company_id, name, email, username, phone, role, access_role_id, active
         FROM users WHERE id = ? LIMIT 1'
    );
    $st->execute([(int)$id]);
    $row = $st->fetch();

    if (!$row || !(int)$row['active']) {
        unset($_SESSION['user_id']);
        return $user = null;
    }

    return $user = $row;
}

function login_user(int $userId): void
{
    session_regenerate_id(true);
    $_SESSION['user_id'] = $userId;

    db()->prepare('UPDATE users SET last_login_at = CURRENT_TIMESTAMP WHERE id = ?')->execute([$userId]);
}

function logout_user(): void
{
    $_SESSION = [];
    if (ini_get('session.use_cookies')) {
        $p = session_get_cookie_params();
        setcookie(session_name(), '', time() - 42000, $p['path'], $p['domain'], $p['secure'], $p['httponly']);
    }
    session_destroy();
}

function require_login(): array
{
    $user = current_user();
    if (!$user) {
        redirect('login.php');
    }
    return $user;
}

/* ---------- Roles and permissions ---------- */

function is_admin(array $user): bool
{
    return $user['role'] === 'admin';
}

function require_admin(): array
{
    $user = require_login();
    if (!is_admin($user)) {
        deny_access('Admins only.');
    }
    return $user;
}

/** Sends a 403 and stops. Logged, because repeated denials are worth seeing. */
function deny_access(string $message = 'You do not have permission to do that.'): void
{
    audit_log('access.denied', null, null, [
        'uri' => (string)($_SERVER['REQUEST_URI'] ?? ''),
    ]);
    http_response_code(403);
    exit(e($message));
}

/**
 * Permission codes granted to a user.
 * Admins are not looked up: they can do everything, so a mistake in the role
 * tables can never lock the company out. Everyone else gets the permissions of
 * their access role, falling back to the company's default role for their
 * account type if none is assigned.
 *
 * @return string[]
 */
function user_permissions(array $user): array
{
    static $cache = [];

    $uid = (int)$user['id'];
    if (isset($cache[$uid])) {
        return $cache[$uid];
    }

    if (is_admin($user)) {
        $rows = db()->query('SELECT code FROM permissions')->fetchAll(PDO::FETCH_COLUMN);
        return $cache[$uid] = array_map('strval', $rows);
    }

    $roleId = $user['access_role_id'] !== null ? (int)$user['access_role_id'] : 0;

    if ($roleId === 0) {
        $names = ['manager' => 'Manager', 'supervisor' => 'Supervisor', 'guard' => 'Guard'];
        $name  = $names[$user['role']] ?? null;
        if ($name === null) {
            return $cache[$uid] = [];
        }
        $st = db()->prepare('SELECT id FROM access_roles WHERE company_id = ? AND is_system = 1 AND name = ? LIMIT 1');
        $st->execute([(int)$user['company_id'], $name]);
        $roleId = (int)$st->fetchColumn();
    }

    if ($roleId === 0) {
        return $cache[$uid] = [];
    }

    $st = db()->prepare(
        'SELECT arp.permission_code
         FROM access_role_permissions arp
         JOIN access_roles ar ON ar.id = arp.access_role_id
         WHERE arp.access_role_id = ? AND ar.company_id = ?'
    );
    $st->execute([$roleId, (int)$user['company_id']]);

    return $cache[$uid] = array_map('strval', $st->fetchAll(PDO::FETCH_COLUMN));
}

/** True if the user (default: the logged-in user) holds the permission. */
function can(string $permission, ?array $user = null): bool
{
    $user = $user ?? current_user();
    if (!$user) {
        return false;
    }
    if (is_admin($user)) {
        return true;
    }
    return in_array($permission, user_permissions($user), true);
}

/** Requires login and the permission, otherwise 403. Returns the user. */
function require_permission(string $permission): array
{
    $user = require_login();
    if (!can($permission, $user)) {
        deny_access();
    }
    return $user;
}

/** Requires login and at least one of the permissions. Returns the user. */
function require_any_permission(array $permissions): array
{
    $user = require_login();
    foreach ($permissions as $p) {
        if (can($p, $user)) {
            return $user;
        }
    }
    deny_access();
    return $user; // unreachable, deny_access() exits
}

/* ---------- Site scoping ---------- */

/**
 * Active sites this user may work with.
 * Admin: every active site in the company.
 * Manager and supervisor: only their assigned active sites.
 * Guard: none here. A guard's site comes from their shift assignment (shifts phase).
 */
function accessible_sites(array $user): array
{
    if (is_admin($user)) {
        $st = db()->prepare('SELECT * FROM sites WHERE company_id = ? AND active = 1 ORDER BY name');
        $st->execute([(int)$user['company_id']]);
    } elseif (in_array($user['role'], ['supervisor', 'manager'], true)) {
        $st = db()->prepare(
            'SELECT s.* FROM sites s
             JOIN supervisor_sites ss ON ss.site_id = s.id
             WHERE ss.user_id = ? AND s.company_id = ? AND s.active = 1
             ORDER BY s.name'
        );
        $st->execute([(int)$user['id'], (int)$user['company_id']]);
    } else {
        return [];
    }
    return $st->fetchAll();
}

/** True if the site is one of this user's accessible sites. Use before touching any site's data. */
function can_access_site(array $user, int $siteId): bool
{
    foreach (accessible_sites($user) as $s) {
        if ((int)$s['id'] === $siteId) {
            return true;
        }
    }
    return false;
}

/* ---------- Audit log ---------- */

/**
 * Records who did what. Never throws: a logging failure must not break the
 * action being logged, but it is written to the PHP error log.
 *
 * Use for: logins, denied access, approvals and rejections, attendance
 * corrections, exceptions, permission and role changes.
 */
function audit_log(string $action, ?string $entityType = null, ?int $entityId = null, array $details = [], ?array $user = null): void
{
    try {
        $user = $user ?? current_user();
        db()->prepare(
            'INSERT INTO audit_logs (company_id, user_id, action, entity_type, entity_id, details, ip_address, user_agent)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
        )->execute([
            $user ? (int)$user['company_id'] : null,
            $user ? (int)$user['id'] : null,
            $action,
            $entityType,
            $entityId,
            $details ? json_encode($details, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : null,
            client_ip(),
            text_cut((string)($_SERVER['HTTP_USER_AGENT'] ?? ''), 255),
        ]);
    } catch (Throwable $ex) {
        error_log('audit_log failed: ' . $ex->getMessage());
    }
}

/**
 * Client IP as seen by PHP. X-Forwarded-For is deliberately NOT trusted: anyone
 * can forge it. If the site is later put behind a proxy such as Cloudflare,
 * change this one function.
 */
function client_ip(): string
{
    return text_cut((string)($_SERVER['REMOTE_ADDR'] ?? ''), 45);
}

/* ---------- Login throttling ---------- */

/** Too many recent failures for this identifier (username/email) or this IP? */
function login_throttled(string $identifier): bool
{
    $identifier = strtolower(trim($identifier));

    $st = db()->prepare(
        'SELECT
            SUM(identifier = ?) AS by_identifier,
            SUM(ip_address = ?) AS by_ip
         FROM login_attempts
         WHERE success = 0 AND created_at > (NOW() - INTERVAL 15 MINUTE)'
    );
    $st->execute([$identifier, client_ip()]);
    $row = $st->fetch();

    return (int)($row['by_identifier'] ?? 0) >= 5 || (int)($row['by_ip'] ?? 0) >= 20;
}

function record_login_attempt(string $identifier, bool $success): void
{
    try {
        db()->prepare('INSERT INTO login_attempts (identifier, ip_address, success) VALUES (?, ?, ?)')
            ->execute([text_cut(strtolower(trim($identifier)), 190), client_ip(), $success ? 1 : 0]);

        // Housekeeping: keep the table small.
        if (random_int(1, 50) === 1) {
            db()->exec('DELETE FROM login_attempts WHERE created_at < (NOW() - INTERVAL 7 DAY)');
        }
    } catch (Throwable $ex) {
        error_log('record_login_attempt failed: ' . $ex->getMessage());
    }
}
