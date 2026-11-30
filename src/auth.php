<?php
declare(strict_types=1);

/**
 * Returns the logged-in user (with company_id and role) or null.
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

    $st = db()->prepare('SELECT id, company_id, name, email, role, active FROM users WHERE id = ? LIMIT 1');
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

function require_admin(): array
{
    $user = require_login();
    if ($user['role'] !== 'admin') {
        http_response_code(403);
        exit('Admins only.');
    }
    return $user;
}

function is_admin(array $user): bool
{
    return $user['role'] === 'admin';
}

/**
 * Active sites this user may work with.
 * Admin: every active site in the company. Supervisor: only assigned active sites.
 */
function accessible_sites(array $user): array
{
    if (is_admin($user)) {
        $st = db()->prepare('SELECT * FROM sites WHERE company_id = ? AND active = 1 ORDER BY name');
        $st->execute([(int)$user['company_id']]);
    } else {
        $st = db()->prepare(
            'SELECT s.* FROM sites s
             JOIN supervisor_sites ss ON ss.site_id = s.id
             WHERE ss.user_id = ? AND s.company_id = ? AND s.active = 1
             ORDER BY s.name'
        );
        $st->execute([(int)$user['id'], (int)$user['company_id']]);
    }
    return $st->fetchAll();
}
