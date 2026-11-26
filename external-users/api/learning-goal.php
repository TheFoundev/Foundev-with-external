<?php
declare(strict_types=1);
require_once __DIR__ . '/_learning-common.php';
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    header('Allow: POST');
    external_learning_json(405, ['success' => false, 'message' => 'Method not allowed.']);
}
external_learning_require_same_origin();
try {
    $user = external_learning_user($pdo);
    $input = json_decode((string) file_get_contents('php://input'), true);
    $target = filter_var(is_array($input) ? ($input['daily_item_target'] ?? null) : null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 20]]);
    if ($target === false || $target === null) external_learning_json(422, ['success' => false, 'message' => 'Choose a daily goal between 1 and 20 items.']);
    $stmt = $pdo->prepare('INSERT INTO external_student_learning_goals (user_id, daily_item_target) VALUES (:user_id, :target) ON DUPLICATE KEY UPDATE daily_item_target = VALUES(daily_item_target)');
    $stmt->execute(['user_id' => (int) $user['id'], 'target' => (int) $target]);
    external_learning_json(200, ['success' => true, 'daily_item_target' => (int) $target]);
} catch (Throwable $error) {
    error_log('[Foundev learning goal] ' . $error->getMessage());
    external_learning_json(500, ['success' => false, 'message' => 'Unable to update your daily goal.']);
}
