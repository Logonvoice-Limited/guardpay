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

page_header('Settings', $user, ['subtitle' => 'These rates apply company-wide. Site, role, task and personal rates override them, most specific first.']);

echo '<form method="post" class="card">' . csrf_field();
echo '<div class="card-head"><h2 style="margin:0">Company</h2></div>';
echo '<div class="grid-2">';
echo '<div><label>Company name</label><input name="name" value="' . e($c['name']) . '" required></div>';
echo '<div><label>Default daily rate</label><input name="default_daily_rate" value="' . e($c['default_daily_rate']) . '" inputmode="decimal" required>';
echo '<small class="muted">Used when a guard has no personal, task, site or role rate.</small></div>';
echo '<div><label>Late pay percent</label><input name="late_pay_percent" value="' . e($c['late_pay_percent']) . '" inputmode="decimal" required>';
echo '<small class="muted">100 = a late day is paid in full. 50 = half pay for a late day.</small></div>';
echo '</div>';
echo '<p style="margin:.9rem 0 0"><button class="btn" type="submit">Save settings</button></p></form>';

echo '<div class="card"><div class="card-head"><h2 style="margin:0">How pay is worked out</h2></div>';
echo '<p class="muted" style="margin:0">For each day, one rate is chosen &mdash; most specific rule wins: <strong>personal rate</strong> &gt; <strong>task rate</strong> &gt; <strong>site rate</strong> &gt; <strong>role rate</strong> &gt; this <strong>company default</strong>. Earnings are then: present = 100% of the rate, late = the late percent, absent or off = nothing.</p>';
echo '<p class="muted" style="margin:.6rem 0 0">Changing a rate only affects days marked from now on. Days already recorded keep the rate they were saved with.</p></div>';

page_footer();
