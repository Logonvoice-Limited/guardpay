<?php
declare(strict_types=1);

/**
 * Shared page shell for every signed-in page.
 *
 *   page_header('Guards', $user);                                   // unchanged for existing pages
 *   page_header('Kofi · 2026-11', $user, [                          // optional extras
 *       'crumbs'   => [['Payroll', 'payroll.php'], ['Kofi']],
 *       'subtitle' => 'Daily records for the month',
 *       'active'   => 'payroll.php',
 *   ]);
 *
 * Navigation:
 *   - Floating bar at the bottom: the daily-work pages (Home, Daily Register, Payroll) + Menu.
 *   - Sidebar: management pages (Guards, Sites, Roles, Tasks, Supervisors, Settings), the tour,
 *     and the account. Always visible on desktop for admins; on phones it slides in on Menu.
 *     Scheduling pages (Roster, Shifts, Guard sites) follow permissions and appear here for
 *     everyone who may use them, so the bottom bar does not get crowded.
 */

/** Small line icons (24x24 viewBox), drawn inline so nothing has to be downloaded. */
function icon(string $name): string
{
    static $paths = [
        'home'     => '<path d="M3 11 12 4l9 7"/><path d="M5 10v10h14V10"/>',
        'register' => '<rect x="6" y="4" width="12" height="17" rx="2"/><path d="M9 4h6v3H9z"/><path d="m9.5 14 2 2 3.5-4"/>',
        'payroll'  => '<rect x="3" y="6" width="18" height="13" rx="2"/><path d="M3 10h18"/><circle cx="16.5" cy="14.5" r="1"/>',
        'guards'   => '<circle cx="9" cy="8" r="3.2"/><path d="M3 20c0-3.3 2.7-6 6-6s6 2.7 6 6"/><path d="M16 5.2a3 3 0 0 1 0 5.6"/><path d="M18 14.4c1.8.8 3 2.6 3 5.6"/>',
        'sites'    => '<path d="M12 21s7-6.2 7-11.5A7 7 0 0 0 5 9.5C5 14.8 12 21 12 21Z"/><circle cx="12" cy="9.5" r="2.5"/>',
        'roles'    => '<circle cx="12" cy="9" r="5"/><path d="m9 13.5-1.5 7L12 18l4.5 2.5-1.5-7"/>',
        'tasks'    => '<path d="M9 6h11M9 12h11M9 18h11"/><path d="M4 6h.01M4 12h.01M4 18h.01"/>',
        'super'    => '<path d="M12 3 4 6v6c0 4.5 3.2 7.8 8 9 4.8-1.2 8-4.5 8-9V6l-8-3Z"/>',
        'settings' => '<path d="M4 7h10M18 7h2M4 17h2M10 17h10"/><circle cx="16" cy="7" r="2"/><circle cx="8" cy="17" r="2"/>',
        'help'     => '<circle cx="12" cy="12" r="9"/><path d="M9.4 9.4a2.7 2.7 0 1 1 3.9 2.4c-.9.5-1.3 1-1.3 2"/><path d="M12 17h.01"/>',
        'menu'     => '<path d="M4 7h16M4 12h16M4 17h16"/>',
        'team'     => '<circle cx="12" cy="8" r="3.2"/><path d="M5 20c0-3.9 3.1-7 7-7s7 3.1 7 7"/>',
        'approve'  => '<circle cx="12" cy="12" r="9"/><path d="m8.5 12.5 2.5 2.5 4.5-5"/>',
        'roster'   => '<rect x="4" y="5" width="16" height="15" rx="2"/><path d="M4 10h16M9 3v4M15 3v4"/><path d="m9.5 15 1.8 1.8 3.4-3.6"/>',
        'shift'    => '<circle cx="12" cy="12" r="9"/><path d="M12 7v5l3.5 2"/>',
        'key'      => '<circle cx="8" cy="15" r="4"/><path d="m11 12 9-9M16 7l3 3"/>',
        'close'    => '<path d="M6 6l12 12M18 6 6 18"/>',
        'logout'   => '<path d="M15 4h3a2 2 0 0 1 2 2v12a2 2 0 0 1-2 2h-3"/><path d="M10 8l-4 4 4 4"/><path d="M6 12h10"/>',
    ];
    return '<svg class="i" viewBox="0 0 24 24" aria-hidden="true">' . ($paths[$name] ?? '') . '</svg>';
}

