<?php
require __DIR__ . '/../src/bootstrap.php';

header('X-Frame-Options: DENY');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: same-origin');

/** Where a signed-in user lands. Guards go to their own page once it exists. */
function post_login_url(array $user): string
{
    if ($user['role'] === 'guard') {
        return is_file(__DIR__ . '/guard_home.php') ? 'guard_home.php' : '';
    }
    return 'dashboard.php';
}

if ($me = current_user()) {
    $to = post_login_url($me);
    if ($to !== '') {
        redirect($to);
    }
    logout_user(); // a guard account with no guard page yet: do not leave it half signed in
    session_start();
}

// A real bcrypt hash of a throwaway string. Verified when the account does not
// exist, so a wrong username takes as long as a wrong password.
const DUMMY_HASH = '$2y$10$mQ/WDp3ji1K8geKGPy479e/mqhV0IUb5nV8uUcAigDTfV/L3XdZMa';

$error      = '';
$identifier = '';
$dbDown     = false;
$noUsers    = false;

try {
    if (is_post()) {
        csrf_check();
        $identifier = strtolower(trim((string)($_POST['identifier'] ?? '')));
        $pass       = (string)($_POST['password'] ?? '');

        if ($identifier === '' || $pass === '') {
            $error = 'Enter your email or username and your password.';
        } elseif (login_throttled($identifier)) {
            // Do not record this attempt: it would extend the lockout for the real owner.
            audit_log('login.throttled');
            $error = 'Too many failed attempts. Please wait 15 minutes and try again.';
        } else {
            // Emails contain "@", usernames never do, so the two cannot collide.
            $column = strpos($identifier, '@') !== false ? 'email' : 'username';
            $st = db()->prepare("SELECT id, company_id, role, password_hash, active, status FROM users WHERE {$column} = ? LIMIT 1");
            $st->execute([$identifier]);
            $u = $st->fetch();

            $passwordOk = password_verify($pass, $u ? $u['password_hash'] : DUMMY_HASH) && $u;
            $ok         = $passwordOk && (int)$u['active'];

            if ($passwordOk && !$ok) {
                // Right password, but the account may not sign in yet. Saying why is safe here,
                // because only the real owner of the password gets this far. It is not a failed
                // attempt, so it does not count towards the lockout.
                record_login_attempt($identifier, true);
                audit_log('login.blocked', 'user', (int)$u['id'], ['status' => $u['status']], $u);
                $error = match ($u['status']) {
                    'pending'  => 'Your registration is waiting for approval. Your supervisor will let you know once your account is active.',
                    'rejected' => 'Your registration was not approved. Please speak to your supervisor.',
                    default    => 'This account is not active. Please contact your administrator.',
                };
            } elseif ($ok && post_login_url($u) === '') {
                $error = 'Guard self-service is not available yet. Please see your supervisor.';
            } elseif ($ok) {
                record_login_attempt($identifier, true);
                if (password_needs_rehash($u['password_hash'], PASSWORD_DEFAULT)) {
                    db()->prepare('UPDATE users SET password_hash = ? WHERE id = ?')
                        ->execute([password_hash($pass, PASSWORD_DEFAULT), (int)$u['id']]);
                }
                login_user((int)$u['id']);
                audit_log('login.success', 'user', (int)$u['id'], [], $u);
                redirect(post_login_url($u));
            } else {
                record_login_attempt($identifier, false);
                // Known account: log it against that account. Unknown: log nothing typed
                // by the visitor, since people sometimes paste a password into this box.
                audit_log('login.failed', $u ? 'user' : null, $u ? (int)$u['id'] : null, [], $u ?: null);
                usleep(400000); // small pause on a failed attempt
                $error = 'Invalid email, username or password.';
            }
        }
    }

    // A brand-new install has no users yet, so offer the one-time company setup.
    $noUsers = (int)db()->query('SELECT COUNT(*) FROM users')->fetchColumn() === 0;
} catch (Throwable $ex) {
    // Never show a blank 500 page: log the real reason, tell the visitor something useful.
    error_log('GuardPay login: ' . $ex->getMessage());
    $dbDown = true;
    $error  = '';
}

