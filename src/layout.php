<?php
declare(strict_types=1);

function page_header(string $title, ?array $user = null): void
{
    $app  = config('app.name', 'GuardPay');
    $self = basename($_SERVER['SCRIPT_NAME']);

    echo '<!doctype html><html lang="en"><head><meta charset="utf-8">';
    echo '<meta name="viewport" content="width=device-width, initial-scale=1">';
    echo '<title>' . e($title) . ' · ' . e($app) . '</title>';
    echo '<link rel="stylesheet" href="assets/style.css">';
    echo '</head><body>';

    if ($user) {
        $links = [
            'dashboard.php'    => 'Dashboard',
            'register_day.php' => 'Daily Register',
        ];
        if (is_admin($user)) {
            $links += [
                'payroll.php' => 'Payroll',
                'guards.php'  => 'Guards',
                'sites.php'   => 'Sites',
                'roles.php'   => 'Roles',
                'tasks.php'   => 'Tasks',
                'users.php'   => 'Supervisors',
                'settings.php' => 'Settings',
            ];
        }

        echo '<header class="topbar"><div class="brand">' . e($app) . '</div><nav>';
        foreach ($links as $href => $label) {
            $cls = ($href === $self) ? ' class="active"' : '';
            echo '<a href="' . e($href) . '"' . $cls . '>' . e($label) . '</a>';
        }
        echo '<a href="logout.php">Log out (' . e($user['name']) . ')</a>';
        echo '</nav></header>';
    }

    echo '<main class="container">';
    foreach (flash_take() as $f) {
        echo '<div class="flash ' . e($f['type']) . '">' . e($f['message']) . '</div>';
    }
    echo '<h1>' . e($title) . '</h1>';
}

function page_footer(): void
{
    echo '</main></body></html>';
}
