<?php
require __DIR__ . '/../src/bootstrap.php';
$user = require_login();
$cid  = (int)$user['company_id'];
$pdo  = db();

$co = $pdo->prepare('SELECT * FROM companies WHERE id = ?');
$co->execute([$cid]);
$company = $co->fetch();

page_header('Dashboard', $user);
echo '<p>Welcome, <strong>' . e($user['name']) . '</strong> (' . e($user['role']) . ') · ' . e($company['name']) . '</p>';

if (is_admin($user)) {
    $count = function (string $sql) use ($pdo, $cid): int {
        $st = $pdo->prepare($sql);
        $st->execute([$cid]);
        return (int)$st->fetchColumn();
    };
    $sites  = $count('SELECT COUNT(*) FROM sites WHERE company_id = ? AND active = 1');
    $guards = $count('SELECT COUNT(*) FROM guards WHERE company_id = ? AND active = 1');

    echo '<div class="grid-2">';
    echo '<div class="card"><strong>' . $sites . '</strong> active sites · <a href="sites.php">manage</a></div>';
    echo '<div class="card"><strong>' . $guards . '</strong> active guards · <a href="guards.php">manage</a></div>';
    echo '</div>';

    if ((float)$company['default_daily_rate'] <= 0) {
        echo '<div class="flash info">The company default daily rate is 0. Set it under <a href="settings.php">Settings</a> (or give sites, roles, tasks or guards their own rates), otherwise earnings will be 0.</div>';
    }
    if ($sites === 0) {
        echo '<div class="flash info">Next step: <a href="sites.php">add your first site</a>.</div>';
    } elseif ($guards === 0) {
        echo '<div class="flash info">Next step: <a href="guards.php">add your guards</a>.</div>';
    }
} else {
    $mine = accessible_sites($user);
    echo '<div class="card"><strong>Your sites:</strong> ';
    echo $mine ? e(implode(', ', array_column($mine, 'name'))) : 'none assigned yet. Ask your admin.';
    echo '</div>';
}

echo '<p><a class="btn" href="register_day.php">Open today\'s register</a></p>';
page_footer();
