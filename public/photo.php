<?php
/**
 * photo.php?u=<user id>: serves a profile photo from storage/photos.
 *
 * Photos are never plain files on the web. This script is the only way to see one, and it
 * checks who is asking:
 *   - you can always see your own photo;
 *   - an admin can see anyone's in the company;
 *   - a supervisor or manager (guards.view or guards.approve) can see the photos of guards
 *     at their own sites.
 * Anything else, including a photo that does not exist, gets the same plain 404, so the
 * response never reveals whether a person or photo exists.
 */
require __DIR__ . '/../src/bootstrap.php';

function photo_fail(int $code): never
{
    http_response_code($code);
    header('Content-Type: text/plain; charset=utf-8');
    header('Cache-Control: no-store');
    exit($code === 401 ? 'Sign in first.' : 'Not found.');
}

$me = current_user();
if (!$me) {
    photo_fail(401);
}

$uid = (int)($_GET['u'] ?? 0);
if ($uid < 1) {
    photo_fail(404);
}

$st = db()->prepare(
    'SELECT u.id, u.photo_path, g.site_id
     FROM users u
     LEFT JOIN guards g ON g.user_id = u.id
     WHERE u.id = ? AND u.company_id = ? LIMIT 1'
);
$st->execute([$uid, (int)$me['company_id']]);
$row = $st->fetch();
if (!$row || !$row['photo_path']) {
    photo_fail(404);
}

$allowed = (int)$row['id'] === (int)$me['id']
        || is_admin($me)
        || ($row['site_id'] !== null
            && (can('guards.view', $me) || can('guards.approve', $me))
            && can_access_site($me, (int)$row['site_id']));
if (!$allowed) {
    audit_log('access.denied', 'photo', $uid, [], $me);
    photo_fail(404);
}

// Only paths this app wrote are served, and only from inside the photo folder.
if (preg_match('#^photos/([a-f0-9]{32}\.jpg)$#', (string)$row['photo_path'], $m) !== 1) {
    photo_fail(404);
}
$dir  = realpath(APP_ROOT . '/storage/photos');
$file = $dir ? realpath($dir . '/' . $m[1]) : false;
if ($dir === false || $file === false || strpos($file, $dir . DIRECTORY_SEPARATOR) !== 0 || !is_file($file)) {
    photo_fail(404);
}

session_write_close(); // do not hold the session lock while the file streams

header('Content-Type: image/jpeg');
header('Content-Length: ' . (string)filesize($file));
header('Content-Disposition: inline; filename="photo.jpg"');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: private, max-age=300');
readfile($file);
