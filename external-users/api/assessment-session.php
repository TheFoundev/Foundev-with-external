<?php
declare(strict_types=1);

require_once __DIR__ . '/_learning-common.php';
require_once __DIR__ . '/../../backend/lib/learning-package.php';
require_once __DIR__ . '/../../backend/lib/external-assessment.php';
require_once __DIR__ . '/../../backend/lib/external-learning-certificate.php';

function eas_response(int $status, array $payload): never { external_learning_json($status, $payload); }
function eas_now(PDO $pdo): DateTimeImmutable
{
    return new DateTimeImmutable((string) $pdo->query('SELECT UTC_TIMESTAMP()')->fetchColumn(), new DateTimeZone('UTC'));
}
function eas_attempt_payload(PDO $pdo, array $attempt, int $userId, int $projectId, string $itemKey, array $packageData): array
{
    return [
        'attempt' => [
            'id' => (int) $attempt['id'], 'status' => (string) $attempt['status'],
            'started_at' => (string) $attempt['started_at'], 'ends_at' => (string) $attempt['ends_at'],
            'violation_count' => (int) ($attempt['violation_count'] ?? 0), 'max_violations' => (int) ($attempt['max_violations'] ?? 3),
            'answers' => external_assessment_active_answers($pdo, (int) $attempt['id']),
        ],
        'questions' => external_assessment_safe_questions($packageData['assessment']),
        'server_time' => eas_now($pdo)->format('Y-m-d\TH:i:s\Z'),
    ];
}

