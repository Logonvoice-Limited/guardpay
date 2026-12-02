<?php
/**
 * join.php: where a guard registers with a site code (the code comes from a supervisor).
 *
 *   GET  join.php   shows the registration form
 *   POST join.php   creates a PENDING account; a supervisor approves it later
 *
 * Needs migrations 001, 002 and 003, src/registration_codes.php and src/profile_photos.php
 * (both loaded by bootstrap.php).
 *
 * Points worth knowing:
 *   - A code that is wrong, expired, used up or revoked all look identical to the visitor.
 *   - Wrong codes are counted per visitor address (the same limit as login: 5 wrong tries,
 *     then a 15 minute wait), so a code cannot be guessed by trying them one after another.
 *   - Nothing here signs the visitor in. The result is a pending account, nothing more.
 *   - The photo is checked as a real image, re-encoded, shrunk, renamed and stored outside
 *     public/. Staff see it through photo.php, which checks who is asking.
 */
require __DIR__ . '/../src/bootstrap.php';

header('Cache-Control: no-store');
header('Referrer-Policy: no-referrer');
header('X-Frame-Options: DENY');
header('X-Content-Type-Options: nosniff');
header("Content-Security-Policy: default-src 'self'; style-src 'self' 'unsafe-inline'; script-src 'self' 'unsafe-inline'; img-src 'self' data: blob:; form-action 'self'; frame-ancestors 'none'");

$app      = config('app.name', 'GuardPay');
$error    = '';
$code     = '';
$name     = '';
$phone    = '';
$username = '';

// Wrong codes are counted under this key, separately from login failures for the same person.
$throttleKey = 'join:' . client_ip();

