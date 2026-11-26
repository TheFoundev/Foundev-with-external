<?php

/*
|--------------------------------------------------------------------------
| Foundev Production Database Configuration
|--------------------------------------------------------------------------
*/

$host = '127.0.0.1';
$port = '3306';
$dbname = 'foundev_db';
$username = 'foundev_app';
$password = 'Foundev@2005';

$dsn = "mysql:host={$host};port={$port};dbname={$dbname};charset=utf8mb4";

$options = [
    PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    PDO::ATTR_EMULATE_PREPARES   => false,
    PDO::ATTR_PERSISTENT         => false,
];

try {
    $pdo = new PDO($dsn, $username, $password, $options);
} catch (PDOException $e) {
    error_log('[Foundev] Database connection failed: ' . $e->getMessage());

    http_response_code(500);
    exit('A server error occurred. Please try again later.');
}
