<?php

declare(strict_types=1);

ini_set('display_errors', '0');
ini_set('log_errors', '1');
error_reporting(E_ALL);

header('Content-Type: application/json; charset=UTF-8');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');
header('X-Content-Type-Options: nosniff');

function payment_verify_response(int $status, array $payload): never
{
    http_response_code($status);
    echo json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

function payment_provider_get(string $url, string $appId, string $secret): array
{
    $curl = curl_init($url);
    if ($curl === false) {
        throw new RuntimeException('Unable to initialize payment verification.');
    }
    curl_setopt_array($curl, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_TIMEOUT => 30,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
        CURLOPT_HTTPHEADER => [
            'Accept: application/json',
            'x-api-version: 2023-08-01',
            'x-client-id: ' . $appId,
            'x-client-secret: ' . $secret,
        ],
    ]);
    $body = curl_exec($curl);
    $status = (int) curl_getinfo($curl, CURLINFO_HTTP_CODE);
    $error = curl_error($curl);
    curl_close($curl);
    if ($body === false || $status < 200 || $status >= 300) {
        error_log('[Foundev external payment verify] Cashfree HTTP ' . $status . ': ' . substr($error, 0, 250));
        throw new RuntimeException('Unable to verify the payment right now.');
    }
    $data = json_decode((string) $body, true, 512, JSON_THROW_ON_ERROR);
    if (!is_array($data)) {
        throw new RuntimeException('The payment provider returned an invalid response.');
    }
    return $data;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    header('Allow: POST');
    payment_verify_response(405, ['success' => false, 'message' => 'Method not allowed.']);
}

try {
    $input = json_decode((string) file_get_contents('php://input'), true, 512, JSON_THROW_ON_ERROR);
} catch (Throwable) {
    payment_verify_response(400, ['success' => false, 'message' => 'Invalid request.']);
}
$reference = is_array($input) ? trim((string) ($input['order_reference'] ?? '')) : '';
if (!preg_match('/^FDVEX[A-F0-9]{24}$/', $reference)) {
    payment_verify_response(422, ['success' => false, 'message' => 'A valid order reference is required.']);
}

