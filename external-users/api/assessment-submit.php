<?php
declare(strict_types=1);

require_once __DIR__ . '/_learning-common.php';
require_once __DIR__ . '/../../backend/lib/learning-package.php';
require_once __DIR__ . '/../../backend/lib/external-assessment.php';
require_once __DIR__ . '/../../backend/lib/external-learning-certificate.php';

try {
    if (strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? '')) !== 'POST') { header('Allow: POST'); external_learning_json(405, ['success' => false, 'message' => 'Method not allowed.']); }
    external_learning_require_same_origin();
    $user = external_learning_user($pdo);
    $body = external_assessment_json_body(4000);
    $attemptId = filter_var($body['attempt_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    $projectId = filter_var($body['project_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    $reason = (string) ($body['reason'] ?? 'manual');
    if (!$attemptId || !$projectId || !in_array($reason, ['manual','timeout'], true)) external_learning_json(422, ['success' => false, 'message' => 'Invalid assessment submission.']);
    external_assessment_require_project_access($pdo, (int) $user['id'], (int) $projectId);

    // Repeated submits for an already finalized attempt are idempotent result fetches.
    // Do not rate-limit these, or a lost first response can leave the student stuck.
    $statusStmt = $pdo->prepare('SELECT status FROM external_assessment_attempts WHERE id=:id AND user_id=:user AND project_id=:project LIMIT 1');
    $statusStmt->execute(['id' => (int) $attemptId, 'user' => (int) $user['id'], 'project' => (int) $projectId]);
    $attemptStatus = $statusStmt->fetchColumn();
    if ($attemptStatus === false || $attemptStatus === 'in_progress') external_assessment_rate_limit('submit', 8, 60);

    $pdo->beginTransaction();
    $attempt = external_assessment_load_attempt($pdo, (int) $attemptId, (int) $user['id'], (int) $projectId, true);
    if (!$attempt) { $pdo->rollBack(); external_learning_json(404, ['success' => false, 'message' => 'Assessment attempt not found.']); }
    if ($attempt['status'] !== 'in_progress') {
        $pdo->rollBack();
        $progress = external_assessment_student_progress($pdo, (int) $attempt['setting_id'], (int) $user['id'], (int) ($attempt['max_attempts'] ?? 3));
        external_assessment_record_progress($pdo, (int) $user['id'], (int) $projectId, (string) $attempt['stable_key'], $progress);
        $certificate = external_learning_try_issue_certificate($pdo, (int) $user['id'], (int) $projectId);
        external_learning_json(200, [
            'success' => true, 'terminal' => true, 'already_closed' => true,
            'attempt' => ['id' => (int) $attempt['id'], 'status' => (string) $attempt['status'],
                'score' => $attempt['score'] === null ? null : (float) $attempt['score'],
                'submission_reason' => $attempt['submission_reason'] ?? null],
            'review' => external_assessment_student_review($pdo, $attempt),
            'attempt_progress' => $progress,
            'certificate' => $certificate ?: null,
        ]);
    }
    $now = new DateTimeImmutable((string) $pdo->query('SELECT UTC_TIMESTAMP()')->fetchColumn(), new DateTimeZone('UTC'));
    $ends = new DateTimeImmutable((string) $attempt['ends_at'], new DateTimeZone('UTC'));
    if ($reason === 'timeout' && $now < $ends) { $pdo->rollBack(); external_learning_json(409, ['success' => false, 'code' => 'timer_running', 'message' => 'The server timer has not reached zero yet.']); }
    if ($now > $ends->modify('+5 seconds')) $reason = 'timeout';
    $result = external_assessment_finalize($pdo, $attempt, $reason);
    $progress = external_assessment_student_progress($pdo, (int) $attempt['setting_id'], (int) $user['id'], (int) ($attempt['max_attempts'] ?? 3));
    external_assessment_record_progress($pdo, (int) $user['id'], (int) $projectId, (string) $attempt['stable_key'], $progress);
    $pdo->commit();
    $certificate = external_learning_try_issue_certificate($pdo, (int) $user['id'], (int) $projectId);
    $showScore = $result['auto_graded'];
    $studentReview = $showScore ? external_assessment_student_review($pdo, array_replace($attempt, ['status' => $result['status'], 'score' => $result['score']])) : null;
    external_learning_json(200, [
        'success' => true, 'terminal' => true,
        'attempt' => [
            'id' => (int) $attempt['id'], 'status' => $result['status'],
            'score' => $showScore ? $result['score'] : null,
            'submission_reason' => $reason,
        ],
        'review' => $studentReview,
        'attempt_progress' => $progress,
        'certificate' => $certificate ?: null,
        'review_required' => (bool) $result['review_required'],
        'message' => $showScore ? 'Your assessment has been submitted.' : (($result['review_required'] || !$result['auto_graded']) ? 'Submitted, awaiting review.' : 'Your assessment has been submitted.'),
    ]);
} catch (Throwable $error) {
    if (isset($pdo) && $pdo->inTransaction()) $pdo->rollBack();
    error_log('[Foundev assessment submit] ' . get_class($error) . ': ' . $error->getMessage());
    external_learning_json(500, ['success' => false, 'message' => 'Unable to submit this assessment.']);
}
