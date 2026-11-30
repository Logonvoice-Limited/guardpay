<?php
// DEVELOPMENT ONLY. Delete this file (or block it) before going live.
declare(strict_types=1);
define('APP_ROOT', dirname(__DIR__));
require APP_ROOT . '/src/helpers.php';
require APP_ROOT . '/src/db.php';

header('Content-Type: text/plain; charset=utf-8');
echo "PHP version: " . PHP_VERSION . "\n";

try {
    $pdo = db();
    echo "DB connection: OK\n";
    $tables = $pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN);
    echo "Tables: " . ($tables ? implode(', ', $tables) : '(none)') . "\n";
} catch (Throwable $e) {
    http_response_code(500);
    echo "DB connection: FAILED\n";
    echo $e->getMessage() . "\n";
}
