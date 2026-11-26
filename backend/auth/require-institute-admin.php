
<?php

/**
 * Foundev Institute Administrator Authentication
 * Path: backend/auth/require-institute-admin.php
 *
 * Include this file in protected institution APIs.
 */

ini_set('display_errors', '0');

header('Content-Type: application/json; charset=UTF-8');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('X-Content-Type-Options: nosniff');

function foundev_institute_auth_fail(
    int $status,
    string $message
): never {
    http_response_code($status);

    echo json_encode([
        'success' => false,
        'message' => $message
    ], JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);

    exit;
}

if (session_status() !== PHP_SESSION_ACTIVE) {
    session_name('foundev_institute_admin_sid');

    $isHttps = isset($_SERVER['HTTPS'])
        && $_SERVER['HTTPS'] !== ''
        && strtolower((string) $_SERVER['HTTPS']) !== 'off';

    session_set_cookie_params([
        'lifetime' => 0,
        'path' => '/',
        'secure' => $isHttps,
        'httponly' => true,
        'samesite' => 'Lax'
    ]);

    if (!session_start()) {
        foundev_institute_auth_fail(
            500,
            'Unable to initialize your session.'
        );
    }
}

if (
    ($_SESSION['authenticated'] ?? false) !== true ||
    ($_SESSION['account_type'] ?? '') !== 'institute_admin' ||
    !isset(
        $_SESSION['institute_admin_id'],
        $_SESSION['institute_application_id']
    ) ||
    !is_numeric($_SESSION['institute_admin_id']) ||
    !is_numeric($_SESSION['institute_application_id']) ||
    (int) $_SESSION['institute_admin_id'] < 1 ||
    (int) $_SESSION['institute_application_id'] < 1
) {
    foundev_institute_auth_fail(
        401,
        'Please sign in with your institution administrator account.'
    );
}

$instituteAdminId = (int) $_SESSION['institute_admin_id'];
$instituteApplicationId = (int) $_SESSION['institute_application_id'];
