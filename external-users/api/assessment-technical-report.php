<?php
declare(strict_types=1);

require_once __DIR__ . '/_learning-common.php';
require_once __DIR__ . '/../../backend/lib/external-assessment.php';

try {
    if (strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? '')) !== 'POST') { header('Allow: POST'); external_learning_json(405, ['success' => false, 'message' => 'Method not allowed.']); }
    external_learning_require_same_origin();
    $user = external_learning_user($pdo);
    external_assessment_rate_limit('technical_report', 4, 3600);
    $body = external_assessment_json_body(5000);
    $attemptId = filter_var($body['attempt_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    $projectId = filter_var($body['project_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    $details = trim((string) ($body['details'] ?? ''));
    if (!$attemptId || !$projectId || $details === '' || strlen($details) > 2000) external_learning_json(422, ['success' => false, 'message' => 'Describe the technical problem in 2,000 characters or fewer.']);
    external_assessment_require_project_access($pdo, (int) $user['id'], (int) $projectId);
    $attempt = external_assessment_load_attempt($pdo, (int) $attemptId, (int) $user['id'], (int) $projectId);
    if (!$attempt || $attempt['status'] !== 'in_progress') external_learning_json(409, ['success' => false, 'message' => 'A technical report can only be added to an active attempt.']);
    $stmt = $pdo->prepare('INSERT INTO external_assessment_violations(attempt_id,violation_type,details,occurred_at) VALUES(:attempt,\'technical_problem\',:details,UTC_TIMESTAMP())');
    $stmt->execute(['attempt' => (int) $attemptId, 'details' => $details]);
    external_learning_json(201, ['success' => true, 'message' => 'Your technical report was sent to the assessment staff.']);
} catch (Throwable $error) {
    error_log('[Foundev assessment technical report] ' . get_class($error) . ': ' . $error->getMessage());
    external_learning_json(500, ['success' => false, 'message' => 'Unable to submit your technical report.']);
}
