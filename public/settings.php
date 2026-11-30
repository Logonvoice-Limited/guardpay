<?php
require __DIR__ . '/../src/bootstrap.php';
$user = require_admin();
$cid  = (int)$user['company_id'];
$pdo  = db();

if (is_post()) {
    csrf_check();
    $name = trim((string)($_POST['name'] ?? ''));
    $rate = parse_rate($_POST['default_daily_rate'] ?? '');
    $late = trim((string)($_POST['late_pay_percent'] ?? ''));

    if ($name === '') {
        flash('error', 'Enter the company name.');
    } elseif ($rate === false || $rate === null) {
        flash('error', 'Default daily rate must be a number of 0 or more.');
    } elseif (!is_numeric($late) || (float)$late < 0 || (float)$late > 100) {
        flash('error', 'Late pay percent must be between 0 and 100.');
    } else {
        $pdo->prepare('UPDATE companies SET name = ?, default_daily_rate = ?, late_pay_percent = ? WHERE id = ?')
            ->execute([$name, $rate, round((float)$late, 2), $cid]);
        flash('success', 'Settings saved. Earnings already recorded are not changed.');
    }
    redirect('settings.php');
}

$st = $pdo->prepare('SELECT * FROM companies WHERE id = ?');
$st->execute([$cid]);
$c = $st->fetch();

page_header('Settings', $user);
echo '<form method="post" class="card">' . csrf_field();
echo '<label>Company name</label><input name="name" value="' . e($c['name']) . '" required>';
echo '<label>Default daily rate (used when no guard, task, site or role rate applies)</label>';
echo '<input name="default_daily_rate" value="' . e($c['default_daily_rate']) . '" inputmode="decimal" required>';
echo '<label>Late pay percent (100 = a late day is paid in full)</label>';
echo '<input name="late_pay_percent" value="' . e($c['late_pay_percent']) . '" inputmode="decimal" required>';
echo '<p><button class="btn" type="submit">Save</button></p></form>';
echo '<p class="muted">Changing a rate only affects days marked from now on. Days already marked keep the rate they were recorded with.</p>';
page_footer();
