<?php
require __DIR__ . '/../src/bootstrap.php';

$pdo = db();
$userCount = (int)$pdo->query('SELECT COUNT(*) FROM users')->fetchColumn();

if ($userCount > 0 && !config('app.allow_registration', false)) {
    http_response_code(403);
    exit('Registration is closed. Ask your administrator for an account.');
}

$errors = [];
$old = ['company' => '', 'name' => '', 'email' => '', 'rate' => ''];

if (is_post()) {
    csrf_check();
    $old['company'] = trim((string)($_POST['company'] ?? ''));
    $old['name']    = trim((string)($_POST['name'] ?? ''));
    $old['email']   = strtolower(trim((string)($_POST['email'] ?? '')));
    $old['rate']    = trim((string)($_POST['rate'] ?? ''));
    $pass           = (string)($_POST['password'] ?? '');
    $rate           = parse_rate($old['rate']);

    if ($old['company'] === '') $errors[] = 'Enter the company name.';
    if ($old['name'] === '')    $errors[] = 'Enter your name.';
    if (!filter_var($old['email'], FILTER_VALIDATE_EMAIL)) $errors[] = 'Enter a valid email.';
    if (strlen($pass) < 8)      $errors[] = 'Password must be at least 8 characters.';
    if ($rate === false)        $errors[] = 'Default daily rate must be a number of 0 or more, or blank.';

    if (!$errors) {
        $exists = $pdo->prepare('SELECT 1 FROM users WHERE email = ?');
        $exists->execute([$old['email']]);
        if ($exists->fetchColumn()) {
            $errors[] = 'That email is already registered.';
        }
    }

    if (!$errors) {
        $pdo->beginTransaction();
        try {
            $pdo->prepare('INSERT INTO companies (name, default_daily_rate) VALUES (?, ?)')
                ->execute([$old['company'], $rate ?? 0]);
            $companyId = (int)$pdo->lastInsertId();

            $pdo->prepare('INSERT INTO users (company_id, name, email, password_hash, role) VALUES (?, ?, ?, ?, ?)')
                ->execute([$companyId, $old['name'], $old['email'], password_hash($pass, PASSWORD_DEFAULT), 'admin']);
            $userId = (int)$pdo->lastInsertId();

            $pdo->commit();
        } catch (Throwable $ex) {
            $pdo->rollBack();
            throw $ex;
        }
        login_user($userId);
        flash('success', 'Company created. Start by adding a site, then your guards.');
        redirect('dashboard.php');
    }
}

page_header('Create company');
echo '<div class="narrow card">';
foreach ($errors as $err) {
    echo '<div class="flash error">' . e($err) . '</div>';
}
echo '<form method="post">' . csrf_field();
echo '<label>Company name</label><input name="company" value="' . e($old['company']) . '" required>';
echo '<label>Your name (admin)</label><input name="name" value="' . e($old['name']) . '" required>';
echo '<label>Email</label><input type="email" name="email" value="' . e($old['email']) . '" required>';
echo '<label>Password (8+ characters)</label><input type="password" name="password" required>';
echo '<label>Default daily rate (optional)</label><input name="rate" value="' . e($old['rate']) . '" inputmode="decimal">';
echo '<p><button class="btn" type="submit">Create</button></p></form>';
echo '</div>';
page_footer();
