<?php
declare(strict_types=1);
require_once __DIR__ . '/_learning-common.php';
require_once __DIR__ . '/../../backend/lib/learning-package.php';
require_once __DIR__ . '/../../backend/lib/external-assessment.php';
require_once __DIR__ . '/../../backend/lib/external-learning-certificate.php';

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    header('Allow: POST');
    external_learning_json(405, ['success' => false, 'message' => 'Method not allowed.']);
}
external_learning_require_same_origin();
$raw = (string) file_get_contents('php://input');
if (strlen($raw) > 12000) external_learning_json(413, ['success' => false, 'message' => 'Request is too large.']);
$input = json_decode($raw, true);
if (!is_array($input)) external_learning_json(400, ['success' => false, 'message' => 'Invalid request body.']);

try {
    $user = external_learning_user($pdo);
    $projectId = filter_var($input['project_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    $key = trim((string) ($input['item_key'] ?? ''));
    $action = (string) ($input['action'] ?? 'open');
    $position = filter_var($input['position_seconds'] ?? 0, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => 86400]]);
    if (!$projectId || $key === '' || strlen($key) > 500 || !in_array($action, ['open','position','complete'], true) || $position === false) {
        external_learning_json(422, ['success' => false, 'message' => 'Invalid progress update.']);
    }
    $access = external_learning_access($pdo, (int) $user['id'], (int) $projectId);
    if (!$access || !external_learning_access_active($access)) {
        external_learning_json(403, ['success' => false, 'code' => $access ? 'access_expired' : 'not_enrolled', 'message' => 'Active project access is required.']);
    }
    $package = external_learning_latest_package($pdo, (int) $projectId);
    if (!$package) external_learning_json(409, ['success' => false, 'message' => 'Project learning content is not published yet.']);
    $itemStmt = $pdo->prepare(
        "SELECT stable_key, item_kind, estimated_minutes, module_key, sort_order FROM learning_package_items
         WHERE package_id = :package_id AND stable_key = :key AND is_available = 1 AND is_protected = 0
           AND item_kind IN ('lesson','assignment','assessment') LIMIT 1"
    );
    $itemStmt->execute(['package_id' => (int) $package['id'], 'key' => $key]);
    $item = $itemStmt->fetch(PDO::FETCH_ASSOC);
    if (!$item) external_learning_json(404, ['success' => false, 'message' => 'Learning item not found.']);
    if ($item['module_key'] !== null) {
        $lockStmt = $pdo->prepare('SELECT learning_sequential_lock FROM project_catalogue WHERE id = :id');
        $lockStmt->execute(['id' => $projectId]);
        if ((bool) $lockStmt->fetchColumn()) {
            $blockedStmt = $pdo->prepare(
                "SELECT COUNT(*) FROM learning_package_items earlier
                 LEFT JOIN external_student_item_progress p
                   ON p.user_id = :user_id AND p.project_id = :project_id AND p.stable_key = earlier.stable_key
                 WHERE earlier.package_id = :package_id AND earlier.module_key <> :module_key
                   AND earlier.sort_order < :sort_order
                   AND earlier.is_available = 1 AND earlier.is_protected = 0
                   AND earlier.item_kind IN ('lesson','assignment','assessment')
                   AND COALESCE(p.status, 'not_started') <> 'completed'"
            );
            $blockedStmt->execute([
                'user_id' => (int) $user['id'], 'project_id' => (int) $projectId,
                'package_id' => (int) $package['id'], 'module_key' => $item['module_key'],
                'sort_order' => (int) $item['sort_order'],
            ]);
            if ((int) $blockedStmt->fetchColumn() > 0) external_learning_json(423, ['success' => false, 'code' => 'item_locked', 'message' => 'Complete the previous module to unlock this item.']);
        }
    }
    if ($action === 'complete' && $item['item_kind'] === 'assessment') {
        external_learning_json(409, ['success' => false, 'message' => 'Assessments are completed through the assessment flow.']);
    }
    if ($action === 'complete' && $item['item_kind'] === 'assignment') {
        $submissionStmt = $pdo->prepare('SELECT 1 FROM external_student_assignment_submissions WHERE user_id = :user_id AND project_id = :project_id AND stable_key = :key LIMIT 1');
        $submissionStmt->execute(['user_id' => (int) $user['id'], 'project_id' => (int) $projectId, 'key' => $key]);
        if (!$submissionStmt->fetchColumn()) external_learning_json(409, ['success' => false, 'message' => 'Submit your assignment before marking it complete.']);
    }

    $pdo->beginTransaction();
    if ($action === 'complete') {
        $before = $pdo->prepare(
            'SELECT status FROM external_student_item_progress
             WHERE user_id = :user_id AND project_id = :project_id AND stable_key = :key FOR UPDATE'
        );
        $before->execute(['user_id' => (int) $user['id'], 'project_id' => (int) $projectId, 'key' => $key]);
        $wasComplete = $before->fetchColumn() === 'completed';
        $save = $pdo->prepare(
            "INSERT INTO external_student_item_progress
               (user_id, project_id, stable_key, status, completed_at, last_opened_at)
             VALUES (:user_id, :project_id, :key, 'completed', UTC_TIMESTAMP(), UTC_TIMESTAMP())
             ON DUPLICATE KEY UPDATE status = 'completed', completed_at = COALESCE(completed_at, UTC_TIMESTAMP()), last_opened_at = UTC_TIMESTAMP()"
        );
        $save->execute(['user_id' => (int) $user['id'], 'project_id' => (int) $projectId, 'key' => $key]);
        if (!$wasComplete) {
            $minutes = min(240, max(0, (int) ($item['estimated_minutes'] ?? 0)));
            $event = $pdo->prepare(
                'INSERT IGNORE INTO external_student_learning_activity
                   (user_id, project_id, stable_key, completed_at, minutes_learned)
                 VALUES (:user_id, :project_id, :key, UTC_TIMESTAMP(), :minutes)'
            );
            $event->execute(['user_id' => (int) $user['id'], 'project_id' => (int) $projectId, 'key' => $key, 'minutes' => $minutes]);
        }
    } else {
        $status = $action === 'position' ? 'in_progress' : 'in_progress';
        $save = $pdo->prepare(
            "INSERT INTO external_student_item_progress
               (user_id, project_id, stable_key, status, last_position_seconds, last_opened_at)
             VALUES (:user_id, :project_id, :key, :status, :position, UTC_TIMESTAMP())
             ON DUPLICATE KEY UPDATE
               status = IF(status = 'completed', status, VALUES(status)),
               last_position_seconds = VALUES(last_position_seconds),
               last_opened_at = UTC_TIMESTAMP()"
        );
        $save->execute([
            'user_id' => (int) $user['id'], 'project_id' => (int) $projectId, 'key' => $key,
            'status' => $status, 'position' => (int) $position,
        ]);
    }
    $pdo->commit();
    if ($action === 'complete') external_learning_try_issue_certificate($pdo, (int) $user['id'], (int) $projectId);
    external_learning_json(200, ['success' => true, 'status' => $action === 'complete' ? 'completed' : 'in_progress']);
} catch (Throwable $error) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    error_log('[Foundev learning progress] ' . get_class($error) . ': ' . $error->getMessage());
    external_learning_json(500, ['success' => false, 'message' => 'Unable to save your learning progress.']);
}
