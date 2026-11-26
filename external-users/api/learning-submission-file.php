<?php
declare(strict_types=1);
require_once __DIR__ . '/_learning-common.php';
require_once __DIR__ . '/../../backend/lib/learning-package.php';
try {
    $user = external_learning_user($pdo);
    $id = filter_var($_GET['id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    if (!$id) external_learning_json(422, ['success' => false, 'message' => 'A valid submission is required.']);
    $stmt = $pdo->prepare('SELECT project_id, file_path, original_filename FROM external_student_assignment_submissions WHERE id = :id AND user_id = :user_id LIMIT 1');
    $stmt->execute(['id' => $id, 'user_id' => (int) $user['id']]);
    $submission = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$submission) external_learning_json(404, ['success' => false, 'message' => 'Submission file not found.']);
    $access = external_learning_access($pdo, (int) $user['id'], (int) $submission['project_id']);
    if (!$access || !external_learning_access_active($access)) external_learning_json(403, ['success' => false, 'message' => 'Active project access is required.']);
    if (!$submission['file_path']) external_learning_json(404, ['success' => false, 'message' => 'This submission has no file.']);
    $path = foundev_package_path((string) $submission['file_path']);
    if (!is_file($path)) external_learning_json(404, ['success' => false, 'message' => 'Submission file not found.']);
    $name = str_replace(["\r", "\n", '"'], '', (string) $submission['original_filename']);
    header('Content-Type: application/octet-stream');
    header('Content-Disposition: attachment; filename="' . rawurlencode($name) . '"');
    header('Content-Length: ' . (string) filesize($path));
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: private, no-store, max-age=0');
    header("Content-Security-Policy: default-src 'none'; frame-ancestors 'none'");
    readfile($path);
    exit;
} catch (Throwable $error) {
    error_log('[Foundev submission file] ' . $error->getMessage());
    external_learning_json(500, ['success' => false, 'message' => 'Unable to retrieve this submission file.']);
}
