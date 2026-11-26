<?php

/*
|--------------------------------------------------------------------------
| Foundev — Super Admin Session Check
| File: backend/api/admin/session.php
|--------------------------------------------------------------------------
|
| Reports whether the current request has an authenticated, active Super
| Admin session. Returns only minimal, safe account fields and never exposes
| the password hash or any sensitive database detail.
|
*/

ini_set('display_errors', '0');
ini_set('display_startup_errors', '0');
ini_set('log_errors', '1');
error_reporting(E_ALL);

require_once __DIR__ . '/../../config/admin-auth.php';

global $pdo;

$method = (string) ($_SERVER['REQUEST_METHOD'] ?? 'GET');

if (!in_array($method, ['GET', 'POST'], true)) {
    header('Allow: GET, POST');

    admin_json_response(405, [
        'success' => false,
        'message' => 'Method not allowed.',
    ]);
}

if (!isset($pdo) || !($pdo instanceof PDO)) {
    error_log('[Foundev Admin Session] PDO connection unavailable.');

    admin_json_response(500, [
        'success' => false,
        'message' => 'A server error occurred. Please try again later.',
    ]);
}

try {
    $admin = admin_current($pdo);

} catch (Throwable $e) {
    error_log(
        '[Foundev Admin Session] Session check failed: '
        . substr($e->getMessage(), 0, 300)
    );

    admin_json_response(500, [
        'success' => false,
        'message' => 'A server error occurred. Please try again later.',
    ]);
}

if ($admin === null) {
    admin_json_response(401, [
        'success'       => false,
        'authenticated' => false,
        'message'       => 'Not authenticated.',
    ]);
}

admin_json_response(200, [
    'success'       => true,
    'authenticated' => true,
    'admin'         => [
        'id'        => (int) $admin['id'],
        'full_name' => (string) $admin['full_name'],
        'email'     => (string) $admin['email'],
    ],
]);