try {
    $method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
    $user = external_learning_user($pdo);
    $projectId = filter_var($_GET['project'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    $itemKey = trim((string) ($_GET['item'] ?? ''));
    if (!$projectId || $itemKey === '' || strlen($itemKey) > 500) eas_response(422, ['success' => false, 'message' => 'A valid assessment item is required.']);
    external_assessment_require_project_access($pdo, (int) $user['id'], (int) $projectId);
    $packageData = external_assessment_load_package($pdo, (int) $projectId, $itemKey);
    $item = $packageData['item'];
    external_assessment_assert_unlocked($pdo, (int) $user['id'], (int) $projectId, $item, (int) $packageData['package']['id']);
    $settingsStmt = $pdo->prepare('SELECT * FROM external_assessment_settings WHERE project_id = :project AND stable_key = :item LIMIT 1');
    $settingsStmt->execute(['project' => (int) $projectId, 'item' => $itemKey]);
    $settings = $settingsStmt->fetch(PDO::FETCH_ASSOC) ?: null;

    if ($method === 'GET') {
        if (!$settings) {
            eas_response(200, [
                'success' => true, 'configured' => false, 'assessment' => ['title' => (string) $item['display_title'], 'question_count' => count($packageData['assessment']['questions'])],
                'message' => 'Assessment settings are not configured yet.',
            ]);
        }
        $attemptStmt = $pdo->prepare(
            'SELECT * FROM external_assessment_attempts
             WHERE setting_id = :setting AND user_id = :user AND status = \'in_progress\'
             ORDER BY started_at DESC LIMIT 1'
        );
        $attemptStmt->execute(['setting' => (int) $settings['id'], 'user' => (int) $user['id']]);
        $active = $attemptStmt->fetch(PDO::FETCH_ASSOC) ?: null;
        if ($active && new DateTimeImmutable((string) $active['ends_at'], new DateTimeZone('UTC')) <= eas_now($pdo)) {
            $pdo->beginTransaction();
            $locked = external_assessment_load_attempt($pdo, (int) $active['id'], (int) $user['id'], (int) $projectId, true);
            if ($locked && $locked['status'] === 'in_progress') {
                external_assessment_finalize($pdo, $locked, 'timeout');
                $assessmentProgress = external_assessment_student_progress($pdo, (int) $settings['id'], (int) $user['id'], (int) $settings['max_attempts']);
                external_assessment_record_progress($pdo, (int) $user['id'], (int) $projectId, $itemKey, $assessmentProgress);
                external_learning_try_issue_certificate($pdo, (int) $user['id'], (int) $projectId);
            }
            $pdo->commit();
            $active['status'] = 'auto_submitted_timeout';
            $active['submitted_at'] = eas_now($pdo)->format('Y-m-d H:i:s');
        }
        $terminal = null;
        if (!$active || $active['status'] !== 'in_progress') {
            $terminalStmt = $pdo->prepare("SELECT id FROM external_assessment_attempts WHERE setting_id = :setting AND user_id = :user AND status NOT IN ('in_progress','closed') ORDER BY submitted_at DESC, id DESC LIMIT 1");
            $terminalStmt->execute(['setting' => (int) $settings['id'], 'user' => (int) $user['id']]);
            $terminalId = (int) ($terminalStmt->fetchColumn() ?: 0);
            if ($terminalId) {
                $terminal = external_assessment_load_attempt($pdo, $terminalId, (int) $user['id'], (int) $projectId);
            }
        }
        $countStmt = $pdo->prepare("SELECT COUNT(*) FROM external_assessment_attempts WHERE setting_id = :setting AND user_id = :user AND status <> 'closed'");
        $countStmt->execute(['setting' => (int) $settings['id'], 'user' => (int) $user['id']]);
        $attemptsUsed = (int) $countStmt->fetchColumn();
        $now = eas_now($pdo);
        $availableFrom = !empty($settings['available_from']) ? new DateTimeImmutable((string) $settings['available_from'], new DateTimeZone('UTC')) : null;
        $deadline = !empty($settings['deadline_at']) ? new DateTimeImmutable((string) $settings['deadline_at'], new DateTimeZone('UTC')) : null;
        $assessmentProgress = $settings ? external_assessment_student_progress($pdo, (int) $settings['id'], (int) $user['id'], (int) $settings['max_attempts']) : ['attempts_used' => 0, 'max_attempts' => 0, 'passed' => false, 'failed' => false, 'retry_available' => false, 'status' => 'not_configured'];
        $certificate = external_learning_try_issue_certificate($pdo, (int) $user['id'], (int) $projectId);
        $canStart = in_array((string) $settings['status'], ['active', 'in_progress'], true)
            && (int) ($settings['duration_minutes'] ?? 0) > 0
            && (!$availableFrom || $availableFrom <= $now)
            && (!$deadline || $deadline > $now)
            && $assessmentProgress['attempts_used'] < (int) $settings['max_attempts']
            && empty($assessmentProgress['passed']) && empty($assessmentProgress['failed']);
        $response = [
            'success' => true, 'configured' => true, 'can_start' => $canStart,
            'assessment' => [
                'title' => (string) ($packageData['assessment']['title'] ?? $item['display_title']),
                'instructions' => (string) ($packageData['assessment']['instructions'] ?? ''),
                'question_count' => count($packageData['assessment']['questions']),
                'duration_minutes' => (int) $settings['duration_minutes'],
                'max_attempts' => (int) $settings['max_attempts'], 'max_violations' => (int) $settings['max_violations'],
                'attempts_used' => $attemptsUsed,
                'available_from' => $settings['available_from'], 'deadline_at' => $settings['deadline_at'],
                'status' => (string) $settings['status'], 'resume_violation' => (bool) $settings['log_resume_as_violation'],
            ],
            'active_attempt' => $active && $active['status'] === 'in_progress' ? [
                'id' => (int) $active['id'], 'ends_at' => (string) $active['ends_at'], 'started_at' => (string) $active['started_at'],
                'violation_count' => (int) $active['violation_count'],
            ] : null,
            'attempt_progress' => $assessmentProgress,
            'candidate' => ['name' => (string) ($user['full_name'] ?? ''), 'email' => (string) ($user['email'] ?? '')],
            'terminal_attempt' => $terminal ? [
                'id' => (int) $terminal['id'], 'status' => (string) $terminal['status'],
                'score' => $terminal['score'] === null ? null : (float) $terminal['score'],
                'submission_reason' => $terminal['submission_reason'] ?? null,
                'review' => external_assessment_student_review($pdo, $terminal),
                'attempt_progress' => $assessmentProgress,
                'certificate' => $certificate ?: null,
            ] : null,
            'server_time' => $now->format('Y-m-d\TH:i:s\Z'),
        ];
        eas_response(200, $response);
    }

    if ($method !== 'POST') { header('Allow: GET, POST'); eas_response(405, ['success' => false, 'message' => 'Method not allowed.']); }
    external_learning_require_same_origin();
    external_assessment_rate_limit('start', 8, 60);
    $body = external_assessment_json_body(4000);
    if (($body['action'] ?? '') !== 'start') eas_response(422, ['success' => false, 'message' => 'Unsupported assessment action.']);
    if (!$settings || (int) ($settings['duration_minutes'] ?? 0) < 1) eas_response(409, ['success' => false, 'code' => 'not_configured', 'message' => 'This assessment is not configured by staff yet.']);

    $pdo->beginTransaction();
    $lockSettings = $pdo->prepare('SELECT * FROM external_assessment_settings WHERE id = :id FOR UPDATE');
    $lockSettings->execute(['id' => (int) $settings['id']]);
    $settings = $lockSettings->fetch(PDO::FETCH_ASSOC);
    if (!$settings) { $pdo->rollBack(); eas_response(404, ['success' => false, 'message' => 'Assessment settings not found.']); }
    $now = eas_now($pdo);
    $activeStmt = $pdo->prepare(
        'SELECT * FROM external_assessment_attempts
         WHERE setting_id = :setting AND user_id = :user AND status = \'in_progress\'
         ORDER BY started_at DESC LIMIT 1 FOR UPDATE'
    );
    $activeStmt->execute(['setting' => (int) $settings['id'], 'user' => (int) $user['id']]);
    $attempt = $activeStmt->fetch(PDO::FETCH_ASSOC) ?: null;
    if ($attempt && new DateTimeImmutable((string) $attempt['ends_at'], new DateTimeZone('UTC')) <= $now) {
        $attempt['max_violations'] = (int) $settings['max_violations'];
        $result = external_assessment_finalize($pdo, $attempt, 'timeout');
        $pdo->commit();
        eas_response(200, ['success' => true, 'terminal' => true, 'result' => $result, 'message' => 'This assessment attempt has ended.']);
    }
    if (!$attempt) {
        if (!in_array((string) $settings['status'], ['active', 'in_progress'], true)) {
            $pdo->rollBack(); eas_response(409, ['success' => false, 'code' => 'not_active', 'message' => 'This assessment is not open yet.']);
        }
        if ((int) $settings['duration_minutes'] < 1) { $pdo->rollBack(); eas_response(409, ['success' => false, 'code' => 'not_configured', 'message' => 'A duration is required before an assessment can start.']); }
        $progress = external_assessment_student_progress($pdo, (int) $settings['id'], (int) $user['id'], (int) $settings['max_attempts']);
        if (!empty($progress['passed']) || !empty($progress['failed'])) {
            $pdo->rollBack(); eas_response(409, ['success' => false, 'code' => 'assessment_complete', 'message' => 'This assessment is complete.']);
        }
        $availableFrom = !empty($settings['available_from']) ? new DateTimeImmutable((string) $settings['available_from'], new DateTimeZone('UTC')) : null;
        $deadline = !empty($settings['deadline_at']) ? new DateTimeImmutable((string) $settings['deadline_at'], new DateTimeZone('UTC')) : null;
        if (($availableFrom && $availableFrom > $now) || ($deadline && $deadline <= $now)) {
            $pdo->rollBack(); eas_response(409, ['success' => false, 'code' => 'outside_window', 'message' => 'This assessment is outside its available time window.']);
        }
        $count = $pdo->prepare("SELECT COUNT(*) FROM external_assessment_attempts WHERE setting_id = :setting AND user_id = :user AND status <> 'closed'");
        $count->execute(['setting' => (int) $settings['id'], 'user' => (int) $user['id']]);
        if ((int) $count->fetchColumn() >= (int) $settings['max_attempts']) {
            $pdo->rollBack(); eas_response(409, ['success' => false, 'code' => 'attempts_exhausted', 'message' => 'You have used all attempts allowed for this assessment.']);
        }
        $endsAt = $now->modify('+' . (int) $settings['duration_minutes'] . ' minutes');
        if ($deadline && $deadline < $endsAt) $endsAt = $deadline;
        $insert = $pdo->prepare(
            "INSERT INTO external_assessment_attempts(setting_id,user_id,project_id,started_at,ends_at,status)
             VALUES(:setting,:user,:project,:started,:ends_at,'in_progress')"
        );
        try {
            $insert->execute([
                'setting' => (int) $settings['id'], 'user' => (int) $user['id'], 'project' => (int) $projectId,
                'started' => $now->format('Y-m-d H:i:s'), 'ends_at' => $endsAt->format('Y-m-d H:i:s'),
            ]);
            $attemptId = (int) $pdo->lastInsertId();
        } catch (PDOException $error) {
            $pdo->rollBack();
            if ((string) $error->getCode() !== '23000') throw $error;
            $retry = $pdo->prepare("SELECT * FROM external_assessment_attempts WHERE setting_id=:setting AND user_id=:user AND status='in_progress' ORDER BY id DESC LIMIT 1");
            $retry->execute(['setting' => (int) $settings['id'], 'user' => (int) $user['id']]);
            $attempt = $retry->fetch(PDO::FETCH_ASSOC);
            if (!$attempt) throw $error;
            $attempt['max_violations'] = (int) $settings['max_violations'];
            eas_response(200, ['success' => true] + eas_attempt_payload($pdo, $attempt, (int) $user['id'], (int) $projectId, $itemKey, $packageData));
        }
        $attemptStmt = $pdo->prepare('SELECT * FROM external_assessment_attempts WHERE id = :id');
        $attemptStmt->execute(['id' => $attemptId]);
        $attempt = $attemptStmt->fetch(PDO::FETCH_ASSOC);
    } else {
        // An active attempt is returned idempotently so refresh/reopen resumes it.
        $attempt['max_violations'] = (int) $settings['max_violations'];
    }
    $pdo->commit();
    eas_response(200, ['success' => true] + eas_attempt_payload($pdo, $attempt, (int) $user['id'], (int) $projectId, $itemKey, $packageData));
} catch (Throwable $error) {
    if (isset($pdo) && $pdo->inTransaction()) $pdo->rollBack();
    error_log('[Foundev assessment session] ' . get_class($error) . ': ' . $error->getMessage());
    eas_response(500, ['success' => false, 'message' => 'Unable to open this assessment session.']);
}
