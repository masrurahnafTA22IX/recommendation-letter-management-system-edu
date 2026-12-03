<?php
declare(strict_types=1);

// Example database configuration.
// Copy this file to database.php and use your own local credentials.

const DB_HOST = '127.0.0.1';
const DB_NAME = 'your_database_name';
const DB_USER = 'your_database_username';
const DB_PASS = 'your_database_password';

function db(): PDO
{
    static $pdo = null;

    if ($pdo instanceof PDO) {
        return $pdo;
    }

    $dsn = 'mysql:host=' . DB_HOST
        . ';dbname=' . DB_NAME
        . ';charset=utf8mb4';

    $pdo = new PDO($dsn, DB_USER, DB_PASS, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);

    return $pdo;
}
