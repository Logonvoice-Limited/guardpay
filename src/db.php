<?php
declare(strict_types=1);

/**
 * Returns a shared PDO connection.
 * Throws PDOException on failure; callers decide how to present it.
 */
function db(): PDO
{
    static $pdo = null;

    if ($pdo instanceof PDO) {
        return $pdo;
    }

    $d = config('db');
    $dsn = "mysql:host={$d['host']};dbname={$d['name']};charset={$d['charset']}";

    $pdo = new PDO($dsn, $d['user'], $d['pass'], [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES   => false,
    ]);

    return $pdo;
}
