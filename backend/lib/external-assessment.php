<?php
declare(strict_types=1);

/** Server-only assessment package access, grading, attempt, and rate-limit helpers. */

function external_assessment_require_project_access(PDO $pdo, int $userId, int $projectId): array
{
    $access = external_learning_access($pdo, $userId, $projectId);
    if (!$access) {
        external_learning_json(403, ['success' => false, 'code' => 'not_enrolled', 'message' => 'This project is not in your account.']);
    }
    if (!external_learning_access_active($access)) {
        external_learning_json(403, ['success' => false, 'code' => 'access_expired', 'message' => 'Project access has expired.']);
    }
    return $access;
}

function external_assessment_rate_limit(string $action, int $limit, int $windowSeconds): void
{
    if (session_status() !== PHP_SESSION_ACTIVE) session_start();
    $now = time();
    $key = 'learning_assessment_' . preg_replace('/[^a-z0-9_]/i', '', $action);
    $events = array_values(array_filter(
        is_array($_SESSION[$key] ?? null) ? $_SESSION[$key] : [],
        static fn($stamp) => is_int($stamp) && $stamp > $now - $windowSeconds
    ));
    if (count($events) >= $limit) {
        external_learning_json(429, ['success' => false, 'message' => 'Too many assessment requests. Wait briefly and try again.']);
    }
    $events[] = $now;
    $_SESSION[$key] = $events;
}

function external_assessment_load_package(PDO $pdo, int $projectId, string $itemKey): array
{
    $package = external_learning_latest_package($pdo, $projectId);
    if (!$package || empty($package['extracted_path'])) {
        external_learning_json(404, ['success' => false, 'message' => 'Published assessment content was not found.']);
    }
    $itemStmt = $pdo->prepare(
        "SELECT stable_key, relative_path, module_key, module_title, display_title, sort_order
         FROM learning_package_items
         WHERE package_id = :package_id AND stable_key = :stable_key
           AND item_kind = 'assessment' AND is_available = 1 AND is_protected = 0
         LIMIT 1"
    );
    $itemStmt->execute(['package_id' => (int) $package['id'], 'stable_key' => $itemKey]);
    $item = $itemStmt->fetch(PDO::FETCH_ASSOC);
    if (!$item) external_learning_json(404, ['success' => false, 'message' => 'Assessment not found.']);

    $root = foundev_package_path((string) $package['extracted_path']);
    $assessmentPath = $root . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, (string) $item['relative_path']);
    $realRoot = realpath($root);
    $realAssessment = realpath($assessmentPath);
    if ($realRoot === false || $realAssessment === false || !is_file($realAssessment)
        || strncasecmp($realAssessment, $realRoot . DIRECTORY_SEPARATOR, strlen($realRoot . DIRECTORY_SEPARATOR)) !== 0) {
        external_learning_json(404, ['success' => false, 'message' => 'Assessment content is unavailable.']);
    }
    $assessment = json_decode((string) file_get_contents($realAssessment), true);
    if (!is_array($assessment) || !is_array($assessment['questions'] ?? null)) {
        external_learning_json(422, ['success' => false, 'message' => 'Assessment content is not a supported question document.']);
    }

    // Answer keys are read only by this server helper and never enter student payloads.
    $keyPath = dirname($realAssessment) . DIRECTORY_SEPARATOR . 'answer-key.json';
    $answerKey = null;
    if (is_file($keyPath)) {
        $realKey = realpath($keyPath);
        if ($realKey !== false && strncasecmp($realKey, $realRoot . DIRECTORY_SEPARATOR, strlen($realRoot . DIRECTORY_SEPARATOR)) === 0) {
            $decoded = json_decode((string) file_get_contents($realKey), true);
            if (is_array($decoded)) $answerKey = $decoded;
        }
    }
    $keyMap = [];
    foreach (($answerKey['answers'] ?? []) as $answer) {
        if (!is_array($answer)) continue;
        $questionId = (string) ($answer['question_id'] ?? '');
        if ($questionId !== '') $keyMap[$questionId] = $answer;
    }
    return ['package' => $package, 'item' => $item, 'assessment' => $assessment, 'key_map' => $keyMap];
}

function external_assessment_question_id(array $question): string
{
    return (string) ($question['question_id'] ?? $question['id'] ?? '');
}

