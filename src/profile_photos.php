<?php
declare(strict_types=1);

/**
 * Profile photo upload handling for pages that run without a login (join.php).
 *
 * Same rules as invite.php, which keeps its own copy for now: the file is checked as a
 * real image, re-encoded (this strips location data and anything hidden in the file),
 * shrunk, renamed to a random name and stored in storage/photos, outside public/.
 * photo.php is the only way to view one, and it checks who is asking.
 *
 * Names here start with profile_photo_ so they can never clash with invite.php's own
 * invite_photo_* functions.
 */

const PROFILE_PHOTO_MAX_SIDE   = 800;       // pixels, longest side after shrinking
const PROFILE_PHOTO_MIN_SIDE   = 150;       // pixels, shortest side, so it is a real portrait
const PROFILE_PHOTO_MAX_PIXELS = 40000000;  // refuse huge images before decoding them
const PROFILE_PHOTO_FALLBACK_MAX_BYTES = 2000000; // only used if GD is missing on the server

/** Folder for profile photos. Created on first use, with a deny-all .htaccess as a second lock. */
function profile_photo_dir(): string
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
function profile_photo_save(?array $file): array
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
    $info    = @getimagesize($file['tmp_name']);
    $allowed = [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_WEBP];
    if ($info === false || !in_array($info[2], $allowed, true)) {
        return ['ok' => false, 'error' => 'That file is not a photo. Please use a JPEG or PNG picture.'];
    }
    [$w, $h] = [(int)$info[0], (int)$info[1]];
    if ($w < PROFILE_PHOTO_MIN_SIDE || $h < PROFILE_PHOTO_MIN_SIDE) {
        return ['ok' => false, 'error' => 'That photo is too small. Please take a clearer one.'];
    }
    if ($w * $h > PROFILE_PHOTO_MAX_PIXELS) {
        return ['ok' => false, 'error' => 'That photo is too large. Take a new photo and try again.'];
    }

    $dir = profile_photo_dir();
    if (!is_dir($dir) || !is_writable($dir)) {
        error_log('profile_photo_save: photo folder is missing or not writable: ' . $dir);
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

        $sw    = imagesx($src);
        $sh    = imagesy($src);
        $scale = min(1.0, PROFILE_PHOTO_MAX_SIDE / max($sw, $sh));
        $nw    = max(1, (int)round($sw * $scale));
        $nh    = max(1, (int)round($sh * $scale));

        $out = imagecreatetruecolor($nw, $nh);
        imagefill($out, 0, 0, imagecolorallocate($out, 255, 255, 255)); // flatten transparent PNGs onto white
        imagecopyresampled($out, $src, 0, 0, 0, 0, $nw, $nh, $sw, $sh);

        if (!imagejpeg($out, $dest, 85)) {
            return ['ok' => false, 'error' => 'The photo could not be saved. Please try again.'];
        }
    } else {
        // No image library on this server: keep the original bytes, but only for small JPEGs.
        if ($info[2] !== IMAGETYPE_JPEG || (int)$file['size'] > PROFILE_PHOTO_FALLBACK_MAX_BYTES) {
            return ['ok' => false, 'error' => 'Please use a smaller JPEG photo.'];
        }
        if (!move_uploaded_file($file['tmp_name'], $dest)) {
            return ['ok' => false, 'error' => 'The photo could not be saved. Please try again.'];
        }
    }

    @chmod($dest, 0640);
    return ['ok' => true, 'path' => 'photos/' . $name];
}

/** Deletes a photo this app stored. Ignores anything that is not one of its own file names. */
function profile_photo_delete(?string $path): void
{
    if ($path !== null && preg_match('#^photos/[a-f0-9]{32}\.jpg$#', $path) === 1) {
        @unlink(profile_photo_dir() . '/' . substr($path, 7));
    }
}
