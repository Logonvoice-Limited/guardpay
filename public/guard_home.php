<?php
/**
 * guard_home.php: a guard's own page after signing in.
 *
 * Deliberately minimal for now: who you are, your photo, your site and your account status.
 * Clocking in and out arrives with the GPS, QR and selfie phase, and it needs shifts to
 * exist first, so nothing here pretends otherwise.
 *
 * Rules:
 *   - Only guards belong here. Staff are sent to the dashboard.
 *   - A guard sees only their own record (looked up through the logged-in user id, never
 *     through anything in the URL), so there is no way to open another guard's page.
 *   - No pay, rates or other guards' data are read or shown.
 *
 * Needs migrations 001 and 002.
 */
require __DIR__ . '/../src/bootstrap.php';

header('Cache-Control: no-store');
header('X-Frame-Options: DENY');
header('X-Content-Type-Options: nosniff');

$user = require_login();
if ($user['role'] !== 'guard') {
    redirect('dashboard.php');
}

$app = (string)config('app.name', 'GuardPay');

$st = db()->prepare(
    'SELECT g.name, g.active AS guard_active, s.name AS site_name, s.active AS site_active,
            u.username, u.photo_path, c.name AS company_name
     FROM users u
     JOIN companies c ON c.id = u.company_id
     LEFT JOIN guards g ON g.user_id = u.id AND g.company_id = u.company_id
     LEFT JOIN sites s  ON s.id = g.site_id
     WHERE u.id = ? LIMIT 1'
);
$st->execute([(int)$user['id']]);
$me = $st->fetch() ?: [];

$name     = (string)($me['name'] ?? $user['name']);
$hasGuard = isset($me['site_name']) && $me['site_name'] !== null;
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="theme-color" content="#12283b">
<meta name="robots" content="noindex, nofollow">
<title>My page · <?= e($app) ?></title>
<style>
  :root { --ink: #12283b; --ink-2: #1d3a54; --hivis: #d8f03c; --text: #17222c; --muted: #5d6b76; --line: #dde3e1; --link: #135a8c; --info-bg: #e3eef8; --info: #164e7e; }
  * { box-sizing: border-box; }
  body {
    margin: 0; min-height: 100vh;
    font: 16px/1.5 system-ui, -apple-system, "Segoe UI", Roboto, "Helvetica Neue", sans-serif;
    color: var(--text);
    background: radial-gradient(120% 70% at 20% 0%, #1f4262 0%, var(--ink) 45%, #0b1a28 100%) fixed;
    display: flex; flex-direction: column; align-items: center; padding: 1.25rem 1rem 2rem;
  }
  .brand { display: flex; align-items: center; gap: .6rem; color: #fff; font-weight: 750; font-size: 1.2rem; margin: .5rem 0 1.25rem; }
  .brand svg { width: 32px; height: 32px; }
  .card { width: 100%; max-width: 440px; background: #fff; border-radius: 16px; padding: 1.5rem 1.35rem 1.6rem; box-shadow: 0 18px 50px rgba(0, 0, 0, .35); }
  .me { display: flex; align-items: center; gap: 1rem; }
  .photo { width: 84px; height: 84px; flex: none; border-radius: 50%; object-fit: cover; border: 3px solid var(--hivis); background: #e8edeb; }
  .initials { display: grid; place-items: center; font-weight: 750; font-size: 1.6rem; color: var(--ink); background: var(--hivis); }
  h1 { font-size: 1.35rem; line-height: 1.25; margin: 0; color: var(--ink); }
  .who { color: var(--muted); font-size: .92rem; margin: .1rem 0 0; }
  dl { margin: 1.2rem 0 0; border-top: 1px solid var(--line); }
  .row { display: flex; justify-content: space-between; gap: 1rem; padding: .7rem 0; border-bottom: 1px solid var(--line); }
  dt { color: var(--muted); }
  dd { margin: 0; font-weight: 650; text-align: right; }
  .note { margin: 1.1rem 0 0; padding: .75rem .9rem; border-radius: 9px; background: var(--info-bg); color: var(--info); font-size: .95rem; }
  .out { display: block; width: 100%; min-height: 48px; margin-top: 1.2rem; padding: .7rem 1rem; border: 1px solid var(--ink); border-radius: 10px; background: #fff; color: var(--ink); font-weight: 700; text-align: center; text-decoration: none; }
  .out:hover { background: #eef2f3; }
</style>
</head>
<body>
<div class="brand">
  <svg viewBox="0 0 40 40" aria-hidden="true">
    <path d="M20 3 5 9v10c0 9.4 6.2 16.2 15 18 8.8-1.8 15-8.6 15-18V9L20 3Z" fill="#d8f03c"/>
    <path d="m13 20 5 5 9-10" fill="none" stroke="#12283b" stroke-width="3.4" stroke-linecap="round" stroke-linejoin="round"/>
  </svg>
  <?= e($app) ?>
</div>

<main class="card">
  <div class="me">
    <?php if (!empty($me['photo_path'])): ?>
      <img class="photo" src="photo.php?u=<?= (int)$user['id'] ?>" alt="Your photo" width="84" height="84">
    <?php else: ?>
      <span class="photo initials" aria-hidden="true"><?= e(initials($name)) ?></span>
    <?php endif; ?>
    <div>
      <h1>Hello, <?= e($name) ?></h1>
      <p class="who"><?= e((string)($me['company_name'] ?? '')) ?><?= !empty($me['username']) ? ' · @' . e((string)$me['username']) : '' ?></p>
    </div>
  </div>

  <dl>
    <div class="row"><dt>Your site</dt><dd><?= $hasGuard ? e((string)$me['site_name']) : 'Not assigned yet' ?></dd></div>
    <div class="row"><dt>Account</dt><dd>Active</dd></div>
  </dl>

  <?php if ($hasGuard && (!(int)$me['guard_active'] || !(int)$me['site_active'])): ?>
    <p class="note">Your guard record or site is switched off at the moment. Please speak to your supervisor.</p>
  <?php elseif (!$hasGuard): ?>
    <p class="note">You are not assigned to a site yet. Please speak to your supervisor.</p>
  <?php else: ?>
    <p class="note">Clocking in and out, your shifts and your attendance history are coming soon. For now your supervisor records your attendance as usual.</p>
  <?php endif; ?>

  <a class="out" href="logout.php">Log out</a>
</main>
</body>
</html>