function external_assessment_question_type(array $question): string
{
    $type = strtolower((string) ($question['question_type'] ?? $question['type'] ?? ''));
    if (in_array($type, ['multi_select', 'multiple_select', 'multi_choice', 'multiple_choice'], true)) return 'multiple_choice';
    if (in_array($type, ['single_choice', 'single_select', 'mcq'], true)) return 'single_choice';
    return !empty($question['options']) && is_array($question['options']) ? 'single_choice' : 'long_answer';
}

function external_assessment_safe_questions(array $assessment): array
{
    $questions = [];
    foreach ($assessment['questions'] ?? [] as $question) {
        if (!is_array($question)) continue;
        $questionId = external_assessment_question_id($question);
        if ($questionId === '') continue;
        $options = [];
        foreach (($question['options'] ?? []) as $option) {
            if (!is_array($option)) continue;
            $optionId = (string) ($option['option_id'] ?? $option['id'] ?? '');
            if ($optionId === '') continue;
            $options[] = ['option_id' => $optionId, 'text' => (string) ($option['text'] ?? '')];
        }
        $questions[] = [
            'question_id' => $questionId,
            'question_text' => (string) ($question['question_text'] ?? $question['prompt'] ?? ''),
            'type' => external_assessment_question_type($question),
            'options' => $options,
            'points' => max(0.01, min(1000, (float) ($question['points'] ?? 1))),
        ];
    }
    return $questions;
}

function external_assessment_assert_unlocked(PDO $pdo, int $userId, int $projectId, array $item, int $packageId): void
{
    if ($item['module_key'] === null) return;
    $setting = $pdo->prepare('SELECT learning_sequential_lock FROM project_catalogue WHERE id = :id');
    $setting->execute(['id' => $projectId]);
    if (!(bool) $setting->fetchColumn()) return;
    $blocked = $pdo->prepare(
        "SELECT COUNT(*) FROM learning_package_items earlier
         LEFT JOIN external_student_item_progress p
           ON p.user_id = :user_id AND p.project_id = :project_id AND p.stable_key = earlier.stable_key
         WHERE earlier.package_id = :package_id AND earlier.module_key <> :module_key
           AND earlier.sort_order < :sort_order
           AND earlier.is_available = 1 AND earlier.is_protected = 0
           AND earlier.item_kind IN ('lesson','assignment','assessment')
           AND COALESCE(p.status, 'not_started') <> 'completed'"
    );
    $blocked->execute([
        'user_id' => $userId, 'project_id' => $projectId, 'package_id' => $packageId,
        'module_key' => $item['module_key'], 'sort_order' => (int) $item['sort_order'],
    ]);
    if ((int) $blocked->fetchColumn() > 0) {
        external_learning_json(423, ['success' => false, 'code' => 'item_locked', 'message' => 'Complete the previous module to unlock this assessment.']);
    }
}

function external_assessment_load_attempt(PDO $pdo, int $attemptId, int $userId, int $projectId, bool $forUpdate = false): array|false
{
    $stmt = $pdo->prepare(
        'SELECT a.*, s.stable_key, s.show_score_on_submit, s.max_attempts, s.max_violations, s.duration_minutes,
                s.deadline_at, s.status AS assessment_status
         FROM external_assessment_attempts a
         INNER JOIN external_assessment_settings s ON s.id = a.setting_id
         WHERE a.id = :attempt_id AND a.user_id = :user_id AND a.project_id = :project_id'
        // MariaDB requires LIMIT before FOR UPDATE. Keeping this clause order
        // correct is essential because answer saves and final submission lock this row.
        . ' LIMIT 1' . ($forUpdate ? ' FOR UPDATE' : '')
    );
    $stmt->execute(['attempt_id' => $attemptId, 'user_id' => $userId, 'project_id' => $projectId]);
    return $stmt->fetch(PDO::FETCH_ASSOC) ?: false;
}

