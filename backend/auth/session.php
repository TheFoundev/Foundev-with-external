<?php

declare(strict_types=1);

ini_set('display_errors', '0');
ini_set('log_errors', '1');
error_reporting(E_ALL);

header('Content-Type: application/json; charset=UTF-8');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');
header('X-Content-Type-Options: nosniff');

function auth_session_response(int $status, array $payload): never
{
    http_response_code($status);
    echo json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') {
    header('Allow: GET');
    auth_session_response(405, ['success' => false, 'message' => 'Method not allowed.']);
}

try {
    if (session_status() !== PHP_SESSION_ACTIVE) {
        session_start();
    }

    $userId = filter_var($_SESSION['user_id'] ?? null, FILTER_VALIDATE_INT);
    if (
        $userId === false ||
        $userId === null ||
        $userId < 1 ||
        ($_SESSION['authenticated'] ?? false) !== true
    ) {
        auth_session_response(200, ['success' => true, 'authenticated' => false]);
    }

    require_once __DIR__ . '/../config/db.php';
    $stmt = $pdo->prepare(
        "SELECT id, full_name, email
         FROM users
         WHERE id = :id
           AND account_status = 'active'
           AND email_verified_at IS NOT NULL
         LIMIT 1"
    );
    $stmt->execute(['id' => $userId]);
    $user = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$user) {
        auth_session_response(200, ['success' => true, 'authenticated' => false]);
    }

    auth_session_response(200, [
        'success' => true,
        'authenticated' => true,
        'user' => [
            'id' => (int) $user['id'],
            'full_name' => (string) $user['full_name'],
            'email' => (string) $user['email'],
        ],
    ]);
} catch (Throwable $error) {
    error_log('[Foundev user session] ' . $error->getMessage());
    auth_session_response(500, [
        'success' => false,
        'message' => 'Unable to check your sign-in status right now.',
    ]);
}
