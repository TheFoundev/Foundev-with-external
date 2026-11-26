<?php

/*
|--------------------------------------------------------------------------
| Foundev — Super Admin Logout
| File: backend/api/admin/logout.php
|--------------------------------------------------------------------------
|
| POST-only endpoint. Destroys only the isolated admin session and expires
| its cookie. Student sessions are never touched.
|
*/

ini_set('display_errors', '0');
ini_set('display_startup_errors', '0');
ini_set('log_errors', '1');
error_reporting(E_ALL);

require_once __DIR__ . '/../../config/admin-auth.php';

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    header('Allow: POST');

    admin_json_response(405, [
        'success' => false,
        'message' => 'Method not allowed.',
    ]);
}

try {
    admin_clear_session();
} catch (Throwable $e) {
    error_log(
        '[Foundev Admin Logout] Session cleanup failed: '
        . substr($e->getMessage(), 0, 300)
    );

    admin_json_response(500, [
        'success' => false,
        'message' => 'A server error occurred. Please try again later.',
    ]);
}

admin_json_response(200, [
    'success' => true,
    'message' => 'Logged out successfully.',
]);