function external_assessment_grade(PDO $pdo, array $attempt): array
{
    try {
        $content = external_assessment_load_package($pdo, (int) $attempt['project_id'], (string) $attempt['stable_key']);
    } catch (Throwable) {
        return ['score' => null, 'review_required' => true, 'auto_graded' => false];
    }
    $questions = external_assessment_safe_questions($content['assessment']);
    $answerStmt = $pdo->prepare('SELECT question_id, answer_json FROM external_assessment_answers WHERE attempt_id = :attempt_id');
    $answerStmt->execute(['attempt_id' => (int) $attempt['id']]);
    $submitted = [];
    foreach ($answerStmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $submitted[(string) $row['question_id']] = json_decode((string) $row['answer_json'], true);
    }

    if (!$questions) return ['score' => null, 'review_required' => true, 'auto_graded' => false];
    $earned = 0.0; $possible = 0.0; $fullyObjective = true;
    foreach ($questions as $question) {
        $qid = $question['question_id'];
        $key = $content['key_map'][$qid] ?? null;
        if (!is_array($key)) { $fullyObjective = false; continue; }
        $weight = (float) $question['points'];
        $possible += $weight;
        $studentAnswer = $submitted[$qid] ?? null;
        $correctSingle = $key['correct_option_id'] ?? $key['correct_answer'] ?? null;
        $correctMultiple = $key['correct_option_ids'] ?? null;
        $correct = false;
        if (is_array($correctMultiple)) {
            $actual = is_array($studentAnswer) ? array_map('strval', $studentAnswer) : [];
            $expected = array_map('strval', $correctMultiple);
            sort($actual, SORT_STRING); sort($expected, SORT_STRING);
            $correct = $actual === $expected;
        } elseif (is_scalar($correctSingle)) {
            $correct = is_scalar($studentAnswer) && hash_equals((string) $correctSingle, (string) $studentAnswer);
        } else {
            $fullyObjective = false;
        }
        if ($correct) $earned += $weight;
    }
    if (!$fullyObjective || $possible <= 0) return ['score' => null, 'review_required' => true, 'auto_graded' => false];
    return ['score' => round(($earned / $possible) * 100, 2), 'review_required' => false, 'auto_graded' => true];
}

/** Return question-level feedback only for a closed, fully objective attempt. */
function external_assessment_student_review(PDO $pdo, array $attempt): ?array
{
    if ((string) ($attempt['status'] ?? '') === 'in_progress' || ($attempt['score'] ?? null) === null) return null;
    try {
        $content = external_assessment_load_package($pdo, (int) $attempt['project_id'], (string) $attempt['stable_key']);
    } catch (Throwable) {
        return null;
    }
    $questions = external_assessment_safe_questions($content['assessment']);
    if (!$questions) return null;
    $answerStmt = $pdo->prepare('SELECT question_id, answer_json FROM external_assessment_answers WHERE attempt_id = :attempt_id');
    $answerStmt->execute(['attempt_id' => (int) $attempt['id']]);
    $submitted = [];
    foreach ($answerStmt->fetchAll(PDO::FETCH_ASSOC) as $row) $submitted[(string) $row['question_id']] = json_decode((string) $row['answer_json'], true);
    $review = []; $correctCount = 0; $wrongCount = 0;
    foreach ($questions as $question) {
        $qid = $question['question_id'];
        $key = $content['key_map'][$qid] ?? null;
        if (!is_array($key)) return null;
        $single = $key['correct_option_id'] ?? $key['correct_answer'] ?? null;
        $multiple = $key['correct_option_ids'] ?? null;
        if (is_array($multiple)) $correctIds = array_map('strval', $multiple);
        elseif (is_scalar($single)) $correctIds = [(string) $single];
        else return null;
        $correctIds = array_values(array_unique($correctIds));
        $studentAnswer = $submitted[$qid] ?? null;
        $selectedIds = is_array($studentAnswer) ? array_map('strval', $studentAnswer) : (is_scalar($studentAnswer) && (string) $studentAnswer !== '' ? [(string) $studentAnswer] : []);
        $actual = $selectedIds; $expected = $correctIds; sort($actual, SORT_STRING); sort($expected, SORT_STRING);
        $isCorrect = $actual === $expected;
        if ($isCorrect) $correctCount++; else $wrongCount++;
        $optionText = [];
        foreach ($question['options'] as $option) $optionText[(string) $option['option_id']] = (string) $option['text'];
        $review[] = [
            'question_id' => $qid, 'question_text' => $question['question_text'], 'is_correct' => $isCorrect,
            'selected_answers' => array_values(array_map(static fn($id) => $optionText[$id] ?? $id, $selectedIds)),
        ];
    }
    return ['score' => $attempt['score'] === null ? null : (float) $attempt['score'], 'correct_count' => $correctCount, 'wrong_count' => $wrongCount, 'questions' => $review];
}

