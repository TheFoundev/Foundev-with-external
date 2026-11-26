<?php

declare(strict_types=1);

ini_set('display_errors', '0');
ini_set('log_errors', '1');
error_reporting(E_ALL);

header('Content-Type: application/json; charset=UTF-8');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');
header('X-Content-Type-Options: nosniff');

function external_order_response(int $status, array $payload): never
{
    http_response_code($status);
    echo json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    header('Allow: POST');
    external_order_response(405, ['success' => false, 'message' => 'Method not allowed.']);
}

if (stripos((string) ($_SERVER['CONTENT_TYPE'] ?? ''), 'application/json') === false) {
    external_order_response(415, ['success' => false, 'message' => 'Send the request as JSON.']);
}

try {
    $input = json_decode((string) file_get_contents('php://input'), true, 512, JSON_THROW_ON_ERROR);
} catch (Throwable) {
    external_order_response(400, ['success' => false, 'message' => 'Invalid request.']);
}
if (!is_array($input)) {
    external_order_response(400, ['success' => false, 'message' => 'Invalid request.']);
}

$projectId = filter_var($input['project_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
$phone = preg_replace('/\D+/', '', (string) ($input['customer_phone'] ?? ''));
$expectedAmount = filter_var($input['expected_amount'] ?? null, FILTER_VALIDATE_FLOAT);
$expectedCurrency = strtoupper(trim((string) ($input['expected_currency'] ?? '')));

if ($projectId === false || $projectId === null) {
    external_order_response(422, ['success' => false, 'message' => 'Select a valid project.']);
}
if (!is_string($phone) || !preg_match('/^[0-9]{10,15}$/', $phone)) {
    external_order_response(422, ['success' => false, 'message' => 'Enter a valid mobile number using 10 to 15 digits.']);
}
if ($expectedAmount === false || $expectedAmount < 0 || !in_array($expectedCurrency, ['INR', 'USD', 'EUR'], true)) {
    external_order_response(422, ['success' => false, 'message' => 'Refresh the project price before continuing.']);
}

try {
    if (session_status() !== PHP_SESSION_ACTIVE) {
        session_start();
    }
    $userId = filter_var($_SESSION['user_id'] ?? null, FILTER_VALIDATE_INT);
    if ($userId === false || $userId === null || $userId < 1 || ($_SESSION['authenticated'] ?? false) !== true) {
        external_order_response(401, ['success' => false, 'message' => 'Log in to continue.']);
    }

    require_once __DIR__ . '/../../backend/config/db.php';
    $userStmt = $pdo->prepare(
        "SELECT id FROM users
         WHERE id = :id AND account_status = 'active' AND email_verified_at IS NOT NULL
         LIMIT 1"
    );
    $userStmt->execute(['id' => $userId]);
    if (!$userStmt->fetchColumn()) {
        external_order_response(401, ['success' => false, 'message' => 'Your account is not eligible to place project orders.']);
    }

    $pdo->beginTransaction();
    $projectStmt = $pdo->prepare(
        "SELECT pc.id, pc.title, pc.domain, pp.id AS pricing_id, pp.price, pp.currency
         FROM project_catalogue AS pc
         INNER JOIN project_pricing AS pp
            ON pp.project_id = pc.id
           AND pp.customer_type = 'external_institution'
           AND pp.is_active = 1
         WHERE pc.id = :project_id
           AND pc.status = 'published'
         LIMIT 1
         FOR UPDATE"
    );
    $projectStmt->execute(['project_id' => $projectId]);
    $project = $projectStmt->fetch(PDO::FETCH_ASSOC);
    if (!$project) {
        throw new DomainException('This project is not available for purchase right now.');
    }

    $amount = (float) $project['price'];
    $currency = strtoupper((string) $project['currency']);
    if (!is_finite($amount) || $amount <= 0 || !in_array($currency, ['INR', 'USD', 'EUR'], true)) {
        throw new DomainException('This project does not have a valid external student price.');
    }
    if (abs((float) $expectedAmount - $amount) > 0.001 || $expectedCurrency !== $currency) {
        $pdo->rollBack();
        external_order_response(409, [
            'success' => false,
            'message' => 'The project price changed. Review the updated amount before continuing.',
            'current_price' => number_format($amount, 2, '.', ''),
            'currency' => $currency,
        ]);
    }

    $paidStmt = $pdo->prepare(
        "SELECT id FROM external_student_project_orders
         WHERE user_id = :user_id AND project_id = :project_id AND payment_status = 'paid'
         LIMIT 1"
    );
    $paidStmt->execute(['user_id' => $userId, 'project_id' => $projectId]);
    if ($paidStmt->fetchColumn()) {
        throw new DomainException('You have already purchased this project. You can find it in My Projects.');
    }

    $orderReference = 'FDVEX' . strtoupper(bin2hex(random_bytes(12)));
    $insertStmt = $pdo->prepare(
        "INSERT INTO external_student_project_orders
            (order_reference, user_id, project_id, project_title, project_domain, pricing_id, amount, currency, payment_status)
         VALUES (:reference, :user_id, :project_id, :project_title, :project_domain, :pricing_id, :amount, :currency, 'pending')"
    );
    $insertStmt->execute([
        'reference' => $orderReference,
        'user_id' => $userId,
        'project_id' => (int) $project['id'],
        'project_title' => (string) $project['title'],
        'project_domain' => (string) $project['domain'],
        'pricing_id' => (int) $project['pricing_id'],
        'amount' => number_format($amount, 2, '.', ''),
        'currency' => $currency,
    ]);
    $pdo->commit();

    external_order_response(200, [
        'success' => true,
        'message' => 'Your project order is ready for payment review.',
        'order' => [
            'reference' => $orderReference,
            'amount' => number_format($amount, 2, '.', ''),
            'currency' => $currency,
            'project_id' => (int) $project['id'],
            'project_title' => (string) $project['title'],
        ],
        'payment_portal_ready' => false,
    ]);
} catch (DomainException $error) {
    if (isset($pdo) && $pdo instanceof PDO && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    external_order_response(422, ['success' => false, 'message' => $error->getMessage()]);
} catch (Throwable $error) {
    if (isset($pdo) && $pdo instanceof PDO && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log('[Foundev external project order] ' . get_class($error) . ': ' . $error->getMessage());
    external_order_response(500, ['success' => false, 'message' => 'Unable to prepare your project order. Please try again.']);
}