try {
    if (session_status() !== PHP_SESSION_ACTIVE) {
        session_start();
    }
    $userId = filter_var($_SESSION['user_id'] ?? null, FILTER_VALIDATE_INT);
    if ($userId === false || $userId === null || $userId < 1 || ($_SESSION['authenticated'] ?? false) !== true) {
        payment_verify_response(401, ['success' => false, 'message' => 'Log in to verify this payment.']);
    }

    require_once __DIR__ . '/../../backend/config/db.php';
    $userStmt = $pdo->prepare(
        "SELECT id FROM users
         WHERE id = :id AND account_status = 'active' AND email_verified_at IS NOT NULL
         LIMIT 1"
    );
    $userStmt->execute(['id' => $userId]);
    if (!$userStmt->fetchColumn()) {
        payment_verify_response(401, ['success' => false, 'message' => 'Your account is not eligible to verify this payment.']);
    }

    $orderStmt = $pdo->prepare(
        'SELECT id, order_reference, cashfree_order_id, amount, currency, payment_status
         FROM external_student_project_orders
         WHERE order_reference = :reference AND user_id = :user_id
         LIMIT 1'
    );
    $orderStmt->execute(['reference' => $reference, 'user_id' => $userId]);
    $order = $orderStmt->fetch(PDO::FETCH_ASSOC);
    if (!$order) {
        payment_verify_response(404, ['success' => false, 'message' => 'Payment order not found.']);
    }
    if ($order['payment_status'] === 'paid') {
        payment_verify_response(200, ['success' => true, 'paid' => true, 'message' => 'Payment is already confirmed.']);
    }
    if (empty($order['cashfree_order_id'])) {
        payment_verify_response(409, ['success' => false, 'paid' => false, 'message' => 'The payment order is not ready for verification.']);
    }

    $cashfreeConfig = require __DIR__ . '/../../backend/config/cashfree-loader.php';
    $apiBase = rtrim((string) $cashfreeConfig['base_url'], '/');
    $providerOrder = payment_provider_get(
        $apiBase . '/orders/' . rawurlencode($reference),
        (string) $cashfreeConfig['app_id'],
        (string) $cashfreeConfig['secret_key']
    );
    $providerPaid = strtoupper((string) ($providerOrder['order_status'] ?? '')) === 'PAID';
    $matches =
        (string) ($providerOrder['order_id'] ?? '') === $reference &&
        (string) ($providerOrder['cf_order_id'] ?? '') === (string) $order['cashfree_order_id'] &&
        abs((float) ($providerOrder['order_amount'] ?? -1) - (float) $order['amount']) <= 0.001 &&
        strtoupper((string) ($providerOrder['order_currency'] ?? '')) === strtoupper((string) $order['currency']);

    if (!$providerPaid || !$matches) {
        payment_verify_response(200, [
            'success' => true,
            'paid' => false,
            'message' => $providerPaid
                ? 'Payment details did not match this order. Contact Foundev support.'
                : 'The payment provider has not confirmed payment yet.',
        ]);
    }

    $payments = payment_provider_get(
        $apiBase . '/orders/' . rawurlencode($reference) . '/payments',
        (string) $cashfreeConfig['app_id'],
        (string) $cashfreeConfig['secret_key']
    );
    $successfulPayment = null;
    foreach ($payments as $payment) {
        if (!is_array($payment)) {
            continue;
        }
        if (
            strtoupper((string) ($payment['payment_status'] ?? '')) === 'SUCCESS' &&
            abs((float) ($payment['payment_amount'] ?? -1) - (float) $order['amount']) <= 0.001 &&
            strtoupper((string) ($payment['payment_currency'] ?? '')) === strtoupper((string) $order['currency'])
        ) {
            $successfulPayment = $payment;
            break;
        }
    }
    if (!$successfulPayment) {
        payment_verify_response(200, ['success' => true, 'paid' => false, 'message' => 'The payment is not confirmed yet.']);
    }

    $pdo->beginTransaction();
    $lockStmt = $pdo->prepare(
        'SELECT payment_status FROM external_student_project_orders
         WHERE id = :id AND user_id = :user_id FOR UPDATE'
    );
    $lockStmt->execute(['id' => $order['id'], 'user_id' => $userId]);
    $currentStatus = $lockStmt->fetchColumn();
    if ($currentStatus !== 'paid') {
        $updateStmt = $pdo->prepare(
            "UPDATE external_student_project_orders
             SET payment_status = 'paid',
                 cashfree_payment_id = :payment_id,
                 cashfree_payment_method = :payment_method,
                 payment_verified_at = UTC_TIMESTAMP(),
                 access_starts_at = UTC_TIMESTAMP(),
                 access_expires_at = DATE_ADD(UTC_TIMESTAMP(), INTERVAL 6 MONTH)
             WHERE id = :id AND user_id = :user_id AND payment_status = 'pending'"
        );
        $updateStmt->execute([
            'payment_id' => substr((string) ($successfulPayment['cf_payment_id'] ?? ''), 0, 128),
            'payment_method' => substr((string) ($successfulPayment['payment_group'] ?? ''), 0, 60) ?: null,
            'id' => $order['id'],
            'user_id' => $userId,
        ]);
        if ($updateStmt->rowCount() !== 1) {
            throw new RuntimeException('Payment status could not be updated.');
        }
    }
    $pdo->commit();

    payment_verify_response(200, [
        'success' => true,
        'paid' => true,
        'message' => 'Payment confirmed. The project is now in your dashboard.',
    ]);
} catch (Throwable $error) {
    if (isset($pdo) && $pdo instanceof PDO && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log('[Foundev external payment verify] ' . get_class($error) . ': ' . $error->getMessage());
    payment_verify_response(503, ['success' => false, 'message' => 'Payment verification is temporarily unavailable. Please try again.']);
}
