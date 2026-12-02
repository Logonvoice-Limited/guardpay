<?php
/**
 * invite.php: where a guard lands from the invitation link.
 *
 *   GET  invite.php?token=...   shows the registration form (or a neutral "not valid" page)
 *   POST invite.php             creates a PENDING account; a supervisor approves it later
 *   GET  invite.php?done=1      "waiting for approval" screen (carries no token)
 *
 * Needs migrations 001 and 002 and src/invitations.php (already loaded by bootstrap.php).
 *
 * Points worth knowing:
 *   - A link that is unknown, expired, used or revoked all look identical to the visitor.
 *   - The token is never logged and never sent on to other sites (no-referrer, no-store).
 *   - The photo is checked as a real image, re-encoded (which strips location data and
 *     anything hidden in the file), shrunk, renamed to a random name, and stored in
 *     storage/photos, outside public/. It is shown to staff later by a script that checks
 *     who is asking; it is never served as a plain file.
 */
require __DIR__ . '/../src/bootstrap.php';

header('Cache-Control: no-store');
header('Referrer-Policy: no-referrer');
header('X-Frame-Options: DENY');
header('X-Content-Type-Options: nosniff');
header("Content-Security-Policy: default-src 'self'; style-src 'self' 'unsafe-inline'; script-src 'self' 'unsafe-inline'; img-src 'self' data: blob:; form-action 'self'; frame-ancestors 'none'");

/* ---------- Photo handling ---------- */

const INVITE_PHOTO_MAX_SIDE  = 800;        // pixels, longest side after shrinking
const INVITE_PHOTO_MIN_SIDE  = 150;        // pixels, shortest side, so it is a real portrait
const INVITE_PHOTO_MAX_PIXELS = 40000000;  // refuse huge images before decoding them
const INVITE_PHOTO_FALLBACK_MAX_BYTES = 2000000; // only used if GD is missing on the server

/** Folder for profile photos. Created on first use, with a deny-all .htaccess as a second lock. */
function invite_photo_dir(): string
{
    $dir = APP_ROOT . '/storage/photos';
    if (!is_dir($dir)) {
        @mkdir($dir, 0750, true);
    }
    $ht = $dir . '/.htaccess';
    if (is_dir($dir) && !is_file($ht)) {
        @file_put_contents($ht, "Require all denied\n<IfModule !mod_authz_core.c>\nDeny from all\n</IfModule>\n");
    }
    return $dir;
}

/**
 * Validates and stores an uploaded photo.
 * @return array ['ok' => true, 'path' => 'photos/<random>.jpg'] or ['ok' => false, 'error' => string]
 */