function external_assessment_student_progress(PDO $pdo, int $settingId, int $userId, int $maxAttempts): array
{
    $stmt = $pdo->prepare("SELECT COUNT(*) AS attempts_used, SUM(CASE WHEN score > 50 THEN 1 ELSE 0 END) AS passing_attempts, COUNT(score) AS graded_attempts, MAX(score) AS best_score FROM external_assessment_attempts WHERE setting_id=:setting AND user_id=:user AND status NOT IN ('in_progress','closed')");
    $stmt->execute(['setting' => $settingId, 'user' => $userId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];
    $used = (int) ($row['attempts_used'] ?? 0); $graded = (int) ($row['graded_attempts'] ?? 0);
    $passed = (int) ($row['passing_attempts'] ?? 0) > 0;
    $failed = !$passed && $used >= $maxAttempts && $graded >= $maxAttempts;
    return ['attempts_used' => $used, 'max_attempts' => $maxAttempts, 'passed' => $passed, 'failed' => $failed, 'retry_available' => !$passed && !$failed && $used < $maxAttempts, 'best_score' => $row['best_score'] !== null ? (float) $row['best_score'] : null, 'status' => $passed ? 'passed' : ($failed ? 'failed' : 'in_progress')];
}

function external_assessment_record_progress(PDO $pdo, int $userId, int $projectId, string $stableKey, array $progress): void
{
    if (empty($progress['passed']) && empty($progress['failed'])) return;
    $stmt = $pdo->prepare("INSERT INTO external_student_item_progress(user_id,project_id,stable_key,status,completed_at,last_opened_at) VALUES(:user,:project,:key,'completed',UTC_TIMESTAMP(),UTC_TIMESTAMP()) ON DUPLICATE KEY UPDATE status='completed',completed_at=COALESCE(completed_at,UTC_TIMESTAMP()),last_opened_at=UTC_TIMESTAMP()");
    $stmt->execute(['user' => $userId, 'project' => $projectId, 'key' => $stableKey]);
}

/** Caller holds the attempt row lock or runs inside its own transaction. */
function external_assessment_finalize(PDO $pdo, array $attempt, string $reason): array
{
    if ((string) $attempt['status'] !== 'in_progress') {
        return ['status' => (string) $attempt['status'], 'score' => $attempt['score'] === null ? null : (float) $attempt['score'], 'review_required' => (string) $attempt['status'] === 'under_review'];
    }
    $grade = external_assessment_grade($pdo, $attempt);
    $status = match ($reason) {
        'timeout' => 'auto_submitted_timeout',
        'violations' => 'auto_submitted_violations',
        default => $grade['review_required'] ? 'under_review' : 'submitted',
    };
    $storedScore = $grade['auto_graded'] ? $grade['score'] : null;
    $stmt = $pdo->prepare(
        'UPDATE external_assessment_attempts
         SET status = :status, submission_reason = :reason, score = :score, submitted_at = UTC_TIMESTAMP()
         WHERE id = :id AND status = \'in_progress\''
    );
    $stmt->execute(['status' => $status, 'reason' => $reason, 'score' => $storedScore, 'id' => (int) $attempt['id']]);
    return ['status' => $status, 'score' => $storedScore, 'review_required' => $grade['review_required'], 'auto_graded' => $grade['auto_graded']];
}

function external_assessment_active_answers(PDO $pdo, int $attemptId): array
{
    $stmt = $pdo->prepare('SELECT question_id, answer_json, flagged FROM external_assessment_answers WHERE attempt_id = :attempt_id');
    $stmt->execute(['attempt_id' => $attemptId]);
    $answers = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $answers[(string) $row['question_id']] = [
            'answer' => json_decode((string) $row['answer_json'], true),
            'flagged' => (bool) $row['flagged'],
        ];
    }
    return $answers;
}

function external_assessment_json_body(int $limit = 24000): array
{
    $raw = (string) file_get_contents('php://input');
    if (strlen($raw) > $limit) external_learning_json(413, ['success' => false, 'message' => 'Assessment request is too large.']);
    $body = json_decode($raw, true);
    if (!is_array($body)) external_learning_json(400, ['success' => false, 'message' => 'A valid JSON body is required.']);
    return $body;
}
