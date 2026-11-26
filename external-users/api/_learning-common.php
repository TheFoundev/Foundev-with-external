<?php
declare(strict_types=1);

require_once __DIR__ . '/../../backend/config/db.php';

function external_learning_json(int $status, array $payload): never
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
    header('X-Content-Type-Options: nosniff');
    echo json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

function external_learning_user(PDO $pdo): array
{
    if (session_status() !== PHP_SESSION_ACTIVE && !session_start()) {
        external_learning_json(500, ['success' => false, 'message' => 'Unable to start the student session.']);
    }
    $id = filter_var($_SESSION['user_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    if (!$id || ($_SESSION['authenticated'] ?? false) !== true) {
        external_learning_json(401, ['success' => false, 'authenticated' => false, 'message' => 'Please log in to continue.']);
    }
    $stmt = $pdo->prepare("SELECT id, full_name, email FROM users WHERE id = :id AND account_status = 'active' AND email_verified_at IS NOT NULL LIMIT 1");
    $stmt->execute(['id' => $id]);
    $user = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$user) external_learning_json(401, ['success' => false, 'authenticated' => false, 'message' => 'Your account is not active.']);
    return $user;
}

function external_learning_require_same_origin(): void
{
    $origin = (string) ($_SERVER['HTTP_ORIGIN'] ?? '');
    if ($origin === '') return; // SameSite=Lax session cookies remain the baseline.
    $expected = ((isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http')
        . '://' . (string) ($_SERVER['HTTP_HOST'] ?? '');
    if (!hash_equals($expected, $origin)) {
        external_learning_json(403, ['success' => false, 'message' => 'Cross-origin request denied.']);
    }
}

function external_learning_access(PDO $pdo, int $userId, int $projectId): array|false
{
    $stmt = $pdo->prepare(
        "SELECT id, access_starts_at, access_expires_at, access_type
         FROM (
             SELECT id, access_starts_at, access_expires_at, 'purchase' AS access_type,
                    payment_verified_at AS granted_at
             FROM external_student_project_orders
             WHERE user_id = :paid_user AND project_id = :paid_project AND payment_status = 'paid'
             UNION ALL
             SELECT id, starts_at AS access_starts_at, expires_at AS access_expires_at,
                    'test' AS access_type, created_at AS granted_at
             FROM external_student_learning_test_access
             WHERE user_id = :test_user AND project_id = :test_project
         ) AS entitlements
         ORDER BY access_expires_at DESC, granted_at DESC
         LIMIT 1"
    );
    $stmt->execute([
        'paid_user' => $userId, 'paid_project' => $projectId,
        'test_user' => $userId, 'test_project' => $projectId,
    ]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return $row ?: false;
}

function external_learning_access_active(array|false $access): bool
{
    if (!$access) return false;
    $now = time();
    $start = external_learning_utc_timestamp($access['access_starts_at'] ?? null);
    $end = external_learning_utc_timestamp($access['access_expires_at'] ?? null);
    return ($start === false || $start <= $now) && $end !== false && $end > $now;
}

function external_learning_utc_timestamp(mixed $value): int|false
{
    if (!is_string($value) || trim($value) === '') return false;
    try {
        return (new DateTimeImmutable($value, new DateTimeZone('UTC')))->getTimestamp();
    } catch (Throwable) {
        return false;
    }
}

function external_learning_latest_package(PDO $pdo, int $projectId): array|false
{
    $stmt = $pdo->prepare(
        "SELECT id, version_number, extracted_path, sha256, indexed_at
         FROM learning_content_packages
         WHERE catalogue_project_id = :project_id AND status = 'published'
         ORDER BY version_number DESC, id DESC LIMIT 1"
    );
    $stmt->execute(['project_id' => $projectId]);
    return $stmt->fetch(PDO::FETCH_ASSOC) ?: false;
}