function invite_save_photo(?array $file): array
{
    if (!$file || !isset($file['error'])) {
        return ['ok' => false, 'error' => 'Please add your photo.'];
    }
    switch ($file['error']) {
        case UPLOAD_ERR_OK:
            break;
        case UPLOAD_ERR_NO_FILE:
            return ['ok' => false, 'error' => 'Please add your photo.'];
        case UPLOAD_ERR_INI_SIZE:
        case UPLOAD_ERR_FORM_SIZE:
            return ['ok' => false, 'error' => 'That photo is too large. Take a new photo and try again.'];
        default:
            return ['ok' => false, 'error' => 'The photo could not be uploaded. Please try again.'];
    }
    if (!is_uploaded_file($file['tmp_name'])) {
        return ['ok' => false, 'error' => 'The photo could not be uploaded. Please try again.'];
    }

    // getimagesize() only succeeds for real image data. The file name and the browser's
    // claimed type are never trusted.
    $info = @getimagesize($file['tmp_name']);
    $allowed = [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_WEBP];
    if ($info === false || !in_array($info[2], $allowed, true)) {
        return ['ok' => false, 'error' => 'That file is not a photo. Please use a JPEG or PNG picture.'];
    }
    [$w, $h] = [(int)$info[0], (int)$info[1]];
    if ($w < INVITE_PHOTO_MIN_SIDE || $h < INVITE_PHOTO_MIN_SIDE) {
        return ['ok' => false, 'error' => 'That photo is too small. Please take a clearer one.'];
    }
    if ($w * $h > INVITE_PHOTO_MAX_PIXELS) {
        return ['ok' => false, 'error' => 'That photo is too large. Take a new photo and try again.'];
    }

    $dir = invite_photo_dir();
    if (!is_dir($dir) || !is_writable($dir)) {
        error_log('invite.php: photo folder is missing or not writable: ' . $dir);
        return ['ok' => false, 'error' => 'Photos cannot be saved right now. Please tell your supervisor.'];
    }
    $name = bin2hex(random_bytes(16)) . '.jpg';
    $dest = $dir . '/' . $name;

    if (function_exists('imagecreatefromjpeg')) {
        $src = match ($info[2]) {
            IMAGETYPE_JPEG => @imagecreatefromjpeg($file['tmp_name']),
            IMAGETYPE_PNG  => @imagecreatefrompng($file['tmp_name']),
            default        => function_exists('imagecreatefromwebp') ? @imagecreatefromwebp($file['tmp_name']) : false,
        };
        if (!$src) {
            return ['ok' => false, 'error' => 'That photo could not be read. Please take a new one.'];
        }

        // Phones store the camera's rotation as a tag. Apply it so the portrait is upright.
        if ($info[2] === IMAGETYPE_JPEG && function_exists('exif_read_data')) {
            $exif = @exif_read_data($file['tmp_name']);
            $rot  = [3 => 180, 6 => -90, 8 => 90][(int)($exif['Orientation'] ?? 1)] ?? 0;
            if ($rot !== 0) {
                $rotated = imagerotate($src, $rot, 0);
                if ($rotated) {
                    $src = $rotated;
                }
            }
        }

        $sw = imagesx($src);
        $sh = imagesy($src);
        $scale = min(1.0, INVITE_PHOTO_MAX_SIDE / max($sw, $sh));
        $nw = max(1, (int)round($sw * $scale));
        $nh = max(1, (int)round($sh * $scale));

        $out = imagecreatetruecolor($nw, $nh);
        imagefill($out, 0, 0, imagecolorallocate($out, 255, 255, 255)); // flatten transparent PNGs onto white
        imagecopyresampled($out, $src, 0, 0, 0, 0, $nw, $nh, $sw, $sh);

        $saved = imagejpeg($out, $dest, 85);
        if (!$saved) {
            return ['ok' => false, 'error' => 'The photo could not be saved. Please try again.'];
        }
    } else {
        // No image library on this server: keep the original bytes, but only for small JPEGs.
        if ($info[2] !== IMAGETYPE_JPEG || (int)$file['size'] > INVITE_PHOTO_FALLBACK_MAX_BYTES) {
            return ['ok' => false, 'error' => 'Please use a smaller JPEG photo.'];
        }
        if (!move_uploaded_file($file['tmp_name'], $dest)) {
            return ['ok' => false, 'error' => 'The photo could not be saved. Please try again.'];
        }
    }

    @chmod($dest, 0640);
    return ['ok' => true, 'path' => 'photos/' . $name];
}

function invite_delete_photo(?string $path): void
{
    if ($path !== null && preg_match('#^photos/[a-f0-9]{32}\.jpg$#', $path) === 1) {
        @unlink(invite_photo_dir() . '/' . substr($path, 7));
    }
}

/* ---------- Work out what to show ---------- */

$app        = config('app.name', 'GuardPay');
$state      = 'invalid';   // invalid | form | done
$invitation = null;
$token      = '';
$error      = '';
$username   = '';