/** The GuardPay shield mark. */
function brand_mark(): string
{
    return '<svg class="mark" viewBox="0 0 40 40" aria-hidden="true">'
         . '<path d="M20 3 5 9v10c0 9.4 6.2 16.2 15 18 8.8-1.8 15-8.6 15-18V9L20 3Z" fill="#d8f03c"/>'
         . '<path d="m13 20 5 5 9-10" fill="none" stroke="#12283b" stroke-width="3.4" stroke-linecap="round" stroke-linejoin="round"/></svg>';
}

/** Up to two initials for the avatar circle. */
function initials(string $name): string
{
    $out = '';
    foreach (array_slice(preg_split('/\s+/u', trim($name)) ?: [], 0, 2) as $part) {
        $out .= function_exists('mb_substr') ? mb_substr($part, 0, 1, 'UTF-8') : substr($part, 0, 1);
    }
    return function_exists('mb_strtoupper') ? mb_strtoupper($out, 'UTF-8') : strtoupper($out);
}

/**
 * Guard registrations waiting for this person to decide (their own sites only).
 * Cached per request. Returns 0 rather than failing if the tables are not there yet.
 */
function pending_count(array $user): int
{
    static $cache = [];
    $uid = (int)$user['id'];
    if (isset($cache[$uid])) {
        return $cache[$uid];
    }
    try {
        $ids = array_map('intval', array_column(accessible_sites($user), 'id'));
        if (!$ids) {
            return $cache[$uid] = 0;
        }
        $in = implode(',', array_fill(0, count($ids), '?'));
        $st = db()->prepare(
            "SELECT COUNT(*) FROM users u JOIN guards g ON g.user_id = u.id
             WHERE u.company_id = ? AND u.role = 'guard' AND u.status = 'pending' AND g.site_id IN ({$in})"
        );
        $st->execute(array_merge([(int)$user['company_id']], $ids));
        return $cache[$uid] = (int)$st->fetchColumn();
    } catch (Throwable $ex) {
        error_log('pending_count failed: ' . $ex->getMessage());
        return $cache[$uid] = 0;
    }
}

/** A small count bubble for a menu item. Empty when there is nothing to show. */
function nav_badge(int $n, bool $dock = false): string
{
    if ($n < 1) {
        return '';
    }
    $text = $n > 99 ? '99+' : (string)$n;
    $css  = $dock
        ? 'position:absolute;top:2px;left:calc(50% + 6px);background:#e5484d;color:#fff;'
        : 'margin-left:auto;background:#d8f03c;color:#12283b;';
    return '<b style="' . $css . 'min-width:1.35rem;height:1.35rem;padding:0 .35rem;border-radius:99px;font-size:.75rem;'
         . 'line-height:1.35rem;text-align:center;font-weight:750" aria-label="' . $n . ' waiting">' . $text . '</b>';
}

/**
 * The two menus for this user.
 * dock = daily work (floating bar). side = management (sidebar), admins only.
 *
 * @return array{dock: array, side: array}
 */
