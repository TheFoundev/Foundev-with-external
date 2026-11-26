<?php
declare(strict_types=1);

require_once __DIR__ . '/_learning-common.php';
require_once __DIR__ . '/../../backend/lib/learning-package.php';
require_once __DIR__ . '/../../backend/lib/external-assessment.php';

try {
    if (strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? '')) !== 'POST') { header('Allow: POST'); external_learning_json(405, ['success' => false, 'message' => 'Method not allowed.']); }
    external_learning_require_same_origin();
    $user = external_learning_user($pdo);
    external_assessment_rate_limit('violations', 20, 60);
    $body = external_assessment_json_body(4000);
    $attemptId = filter_var($body['attempt_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    $projectId = filter_var($body['project_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    $type = strtolower(trim((string) ($body['type'] ?? '')));
    $allowed = ['fullscreen_exit','visibility_hidden','window_blur','blocked_shortcut','screenshot_shortcut','context_menu','copy_paste','back_navigation','resume'];
    if (!$attemptId || !$projectId || !in_array($type, $allowed, true)) external_learning_json(422, ['success' => false, 'message' => 'Invalid assessment violation.']);
    external_assessment_require_project_access($pdo, (int) $user['id'], (int) $projectId);

    $pdo->beginTransaction();
    $attempt = external_assessment_load_attempt($pdo, (int) $attemptId, (int) $user['id'], (int) $projectId, true);
    if (!$attempt) { $pdo->rollBack(); external_learning_json(404, ['success' => false, 'message' => 'Assessment attempt not found.']); }
    if ($attempt['status'] !== 'in_progress') {
        $pdo->rollBack();
        external_learning_json(200, ['success' => true, 'terminal' => true, 'status' => $attempt['status'], 'violation_count' => (int) $attempt['violation_count']]);
    }
    $now = new DateTimeImmutable((string) $pdo->query('SELECT UTC_TIMESTAMP()')->fetchColumn(), new DateTimeZone('UTC'));
    $ends = new DateTimeImmutable((string) $attempt['ends_at'], new DateTimeZone('UTC'));
    if ($now > $ends->modify('+5 seconds')) {
        external_assessment_finalize($pdo, $attempt, 'timeout');
        $pdo->commit();
        external_learning_json(200, ['success' => true, 'terminal' => true, 'status' => 'auto_submitted_timeout', 'violation_count' => (int) $attempt['violation_count']]);
    }
    $insert = $pdo->prepare('INSERT INTO external_assessment_violations(attempt_id,violation_type,occurred_at) VALUES(:attempt,:type,UTC_TIMESTAMP())');
    $insert->execute(['attempt' => (int) $attemptId, 'type' => $type]);
    $count = (int) $attempt['violation_count'] + 1;
    $update = $pdo->prepare('UPDATE external_assessment_attempts SET violation_count=:count WHERE id=:id AND status=\'in_progress\'');
    $update->execute(['count' => min(255, $count), 'id' => (int) $attemptId]);
    $max = max(1, (int) $attempt['max_violations']);
    $terminal = null;
    if ($count >= $max) $terminal = external_assessment_finalize($pdo, $attempt, 'violations');
    $pdo->commit();
    external_learning_json(200, [
        'success' => true, 'terminal' => $terminal !== null,
        'status' => $terminal['status'] ?? 'in_progress', 'violation_count' => $count,
        'max_violations' => $max, 'message' => $terminal ? 'The allowed violations were exceeded and your attempt was submitted.' : null,
    ]);
} catch (Throwable $error) {
    if (isset($pdo) && $pdo->inTransaction()) $pdo->rollBack();
    error_log('[Foundev assessment violation] ' . get_class($error) . ': ' . $error->getMessage());
    external_learning_json(500, ['success' => false, 'message' => 'Unable to record the assessment event.']);
}
