<?php
declare(strict_types=1);

require_once __DIR__ . '/_learning-common.php';
require_once __DIR__ . '/../../backend/lib/learning-package.php';
require_once __DIR__ . '/../../backend/lib/external-assessment.php';

try {
    if (strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? '')) !== 'POST') { header('Allow: POST'); external_learning_json(405, ['success' => false, 'message' => 'Method not allowed.']); }
    external_learning_require_same_origin();
    $user = external_learning_user($pdo);
    external_assessment_rate_limit('answers', 50, 60);
    $body = external_assessment_json_body();
    $attemptId = filter_var($body['attempt_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    $projectId = filter_var($body['project_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    $questionId = trim((string) ($body['question_id'] ?? ''));
    if (!$attemptId || !$projectId || $questionId === '' || strlen($questionId) > 191) external_learning_json(422, ['success' => false, 'message' => 'A valid assessment answer is required.']);
    external_assessment_require_project_access($pdo, (int) $user['id'], (int) $projectId);

    $pdo->beginTransaction();
    $attempt = external_assessment_load_attempt($pdo, (int) $attemptId, (int) $user['id'], (int) $projectId, true);
    if (!$attempt) { $pdo->rollBack(); external_learning_json(404, ['success' => false, 'message' => 'Assessment attempt not found.']); }
    if ($attempt['status'] !== 'in_progress') { $pdo->rollBack(); external_learning_json(409, ['success' => false, 'code' => 'attempt_closed', 'status' => $attempt['status'], 'message' => 'This assessment attempt is already closed.']); }
    $now = new DateTimeImmutable((string) $pdo->query('SELECT UTC_TIMESTAMP()')->fetchColumn(), new DateTimeZone('UTC'));
    $ends = new DateTimeImmutable((string) $attempt['ends_at'], new DateTimeZone('UTC'));
    if ($now > $ends->modify('+5 seconds')) {
        external_assessment_finalize($pdo, $attempt, 'timeout');
        $pdo->commit();
        external_learning_json(409, ['success' => false, 'code' => 'time_expired', 'status' => 'auto_submitted_timeout', 'message' => 'The assessment time has ended.']);
    }

    $content = external_assessment_load_package($pdo, (int) $projectId, (string) $attempt['stable_key']);
    $questions = external_assessment_safe_questions($content['assessment']);
    $question = null;
    foreach ($questions as $candidate) if ($candidate['question_id'] === $questionId) { $question = $candidate; break; }
    if (!$question) { $pdo->rollBack(); external_learning_json(404, ['success' => false, 'message' => 'Question not found.']); }
    $flagged = filter_var($body['flagged'] ?? false, FILTER_VALIDATE_BOOLEAN);
    $hasAnswer = array_key_exists('answer', $body);
    $answer = $hasAnswer ? $body['answer'] : null;
    if (!$hasAnswer) {
        $existing = $pdo->prepare('SELECT answer_json FROM external_assessment_answers WHERE attempt_id = :attempt AND question_id = :question');
        $existing->execute(['attempt' => (int) $attemptId, 'question' => $questionId]);
        $raw = $existing->fetchColumn();
        $answer = $raw === false ? null : json_decode((string) $raw, true);
    }
    if (is_string($answer) && strlen($answer) > 10000) { $pdo->rollBack(); external_learning_json(422, ['success' => false, 'message' => 'Text answers are limited to 10,000 characters.']); }
    if (is_array($answer) && count($answer) > 100) { $pdo->rollBack(); external_learning_json(422, ['success' => false, 'message' => 'Too many selected options.']); }
    if ($question['options']) {
        $valid = array_column($question['options'], 'option_id');
        $values = is_array($answer) ? $answer : ($answer === null || $answer === '' ? [] : [$answer]);
        foreach ($values as $value) {
            if (!is_string($value) || !in_array($value, $valid, true)) { $pdo->rollBack(); external_learning_json(422, ['success' => false, 'message' => 'An answer contains an invalid option.']); }
        }
        if ($question['type'] === 'single_choice' && count($values) > 1) { $pdo->rollBack(); external_learning_json(422, ['success' => false, 'message' => 'Choose one option for this question.']); }
        if ($question['type'] === 'single_choice' && is_array($answer) && count($answer) === 1) $answer = $answer[0];
    } elseif (!is_string($answer) && $answer !== null) {
        $pdo->rollBack(); external_learning_json(422, ['success' => false, 'message' => 'Enter a text answer.']);
    }
    $save = $pdo->prepare(
        'INSERT INTO external_assessment_answers(attempt_id,question_id,answer_json,flagged)
         VALUES(:attempt,:question,:answer,:flagged)
         ON DUPLICATE KEY UPDATE answer_json=VALUES(answer_json),flagged=VALUES(flagged)'
    );
    $save->execute(['attempt' => (int) $attemptId, 'question' => $questionId, 'answer' => json_encode($answer, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR), 'flagged' => $flagged ? 1 : 0]);
    $pdo->commit();
    external_learning_json(200, ['success' => true, 'saved_at' => $now->format('Y-m-d\TH:i:s\Z')]);
} catch (Throwable $error) {
    if (isset($pdo) && $pdo->inTransaction()) $pdo->rollBack();
    error_log('[Foundev assessment answer] ' . get_class($error) . ': ' . $error->getMessage());
    external_learning_json(500, ['success' => false, 'message' => 'Unable to save this assessment answer.']);
}
