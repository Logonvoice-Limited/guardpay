<?php
/**
 * pending_approval.php: the screen a guard sees right after registering.
 *
 * Static on purpose: it carries no token, code or personal detail, needs no login, and
 * reads nothing from the database, so it is safe to open or bookmark at any time.
 * join.php sends guards here. (invite.php shows its own copy of this message after an
 * invitation registration.)
 */
require __DIR__ . '/../src/bootstrap.php';

header('Cache-Control: no-store');
header('X-Frame-Options: DENY');
header('X-Content-Type-Options: nosniff');

$app = config('app.name', 'GuardPay');
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="theme-color" content="#12283b">
<meta name="robots" content="noindex, nofollow">
<title>Waiting for approval · <?= e($app) ?></title>
<style>
  :root { --ink: #12283b; --ink-2: #1d3a54; --hivis: #d8f03c; --text: #17222c; --muted: #5d6b76; --link: #135a8c; }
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
  .card { width: 100%; max-width: 440px; background: #fff; border-radius: 16px; padding: 1.5rem 1.35rem 1.6rem; box-shadow: 0 18px 50px rgba(0, 0, 0, .35); text-align: center; }
  .big { font-size: 2.6rem; line-height: 1; margin-bottom: .6rem; }
  h1 { font-size: 1.45rem; line-height: 1.25; margin: 0 0 .3rem; color: var(--ink); }
  p { margin: 0 0 1rem; color: var(--muted); }
  a { color: var(--link); }
  .go { display: inline-block; min-height: 48px; padding: .75rem 1.4rem; border-radius: 10px; background: var(--ink); color: #fff; font-weight: 700; text-decoration: none; }
  .go:hover { background: var(--ink-2); }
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
  <div class="big" aria-hidden="true">&#10003;</div>
  <h1>You are registered</h1>
  <p>Your supervisor will check your photo and details and approve your account. You can log in once that is done.</p>
  <p><a class="go" href="login.php">Go to the login page</a></p>
  <p style="margin:0;font-size:.85rem">If you try to log in before you are approved, you will see a message saying you are still waiting.</p>
</main>
</body>
</html>
