<?php
require __DIR__ . '/../src/bootstrap.php';

if (current_user()) {
    redirect('dashboard.php');
}

$error = '';

if (is_post()) {
    csrf_check();
    $email = strtolower(trim((string)($_POST['email'] ?? '')));
    $pass  = (string)($_POST['password'] ?? '');

    $st = db()->prepare('SELECT id, password_hash, active FROM users WHERE email = ? LIMIT 1');
    $st->execute([$email]);
    $u = $st->fetch();

    if ($u && (int)$u['active'] && password_verify($pass, $u['password_hash'])) {
        login_user((int)$u['id']);
        redirect('dashboard.php');
    }
    $error = 'Invalid email or password.';
}

page_header('Log in');
echo '<div class="narrow card">';
if ($error) {
    echo '<div class="flash error">' . e($error) . '</div>';
}
echo '<form method="post">' . csrf_field();
echo '<label>Email</label><input type="email" name="email" required autofocus>';
echo '<label>Password</label><input type="password" name="password" required>';
echo '<p><button class="btn" type="submit">Log in</button></p></form>';
echo '</div>';
page_footer();