function nav_items(?array $user): array
{
    if (!$user) {
        return ['dock' => [], 'side' => []];
    }
    // The bottom bar follows permissions, so nobody is shown a page that would refuse them.
    $dock = [];
    if (can('attendance.view', $user)) {
        $dock[] = ['dashboard.php',    'Home',     'home'];
        $dock[] = ['register_day.php', 'Register', 'register'];
    }
    // People pages follow permissions. Admins find them in the sidebar; everyone else in
    // the bottom bar, because they have no sidebar menu.
    $people = [];
    if (can('guards.view', $user)) {
        $people[] = ['team.php', 'Team', 'team'];
    }
    if (can('guards.create', $user)) {
        $people[] = ['codes.php', 'Join codes', 'key'];
    }
    if (can('guards.approve', $user)) {
        $people[] = ['approvals.php', 'Approvals', 'approve', pending_count($user)];
    }

    // Scheduling pages follow permissions too, and every one of them is limited to the
    // user's own sites. They live in the sidebar (Menu button) for every role.
    $schedule = [];
    if (can('shifts.view', $user)) {
        $schedule[] = ['roster.php', 'Roster', 'roster'];
        $schedule[] = ['shifts.php', 'Shifts', 'shift'];
    }
    if (can('guards.edit', $user)) {
        $schedule[] = ['guard_sites.php', 'Guard sites', 'sites'];
    }

    // The pages below are still admin-only; they move to permissions one at a time,
    // each with its own site scoping, so managers never see more than their sites.
    $side = $schedule;
    if (!is_admin($user)) {
        $dock = array_merge($dock, $people);
    }
    if (is_admin($user)) {
        $dock[] = ['payroll.php', 'Payroll', 'payroll'];
        $side   = [
            ...$people,
            ...$schedule,
            ['guards.php',   'Guards',      'guards'],
            ['sites.php',    'Sites',       'sites'],
            ['roles.php',    'Roles',       'roles'],
            ['tasks.php',    'Tasks',       'tasks'],
            ['users.php',    'Supervisors', 'super'],
            ['settings.php', 'Settings',    'settings'],
        ];
    }
    return ['dock' => $dock, 'side' => $side];
}

/** page_header() tells page_footer() who is signed in and which page is active. */
function layout_ctx(?array $set = null): array
{
    static $ctx = ['user' => null, 'active' => ''];
    if ($set !== null) {
        $ctx = $set;
    }
    return $ctx;
}

function page_header(string $title, ?array $user = null, array $opts = []): void
{
    $app  = (string)config('app.name', 'GuardPay');
    $self = basename($_SERVER['SCRIPT_NAME']);

    // Pages that belong under another menu item keep that item highlighted.
    $parents = ['payroll_guard.php' => 'payroll.php', 'payroll_export.php' => 'payroll.php'];
    $active  = (string)($opts['active'] ?? ($parents[$self] ?? $self));
    layout_ctx(['user' => $user, 'active' => $active]);

    // Changing the stylesheet changes this number, so phones never keep an old copy.
    $v = @filemtime(__DIR__ . '/../public/assets/style.css') ?: 1;

    $favicon = 'data:image/svg+xml,' . rawurlencode(
        '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 40 40"><path d="M20 3 5 9v10c0 9.4 6.2 16.2 15 18 8.8-1.8 15-8.6 15-18V9L20 3Z" fill="#12283b"/><path d="m13 20 5 5 9-10" fill="none" stroke="#d8f03c" stroke-width="3.4" stroke-linecap="round" stroke-linejoin="round"/></svg>'
    );

    $admin = $user && is_admin($user);
    $nav   = nav_items($user);

    echo '<!doctype html><html lang="en"><head><meta charset="utf-8">';
    echo '<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">';
    echo '<meta name="theme-color" content="#12283b">';
    echo '<title>' . e($title) . ' · ' . e($app) . '</title>';
    echo '<link rel="icon" href="' . e($favicon) . '">';
    echo '<link rel="stylesheet" href="assets/style.css?v=' . (int)$v . '">';
    echo '<link rel="stylesheet" href="assets/tour.css?v=' . (int)$v . '">';
    echo '</head><body class="app' . ($admin ? ' has-side' : '') . ($user ? ' has-dock' : '') . '">';

    // ---- Sidebar (slide-in on phones, fixed on desktop for admins) ----
    if ($user) {
        echo '<aside class="side" id="side" aria-label="Menu">';
        echo '<div class="side-head"><a class="brand" href="dashboard.php">' . brand_mark() . '<span>' . e($app) . '</span></a>';
        echo '<button type="button" class="side-close" id="sideClose" aria-label="Close menu">' . icon('close') . '</button></div>';

        if ($nav['side']) {
            echo '<div class="side-label">Manage</div><nav class="side-nav">';
            foreach ($nav['side'] as $item) {
                [$href, $label, $ic] = $item;
                $cls = ($href === $active) ? ' class="active" aria-current="page"' : '';
                echo '<a href="' . e($href) . '"' . $cls . '>' . icon($ic) . '<span>' . e($label) . '</span>'
                   . nav_badge((int)($item[3] ?? 0)) . '</a>';
            }
            echo '</nav>';
        } else {
            echo '<p class="side-note">' . ($user && can('attendance.mark', $user)
                ? 'You mark attendance for your own sites. Use the bar at the bottom to move around.'
                : 'You can view attendance for your own sites. Use the bar at the bottom to move around.') . '</p>';
        }

        // The tour: restartable any time, self-paced, once per user by default.
        echo '<div class="side-label">Help</div><nav class="side-nav">';
        echo '<a href="#" data-tour-restart>' . icon('help') . '<span>Take the tour</span></a>';
        echo '</nav>';

        echo '<div class="side-user"><span class="avatar">' . e(initials((string)$user['name'])) . '</span>';
        echo '<span class="side-who"><strong>' . e($user['name']) . '</strong><small>' . e(ucfirst((string)$user['role'])) . '</small></span>';
        echo '<a class="side-out" href="logout.php" title="Log out">' . icon('logout') . '<span>Log out</span></a></div>';
        echo '</aside><div class="scrim" id="scrim"></div>';
    }

    echo '<div class="shell">';

    // ---- Slim top bar (phones, supervisors, and the sign-in pages) ----
    echo '<header class="topbar"><div class="topbar-in">';
    echo '<a class="brand" href="' . ($user ? 'dashboard.php' : 'login.php') . '">' . brand_mark() . '<span>' . e($app) . '</span></a>';
    echo '</div></header>';

    echo '<main class="container">';

    if (!empty($opts['crumbs'])) {
        echo '<nav class="crumbs" aria-label="Breadcrumb">';
        $last = count($opts['crumbs']) - 1;
        foreach ($opts['crumbs'] as $n => $crumb) {
            if ($n > 0) {
                echo '<span class="sep" aria-hidden="true">/</span>';
            }
            if ($n === $last || empty($crumb[1])) {
                echo '<span aria-current="page">' . e($crumb[0]) . '</span>';
            } else {
                echo '<a href="' . e($crumb[1]) . '">' . e($crumb[0]) . '</a>';
            }
        }
        echo '</nav>';
    }

    foreach (flash_take() as $f) {
        echo '<div class="flash ' . e($f['type']) . '" role="status">' . e($f['message']) . '</div>';
    }

    echo '<h1>' . e($title) . '</h1>';
    if (!empty($opts['subtitle'])) {
        echo '<p class="lede">' . e($opts['subtitle']) . '</p>';
    }
}

