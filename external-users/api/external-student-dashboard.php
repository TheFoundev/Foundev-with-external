<?php

declare(strict_types=1);

ini_set('display_errors', '0');
ini_set('log_errors', '1');
error_reporting(E_ALL);

header('Content-Type: application/json; charset=UTF-8');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');
header('X-Content-Type-Options: nosniff');

function external_dashboard_response(int $status, array $payload): never
{
    http_response_code($status);
    echo json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') {
    header('Allow: GET');
    external_dashboard_response(405, ['success' => false, 'message' => 'Method not allowed.']);
}

try {
    if (session_status() !== PHP_SESSION_ACTIVE) {
        session_start();
    }
    $userId = filter_var($_SESSION['user_id'] ?? null, FILTER_VALIDATE_INT);
    if ($userId === false || $userId === null || $userId < 1 || ($_SESSION['authenticated'] ?? false) !== true) {
        external_dashboard_response(401, ['success' => false, 'authenticated' => false, 'message' => 'Please log in to view your dashboard.']);
    }

    require_once __DIR__ . '/../../backend/config/db.php';
    $userStmt = $pdo->prepare(
        "SELECT id, full_name, email, created_at
         FROM users
         WHERE id = :id AND account_status = 'active' AND email_verified_at IS NOT NULL
         LIMIT 1"
    );
    $userStmt->execute(['id' => $userId]);
    $user = $userStmt->fetch(PDO::FETCH_ASSOC);
    if (!$user) {
        external_dashboard_response(401, ['success' => false, 'authenticated' => false, 'message' => 'Your account is not active.']);
    }

    $ordersStmt = $pdo->prepare(
        'SELECT
            order_reference,
            project_id,
            amount,
            currency,
            payment_status,
            created_at,
            payment_verified_at,
            access_starts_at,
            access_expires_at,
            orders.project_title,
            orders.project_domain
         FROM external_student_project_orders AS orders
         WHERE orders.user_id = :user_id
         ORDER BY orders.created_at DESC
         LIMIT 30'
    );
    $ordersStmt->execute(['user_id' => $userId]);
    $orders = array_map(static function (array $order): array {
        return [
            'order_reference' => (string) $order['order_reference'],
            'project_id' => $order['project_id'] !== null
                ? (int) $order['project_id']
                : null,
            'project_title' => (string) $order['project_title'],
            'domain' => (string) $order['project_domain'],
            'amount' => (string) $order['amount'],
            'currency' => (string) $order['currency'],
            'payment_status' => (string) $order['payment_status'],
            'created_at' => (string) $order['created_at'],
            'payment_verified_at' => $order['payment_verified_at'] !== null
                ? (string) $order['payment_verified_at']
                : null,
            'access_starts_at' => $order['access_starts_at'] !== null
                ? (string) $order['access_starts_at']
                : null,
            'access_expires_at' => $order['access_expires_at'] !== null
                ? (string) $order['access_expires_at']
                : null,
        ];
    }, $ordersStmt->fetchAll(PDO::FETCH_ASSOC));
    $countStmt = $pdo->prepare(
        "SELECT COUNT(DISTINCT project_id)
         FROM external_student_project_orders
         WHERE user_id = :user_id AND payment_status = 'paid'"
    );
    $countStmt->execute(['user_id' => $userId]);
    $purchasedCount = (int) $countStmt->fetchColumn();

    external_dashboard_response(200, [
        'success' => true,
        'authenticated' => true,
        'user' => [
            'id' => (int) $user['id'],
            'full_name' => (string) $user['full_name'],
            'email' => (string) $user['email'],
            'created_at' => (string) $user['created_at'],
        ],
        'purchased_count' => $purchasedCount,
        'orders' => $orders,
    ]);
} catch (Throwable $error) {
    error_log('[Foundev external student dashboard] ' . $error->getMessage());
    external_dashboard_response(500, [
        'success' => false,
        'message' => 'Unable to load your dashboard right now.',
    ]);
}