try {
    if (is_post()) {
        // A photo bigger than the server's post_max_size makes PHP drop the whole form.
        if (!$_POST && (int)($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) {
            $state = 'invalid';
            http_response_code(413);
            $error = 'That photo is too large. Open your invitation link again and use a smaller photo.';
        } else {
            csrf_check();
            $token      = (string)($_POST['token'] ?? '');
            $invitation = find_open_invitation($token);

            if ($invitation === null) {
                http_response_code(404);
            } else {
                $state    = 'form';
                $username = invitation_normalize_username((string)($_POST['username'] ?? ''));
                $password = (string)($_POST['password'] ?? '');
                $confirm  = (string)($_POST['confirm'] ?? '');
                $pin      = trim((string)($_POST['pin'] ?? ''));

                // Check the cheap things first, so a photo is only stored for a form that will pass.
                $error = invitation_username_error($username)
                      ?? invitation_password_error($password, $username)
                      ?? ($password !== $confirm ? 'The two passwords do not match.' : null)
                      ?? invitation_pin_error($pin)
                      ?? '';

                if ($error === '') {
                    $photo = invite_save_photo($_FILES['photo'] ?? null);
                    if (!$photo['ok']) {
                        $error = $photo['error'];
                    } else {
                        $result = accept_guard_invitation($invitation, [
                            'username'   => $username,
                            'password'   => $password,
                            'pin'        => $pin,
                            'photo_path' => $photo['path'],
                        ]);
                        if ($result['ok']) {
                            redirect('invite.php?done=1');
                        }
                        invite_delete_photo($photo['path']);
                        $error = $result['error'];
                        // The invitation may have just been used or revoked.
                        $invitation = find_open_invitation($token);
                        if ($invitation === null) {
                            $state = 'invalid';
                            $error = '';
                            http_response_code(404);
                        }
                    }
                }
            }
        }
    } elseif (($_GET['done'] ?? '') === '1') {
        $state = 'done';
    } else {
        $token      = (string)($_GET['token'] ?? '');
        $invitation = find_open_invitation($token);
        if ($invitation !== null) {
            $state = 'form';
        } else {
            http_response_code(404);
        }
    }
} catch (Throwable $ex) {
    error_log('GuardPay invite: ' . $ex->getMessage());
    $state = 'invalid';
    $error = 'Something went wrong on our side. Please try again in a few minutes.';
    http_response_code(500);
}
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="theme-color" content="#12283b">
<meta name="robots" content="noindex, nofollow">
<title>Join <?= e($app) ?></title>
<style>
  :root {
    --ink: #12283b; --ink-2: #1d3a54; --hivis: #d8f03c;
    --paper: #f1f4f3; --line: #dde3e1; --text: #17222c; --muted: #5d6b76;
    --link: #135a8c; --bad: #9b1c1c; --bad-bg: #fde0de; --ok: #1d6b3a; --ok-bg: #dff3e5;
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
  input[type=text], input[type=password] {
    width: 100%; min-height: 48px; padding: .6rem .8rem; border: 1px solid #b9c4c9;
    border-radius: 9px; background: #fff; font: inherit; color: var(--text);
  }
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
  .error, .okbox { padding: .7rem .85rem; border-radius: 9px; margin: 0 0 1rem; font-size: .95rem; }
  .error { background: var(--bad-bg); color: var(--bad); }
  .okbox { background: var(--ok-bg); color: var(--ok); }
  .center { text-align: center; }
  .big { font-size: 2.6rem; line-height: 1; margin-bottom: .6rem; }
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
<?php if ($state === 'form' && $invitation): ?>

  <h1>Welcome, <?= e($invitation['name']) ?></h1>
  <p class="sub"><?= e($invitation['company_name']) ?> has invited you to <?= e($app) ?>. Set up your account in a minute.</p>

  <?php if ($error !== ''): ?>
    <div class="error" role="alert"><?= e($error) ?></div>
  <?php endif; ?>

  <form method="post" enctype="multipart/form-data" id="reg" autocomplete="on">
    <?= csrf_field() ?>
    <input type="hidden" name="token" value="<?= e($token) ?>">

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
  <p class="foot">Your account becomes active after your supervisor approves it.</p>

<?php elseif ($state === 'done'): ?>

  <div class="center">
    <div class="big" aria-hidden="true">&#10003;</div>
    <h1>You are registered</h1>
    <p class="sub">Your supervisor will check your details and approve your account. You can log in once that is done.</p>
    <p><a href="login.php">Go to the login page</a></p>
  </div>

<?php else: ?>

  <div class="center">
    <h1><?= $error !== '' ? 'Something went wrong' : 'This link is not valid' ?></h1>
    <p class="sub"><?= $error !== ''
        ? e($error)
        : 'It may have expired or already been used. Ask your supervisor to send you a new invitation.' ?></p>
    <p><a href="login.php">Go to the login page</a></p>
  </div>

<?php endif; ?>
</main>

<?php if ($state === 'form'): ?>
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
<?php endif; ?>
</body>
</html>