$canRegister = !$dbDown && ($noUsers || (bool)config('app.allow_registration', false));
$app         = config('app.name', 'GuardPay');
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="theme-color" content="#12283b">
<title>Log in �� <?= e($app) ?></title>
<style>
  :root {
    --ink: #12283b; --ink-2: #1d3a54; --hivis: #d8f03c;
    --paper: #f1f4f3; --line: #dde3e1; --text: #17222c; --muted: #5d6b76;
    --link: #135a8c; --bad: #9b1c1c; --bad-bg: #fde0de;
  }
  * { box-sizing: border-box; }
  html, body { height: 100%; }
  body {
    margin: 0;
    font: 16px/1.5 system-ui, -apple-system, "Segoe UI", Roboto, "Helvetica Neue", sans-serif;
    color: var(--text);
    background: var(--paper);
    display: grid;
    grid-template-columns: minmax(0, 1.15fr) minmax(0, 1fr);
    min-height: 100vh;
  }

  /* ---------- Left: the scene ---------- */
  .stage {
    position: relative;
    overflow: hidden;
    color: #fff;
    background: radial-gradient(120% 90% at 20% 10%, #1f4262 0%, var(--ink) 55%, #0b1a28 100%);
    display: flex;
    flex-direction: column;
    justify-content: space-between;
    padding: 2.25rem 2.5rem;
  }
  #scene { position: absolute; inset: 0; width: 100%; height: 100%; display: block; }
  .stage > :not(canvas) { position: relative; z-index: 1; }
  .brand { display: flex; align-items: center; gap: .65rem; font-weight: 750; font-size: 1.25rem; letter-spacing: .01em; }
  .brand svg { width: 34px; height: 34px; flex: none; }
  .pitch { max-width: 30rem; }
  .pitch h1 { font-size: clamp(1.9rem, 3.4vw, 2.9rem); line-height: 1.1; letter-spacing: -.02em; margin: 0 0 .9rem; }
  .pitch p { margin: 0; color: #b9cbdb; font-size: 1.05rem; max-width: 26rem; }
  .stage small { color: #7f97ab; }

  /* ---------- Right: the form ---------- */
  .panel { display: flex; align-items: center; justify-content: center; padding: 2rem 1.25rem; }
  .box { width: 100%; max-width: 390px; }
  .box h2 { font-size: 1.6rem; line-height: 1.2; letter-spacing: -.01em; margin: 0 0 .35rem; color: var(--ink); }
  .box .sub { margin: 0 0 1.5rem; color: var(--muted); }
  label { display: block; font-weight: 600; font-size: .9rem; margin: 1rem 0 .3rem; color: var(--ink); }
  input {
    width: 100%; min-height: 48px; padding: .6rem .8rem;
    border: 1px solid #b9c4c9; border-radius: 9px; background: #fff;
    font: inherit; color: var(--text);
  }
  input:focus { border-color: #2f8fd8; outline: 3px solid rgba(47, 143, 216, .25); outline-offset: 0; }
  .pw { position: relative; }
  .pw input { padding-right: 4.5rem; }
  .pw button {
    position: absolute; right: .35rem; top: 50%; transform: translateY(-50%);
    background: none; border: 0; color: var(--link); font: inherit; font-size: .9rem; font-weight: 600;
    padding: .55rem .6rem; cursor: pointer; border-radius: 6px;
  }
  .go {
    width: 100%; min-height: 50px; margin-top: 1.4rem;
    background: var(--ink); color: #fff; border: 0; border-radius: 9px;
    font: inherit; font-weight: 650; cursor: pointer;
    transition: background .15s;
  }
  .go:hover { background: var(--ink-2); }
  button:focus-visible, a:focus-visible { outline: 3px solid #2f8fd8; outline-offset: 2px; }
  .error { background: var(--bad-bg); color: var(--bad); border-left: 5px solid var(--bad); padding: .7rem .9rem; border-radius: 9px; margin-bottom: .5rem; }
  .help { margin: 1.4rem 0 0; color: var(--muted); font-size: .92rem; }
  .help a { color: var(--link); font-weight: 600; }
  .foot { margin-top: 2.5rem; font-size: .82rem; color: #8a98a3; }

  /* ---------- Phones and narrow screens ---------- */
  @media (max-width: 860px) {
    body { grid-template-columns: 1fr; grid-template-rows: auto 1fr; }
    .stage { padding: 1.25rem; min-height: 190px; gap: 1.5rem; }
    .pitch h1 { font-size: 1.5rem; margin: 0; }
    .pitch p, .stage small { display: none; }
    .panel { align-items: flex-start; padding-top: 1.75rem; }
  }
  @media (prefers-reduced-motion: reduce) { .go { transition: none; } }
</style>
</head>
<body>

<section class="stage" aria-label="<?= e($app) ?>">
  <canvas id="scene" aria-hidden="true"></canvas>

  <div class="brand">
    <svg viewBox="0 0 40 40" aria-hidden="true">
      <path d="M20 3 5 9v10c0 9.4 6.2 16.2 15 18 8.8-1.8 15-8.6 15-18V9L20 3Z" fill="#d8f03c"/>
      <path d="m13 20 5 5 9-10" fill="none" stroke="#12283b" stroke-width="3.4" stroke-linecap="round" stroke-linejoin="round"/>
    </svg>
    <?= e($app) ?>
  </div>

  <div class="pitch">
    <h1>Every shift counted. Every guard paid right.</h1>
    <p>Mark attendance at the gate, close the month, and export payroll.</p>
  </div>

  <small>Made for security companies in Ghana</small>
</section>

<main class="panel">
  <div class="box">
    <h2>Log in</h2>
    <p class="sub">Use the email or username your administrator gave you.</p>

    <?php if ($dbDown): ?>
      <div class="error" role="alert">The system can't reach its database right now. Please tell your administrator.</div>
    <?php elseif ($error): ?>
      <div class="error" role="alert"><?= e($error) ?></div>
    <?php endif; ?>

    <form method="post" autocomplete="on">
      <?= csrf_field() ?>
      <label for="identifier">Email or username</label>
      <input id="identifier" type="text" name="identifier" value="<?= e($identifier) ?>" autocomplete="username" autocapitalize="none" spellcheck="false" required>

      <label for="password">Password</label>
      <div class="pw">
        <input id="password" type="password" name="password" autocomplete="current-password" required>
        <button type="button" id="toggle" aria-controls="password">Show</button>
      </div>

      <button class="go" type="submit">Log in</button>
    </form>

    <p class="help">
      <?php if ($dbDown): ?>
        <?php /* nothing to suggest while the database is down */ ?>
      <?php elseif ($noUsers): ?>
        First time here? <a href="register.php">Set up your company</a>
      <?php elseif ($canRegister): ?>
        New company? <a href="register.php">Create an account</a>
      <?php else: ?>
        No account yet? Ask your administrator to add you.
      <?php endif; ?>
    </p>

    <p class="foot"><?= e($app) ?> by Logonvoice Limited</p>
  </div>
</main>

<script>
(function () {
  // Show / hide password
  var pw = document.getElementById('password'), tg = document.getElementById('toggle');
  tg.addEventListener('click', function () {
    var show = pw.type === 'password';
    pw.type = show ? 'text' : 'password';
    tg.textContent = show ? 'Hide' : 'Show';
  });
  // Autofocus only on wide screens (on phones it pops the keyboard over the page)
  if (window.matchMedia('(min-width: 861px)').matches) {
    document.getElementById(<?= json_encode($error && $identifier ? 'password' : 'identifier') ?>).focus();
  }
})();
</script>

<!-- three.js is optional: if it fails to load, the dark panel still looks fine. -->
<script src="https://cdnjs.cloudflare.com/ajax/libs/three.js/r128/three.min.js" defer></script>
<script defer>
window.addEventListener('load', function () {
  var canvas = document.getElementById('scene');
  if (!canvas || typeof THREE === 'undefined') { return; }

  var reduce = window.matchMedia('(prefers-reduced-motion: reduce)').matches;
  var renderer;
  try {
    renderer = new THREE.WebGLRenderer({ canvas: canvas, antialias: true, alpha: true });
  } catch (err) { return; }
  renderer.setPixelRatio(Math.min(window.devicePixelRatio || 1, 1.5));

  var scene  = new THREE.Scene();
  var camera = new THREE.PerspectiveCamera(42, 1, 0.1, 100);
  camera.position.set(0, 6, 12.5);

  // A grid of posts, like guard stations seen from above.
  var COLS = 28, ROWS = 15, GAP = 0.78, N = COLS * ROWS;
  var pos  = new Float32Array(N * 3);
  var glow = new Float32Array(N);
  for (var r = 0; r < ROWS; r++) {
    for (var c = 0; c < COLS; c++) {
      var i = r * COLS + c;
      pos[i * 3]     = (c - (COLS - 1) / 2) * GAP;
      pos[i * 3 + 1] = 0;
      pos[i * 3 + 2] = (r - (ROWS - 1) / 2) * GAP;
    }
  }
  var geo = new THREE.BufferGeometry();
  geo.setAttribute('position', new THREE.BufferAttribute(pos, 3));
  var glowAttr = new THREE.BufferAttribute(glow, 1);
  geo.setAttribute('glow', glowAttr);

  var mat = new THREE.ShaderMaterial({
    transparent: true,
    depthWrite: false,
    uniforms: { uTime: { value: 0 }, uPx: { value: renderer.getPixelRatio() } },
    vertexShader: [
      'attribute float glow;',
      'uniform float uTime; uniform float uPx;',
      'varying float vGlow;',
      'void main() {',
      '  vGlow = glow;',
      '  vec3 p = position;',
      '  p.y += sin(p.x * 0.55 + uTime) * 0.14 + cos(p.z * 0.5 + uTime * 0.8) * 0.14;',
      '  vec4 mv = modelViewMatrix * vec4(p, 1.0);',
      '  gl_PointSize = (3.2 + glow * 10.0) * uPx * (15.0 / -mv.z);',
      '  gl_Position = projectionMatrix * mv;',
      '}'
    ].join('\n'),
    fragmentShader: [
      'varying float vGlow;',
      'void main() {',
      '  float d = length(gl_PointCoord - 0.5);',
      '  if (d > 0.5) discard;',
      '  float a = smoothstep(0.5, 0.08, d);',
      '  vec3 base = vec3(0.42, 0.57, 0.70);',
      '  vec3 hi   = vec3(0.85, 0.94, 0.24);',
      '  gl_FragColor = vec4(mix(base, hi, vGlow), a * (0.42 + 0.58 * vGlow));',
      '}'
    ].join('\n')
  });
  var points = new THREE.Points(geo, mat);
  scene.add(points);

  // A patrol route around the grid: one point lights up at a time and fades behind.
  var route = [], x0 = 5, x1 = COLS - 6, z0 = 3, z1 = ROWS - 4, k;
  for (k = x0; k < x1; k++) route.push(z0 * COLS + k);
  for (k = z0; k < z1; k++) route.push(k * COLS + x1);
  for (k = x1; k > x0; k--) route.push(z1 * COLS + k);
  for (k = z1; k > z0; k--) route.push(k * COLS + x0);

  var head = 0, lastStep = 0, lastPing = 0;
  function tick(now, dt) {
    if (now - lastStep > 110) { glow[route[head]] = 1; head = (head + 1) % route.length; lastStep = now; }
    if (now - lastPing > 650) { glow[Math.floor(Math.random() * N)] = 0.9; lastPing = now; }
    var fade = Math.pow(0.5, dt / 0.55);
    for (var j = 0; j < N; j++) { glow[j] *= fade; if (glow[j] < 0.01) { glow[j] = 0; } }
    glowAttr.needsUpdate = true;
  }

  var mx = 0, targetX = 0;
  window.addEventListener('pointermove', function (ev) { targetX = (ev.clientX / window.innerWidth - 0.5) * 2.2; });

  function resize() {
    var w = canvas.clientWidth, h = canvas.clientHeight;
    if (!w || !h) { return; }
    renderer.setSize(w, h, false);
    camera.aspect = w / h;
    camera.position.z = w < 500 ? 16 : 12.5;
    camera.updateProjectionMatrix();
  }
  resize();
  if (window.ResizeObserver) { new ResizeObserver(resize).observe(canvas); }
  else { window.addEventListener('resize', resize); }

  var t0 = performance.now(), prev = t0;
  function frame(nowMs) {
    var dt = Math.min((nowMs - prev) / 1000, 0.1); prev = nowMs;
    var t = (nowMs - t0) / 1000;
    mat.uniforms.uTime.value = t;
    tick(nowMs, dt);
    mx += (targetX - mx) * 0.04;
    camera.position.x = mx;
    camera.lookAt(0, 0, 0);
    points.rotation.y = Math.sin(t * 0.12) * 0.1;
    renderer.render(scene, camera);
    if (!reduce) { requestAnimationFrame(frame); }
  }

  if (reduce) {
    // Still image: light a handful of points once, no animation loop.
    for (var s = 0; s < 14; s++) { glow[route[s * 4 % route.length]] = 1; }
    glowAttr.needsUpdate = true;
    frame(performance.now());
  } else {
    requestAnimationFrame(frame);
  }
});
</script>
</body>
</html>