try {
    if (is_post()) {
        // A photo bigger than the server's post_max_size makes PHP drop the whole form.
        if (!$_POST && (int)($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) {
            http_response_code(413);
            $error = 'That photo is too large. Use a smaller photo and try again.';
        } else {
            csrf_check();
            $code     = (string)($_POST['code'] ?? '');
            $name     = trim((string)($_POST['name'] ?? ''));
            $phone    = trim((string)($_POST['phone'] ?? ''));
            $username = invitation_normalize_username((string)($_POST['username'] ?? ''));
            $password = (string)($_POST['password'] ?? '');
            $confirm  = (string)($_POST['confirm'] ?? '');
            $pin      = trim((string)($_POST['pin'] ?? ''));

            if (login_throttled($throttleKey)) {
                // Not recorded again: that would extend the wait for the person behind this address.
                audit_log('join.throttled');
                http_response_code(429);
                $error = 'Too many wrong codes. Please wait 15 minutes and try again.';
            } else {
                // Cheap checks first, so a photo is only stored for a form that will pass.
                $error = (text_len($name) < 2 || text_len($name) > 120 ? 'Enter your full name.' : null)
                      ?? (!reg_code_phone_ok($phone) ? 'Enter a phone number your supervisor can reach you on.' : null)
                      ?? invitation_username_error($username)
                      ?? invitation_password_error($password, $username)
                      ?? ($password !== $confirm ? 'The two passwords do not match.' : null)
                      ?? invitation_pin_error($pin)
                      ?? '';

                if ($error === '' && find_open_registration_code($code) === null) {
                    record_login_attempt($throttleKey, false);
                    usleep(400000); // small pause on a wrong code
                    $error = 'That code is not valid or has expired. Check it with your supervisor.';
                }

                if ($error === '') {
                    $photo = profile_photo_save($_FILES['photo'] ?? null);
                    if (!$photo['ok']) {
                        $error = $photo['error'];
                    } else {
                        $result = register_with_code([
                            'code' => $code, 'name' => $name, 'phone' => $phone,
                            'username' => $username, 'password' => $password, 'pin' => $pin,
                            'photo_path' => $photo['path'],
                        ]);
                        if ($result['ok']) {
                            record_login_attempt($throttleKey, true);
                            redirect('pending_approval.php');
                        }
                        profile_photo_delete($photo['path']);
                        $error = $result['error'];
                        if (!empty($result['bad_code'])) {
                            // The code was fine a moment ago but not now (used up or revoked in between).
                            record_login_attempt($throttleKey, false);
                        }
                    }
                }
            }
        }
    }
} catch (Throwable $ex) {
    error_log('GuardPay join: ' . $ex->getMessage());
    $error = 'Something went wrong on our side. Please try again in a few minutes.';
    http_response_code(500);
}

$codeShown = reg_code_normalize($code) === '' ? '' : $code;
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="theme-color" content="#12283b">
<meta name="robots" content="noindex, nofollow">
<title>Register · <?= e($app) ?></title>
<style>
  :root {
    --ink: #12283b; --ink-2: #1d3a54; --hivis: #d8f03c;
    --paper: #f1f4f3; --line: #dde3e1; --text: #17222c; --muted: #5d6b76;
    --link: #135a8c; --bad: #9b1c1c; --bad-bg: #fde0de;
  }
  * { box-sizing: border-box; }
  body {
    margin: 0; min-height: 100vh;
    font: 16px/1.5 system-ui, -apple-system, "Segoe UI", Roboto, "Helvetica Neue", sans-serif;
    color: var(--text);
    background: radial-gradient(120% 70% at 20% 0%, #1f4262 0%, var(--ink) 45%, #0b1a28 100%) fixed;
    display: flex; flex-direction: column; align-items: center;
    padding: 1.25rem 1rem 2rem;
  }
  .brand { display: flex; align-items: center; gap: .6rem; color: #fff; font-weight: 750; font-size: 1.2rem; margin: .5rem 0 1.25rem; }
  .brand svg { width: 32px; height: 32px; }
  .card {
    width: 100%; max-width: 440px; background: #fff; border-radius: 16px;
    padding: 1.5rem 1.35rem 1.6rem; box-shadow: 0 18px 50px rgba(0, 0, 0, .35);
  }
  h1 { font-size: 1.45rem; line-height: 1.25; letter-spacing: -.01em; margin: 0 0 .3rem; color: var(--ink); }
  .sub { margin: 0 0 1.1rem; color: var(--muted); }
  label { display: block; font-weight: 600; font-size: .9rem; margin: 1rem 0 .3rem; color: var(--ink); }
  .hint { display: block; font-weight: 400; color: var(--muted); font-size: .82rem; margin-top: .15rem; }
  input[type=text], input[type=password], input[type=tel] {
    width: 100%; min-height: 48px; padding: .6rem .8rem; border: 1px solid #b9c4c9;
    border-radius: 9px; background: #fff; font: inherit; color: var(--text);
  }
  input.codebox { font: 700 1.3rem/1.2 ui-monospace, SFMono-Regular, Menlo, Consolas, monospace; letter-spacing: .15em; text-transform: uppercase; text-align: center; }
  input:focus { border-color: #2f8fd8; outline: 3px solid rgba(47, 143, 216, .25); outline-offset: 0; }
  .pw { position: relative; }
  .pw input { padding-right: 4.5rem; }
  .pw button {
    position: absolute; right: .35rem; top: 50%; transform: translateY(-50%);
    background: none; border: 0; color: var(--link); font: inherit; font-size: .9rem;
    font-weight: 600; padding: .55rem .6rem; cursor: pointer; border-radius: 6px;
  }
  .photo { display: flex; align-items: center; gap: 1rem; margin-top: .2rem; }
  .preview {
    width: 84px; height: 84px; flex: none; border-radius: 50%; background: #e8edeb center / cover no-repeat;
    border: 2px dashed #b9c4c9; display: grid; place-items: center; color: var(--muted); font-size: .75rem; text-align: center;
  }
  .preview.has { border-style: solid; border-color: var(--hivis); }
  .pick {
    display: inline-block; min-height: 46px; padding: .7rem 1rem; border-radius: 9px; cursor: pointer;
    border: 1px solid var(--ink); color: var(--ink); font-weight: 650; background: #fff; text-align: center;
  }
  input[type=file] { position: absolute; width: 1px; height: 1px; opacity: 0; overflow: hidden; }
  input[type=file]:focus + .pick { outline: 3px solid rgba(47, 143, 216, .35); }
  .go {
    width: 100%; min-height: 50px; margin-top: 1.4rem; border: 0; border-radius: 10px; cursor: pointer;
    background: var(--ink); color: #fff; font: inherit; font-weight: 700; letter-spacing: .01em;
  }
  .go:hover { background: var(--ink-2); }
  .go[disabled] { opacity: .6; cursor: wait; }
  .error { padding: .7rem .85rem; border-radius: 9px; margin: 0 0 1rem; font-size: .95rem; background: var(--bad-bg); color: var(--bad); }
  a { color: var(--link); }
  .foot { margin: 1.1rem 0 0; font-size: .82rem; color: var(--muted); text-align: center; }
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
  <h1>Register as a guard</h1>
  <p class="sub">Enter the code your supervisor gave you, then your details. It takes a minute.</p>

  <?php if ($error !== ''): ?>
    <div class="error" role="alert"><?= e($error) ?></div>
  <?php endif; ?>

  <form method="post" enctype="multipart/form-data" id="reg" autocomplete="on">
    <?= csrf_field() ?>

    <label for="code">Registration code
      <span class="hint">8 letters and numbers, like ABCD-EFGH.</span></label>
    <input id="code" class="codebox" type="text" name="code" value="<?= e($codeShown) ?>" autocomplete="off"
           autocapitalize="characters" spellcheck="false" maxlength="12" required>

    <label for="name">Full name</label>
    <input id="name" type="text" name="name" value="<?= e($name) ?>" autocomplete="name" maxlength="120" required>

    <label for="phone">Phone number
      <span class="hint">Your supervisor uses it to confirm who you are.</span></label>
    <input id="phone" type="tel" name="phone" value="<?= e($phone) ?>" autocomplete="tel" inputmode="tel" maxlength="30" required>

    <label for="username">Choose a username
      <span class="hint">3 to 30 letters, numbers, dots or underscores. You will use it to log in.</span></label>
    <input id="username" type="text" name="username" value="<?= e($username) ?>" autocomplete="username"
           autocapitalize="none" spellcheck="false" maxlength="30" required>

    <label for="password">Password
      <span class="hint">At least 8 characters.</span></label>
    <div class="pw">
      <input id="password" type="password" name="password" autocomplete="new-password" minlength="8" maxlength="72" required>
      <button type="button" id="toggle" aria-controls="password">Show</button>
    </div>

    <label for="confirm">Repeat password</label>
    <input id="confirm" type="password" name="confirm" autocomplete="new-password" maxlength="72" required>

    <label for="pin">4-digit PIN (optional)
      <span class="hint">A quick code you can use later. Leave blank if you do not want one.</span></label>
    <input id="pin" type="password" name="pin" inputmode="numeric" pattern="[0-9]{4}" maxlength="4" autocomplete="off">

    <label for="photo">Your photo
      <span class="hint">A clear picture of your face. Your supervisor checks it before your account is approved.
        <?= $error !== '' ? 'Please choose it again.' : '' ?></span></label>
    <div class="photo">
      <div class="preview" id="preview" aria-hidden="true">No photo</div>
      <div>
        <input id="photo" type="file" name="photo" accept="image/*" capture="user" required>
        <label class="pick" for="photo" style="margin:0">Take or choose photo</label>
      </div>
    </div>

    <button class="go" type="submit" id="submit">Create my account</button>
  </form>
  <p class="foot">Your account becomes active after your supervisor approves it.<br>
    Already registered? <a href="login.php">Log in</a></p>
</main>

<script>
(function () {
  var pw = document.getElementById('password'), tg = document.getElementById('toggle');
  var cf = document.getElementById('confirm');
  tg.addEventListener('click', function () {
    var show = pw.type === 'password';
    pw.type = cf.type = show ? 'text' : 'password';
    tg.textContent = show ? 'Hide' : 'Show';
  });

  // Show the picked photo, and shrink big phone photos here so the upload is small and quick.
  var input = document.getElementById('photo'), prev = document.getElementById('preview');
  input.addEventListener('change', function () {
    var f = input.files && input.files[0];
    if (!f) { return; }
    prev.style.backgroundImage = 'url("' + URL.createObjectURL(f) + '")';
    prev.textContent = '';
    prev.classList.add('has');
    if (!window.createImageBitmap || !window.DataTransfer) { return; }
    createImageBitmap(f, { imageOrientation: 'from-image' }).then(function (bmp) {
      var max = 1000, s = Math.min(1, max / Math.max(bmp.width, bmp.height));
      var c = document.createElement('canvas');
      c.width = Math.round(bmp.width * s); c.height = Math.round(bmp.height * s);
      c.getContext('2d').drawImage(bmp, 0, 0, c.width, c.height);
      c.toBlob(function (blob) {
        if (!blob) { return; }
        var dt = new DataTransfer();
        dt.items.add(new File([blob], 'photo.jpg', { type: 'image/jpeg' }));
        input.files = dt.files;
      }, 'image/jpeg', 0.85);
    }).catch(function () { /* keep the original file; the server shrinks it anyway */ });
  });

  // One tap only: stop a second submit while the first is uploading.
  document.getElementById('reg').addEventListener('submit', function () {
    var b = document.getElementById('submit');
    b.disabled = true; b.textContent = 'Saving...';
  });
})();
</script>
</body>
</html>