function page_footer(): void
{
    $ctx  = layout_ctx();
    $user = $ctx['user'];

    echo '</main>';
    echo '<footer class="site-foot">' . e((string)config('app.name', 'GuardPay')) . ' by Logonvoice Limited</footer>';
    echo '</div>'; // .shell

    if ($user) {
        $nav = nav_items($user);
        echo '<nav class="dock" aria-label="Main">';
        foreach ($nav['dock'] as $item) {
            [$href, $label, $ic] = $item;
            $n  = (int)($item[3] ?? 0);
            $on = ($href === $ctx['active']);
            echo '<a href="' . e($href) . '"' . ($on ? ' class="active" aria-current="page"' : '')
               . ($n > 0 ? ' style="position:relative"' : '') . '>' . icon($ic) . '<span>' . e($label) . '</span>'
               . nav_badge($n, true) . '</a>';
        }
        echo '<button type="button" class="menu-btn" id="menuBtn" aria-controls="side" aria-expanded="false">' . icon('menu') . '<span>Menu</span></button>';
        echo '</nav>';

        // Open / close the sidebar on phones.
        echo '<script>(function(){'
           . 'var b=document.getElementById("menuBtn"),s=document.getElementById("side"),c=document.getElementById("scrim"),x=document.getElementById("sideClose");'
           . 'if(!b||!s){return}'
           . 'function set(o){s.classList.toggle("open",o);c.classList.toggle("show",o);b.setAttribute("aria-expanded",o?"true":"false");document.body.classList.toggle("noscroll",o)}'
           . 'b.addEventListener("click",function(){set(!s.classList.contains("open"))});'
           . 'c.addEventListener("click",function(){set(false)});'
           . 'x.addEventListener("click",function(){set(false)});'
           . 'document.addEventListener("keydown",function(e){if(e.key==="Escape"){set(false)}});'
           . '})();</script>';

        // The interactive, self-paced tour (config + engine).
        tour_render($user);
    }
    echo '</body></html>';
}