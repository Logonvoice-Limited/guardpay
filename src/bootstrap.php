<?php
declare(strict_types=1);

define('APP_ROOT', dirname(__DIR__));

require APP_ROOT . '/src/helpers.php';
require APP_ROOT . '/src/db.php';
require APP_ROOT . '/src/rates.php';
require APP_ROOT . '/src/auth.php';
require APP_ROOT . '/src/invitations.php';
require APP_ROOT . '/src/profile_photos.php';
require APP_ROOT . '/src/registration_codes.php';
require APP_ROOT . '/src/scheduling.php';
require APP_ROOT . '/src/layout.php';
require APP_ROOT . '/src/named_rate_page.php';
require APP_ROOT . '/src/tour.php';

if (config('app.debug', false)) {
    ini_set('display_errors', '1');
    error_reporting(E_ALL);
} else {
    ini_set('display_errors', '0');
}

date_default_timezone_set(config('app.timezone', 'Africa/Accra'));

$https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off');
session_set_cookie_params([
    'lifetime' => 0,
    'path'     => '/',
    'secure'   => $https,
    'httponly' => true,
    'samesite' => 'Lax',
]);
session_name('guardpay_session');
session_start();