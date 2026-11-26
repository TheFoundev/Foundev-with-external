<?php
declare(strict_types=1);

ini_set('display_errors', '0');
ini_set('log_errors', '1');
error_reporting(E_ALL);

require_once __DIR__ . '/project-catalogue-helper.php';
require_once __DIR__ . '/../../lib/learning-package.php';
require_once __DIR__ . '/../../lib/external-assessment.php';
require_once __DIR__ . '/../../../external-users/api/_learning-common.php';
require_once __DIR__ . '/../../lib/external-learning-certificate.php';

function la_reply(int $status, array $body): never { catalogue_response($body, $status); exit; }
function la_parse_datetime(mixed $value): ?string
{
    if ($value === null || trim((string) $value) === '') return null;
    try {
        $date = new DateTimeImmutable((string) $value, new DateTimeZone('UTC'));
        return $date->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    } catch (Throwable) { return null; }
}
function la_latest_assessment(PDO $pdo, int $projectId, string $itemKey): array|false
{
    $stmt = $pdo->prepare(
        "SELECT i.stable_key, i.display_title, i.module_title, p.id AS package_id
         FROM learning_package_items i
         INNER JOIN learning_content_packages p ON p.id = i.package_id AND p.status = 'published'
         WHERE p.catalogue_project_id = :project AND i.stable_key = :key
           AND i.item_kind = 'assessment' AND i.is_available = 1 AND i.is_protected = 0
           AND p.id = (SELECT newest.id FROM learning_content_packages newest
                       WHERE newest.catalogue_project_id = p.catalogue_project_id AND newest.status='published'
                       ORDER BY newest.version_number DESC,newest.id DESC LIMIT 1)
         LIMIT 1"
    );
    $stmt->execute(['project' => $projectId, 'key' => $itemKey]);
    return $stmt->fetch(PDO::FETCH_ASSOC) ?: false;
}

try {
    if (!isset($pdo) || !($pdo instanceof PDO)) la_reply(500, ['success' => false, 'message' => 'Database connection is unavailable.']);
    $admin = catalogue_require_admin($pdo);
    $method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
    $action = (string) ($_GET['action'] ?? 'list');

    if ($method === 'GET' && $action === 'list') {
        $rows = $pdo->query(
            "SELECT pc.id AS project_id, pc.title AS project_title, i.stable_key, i.display_title,
                    i.module_title, i.sort_order, p.id AS package_id,
                    s.id AS setting_id, s.status, s.duration_minutes, s.available_from, s.deadline_at,
                    s.max_attempts, s.max_violations, s.show_score_on_submit, s.log_resume_as_violation,
                    (SELECT COUNT(*) FROM external_assessment_attempts a WHERE a.setting_id=s.id AND a.status <> 'closed') AS attempts_count,
                    (SELECT COUNT(*) FROM external_assessment_attempts a WHERE a.setting_id=s.id AND a.status='under_review') AS review_count
             FROM learning_content_packages p
             INNER JOIN project_catalogue pc ON pc.id=p.catalogue_project_id
             INNER JOIN learning_package_items i ON i.package_id=p.id AND i.item_kind='assessment' AND i.is_available=1 AND i.is_protected=0
             LEFT JOIN external_assessment_settings s ON s.project_id=pc.id AND s.stable_key=i.stable_key
             WHERE p.status='published'
               AND p.id=(SELECT newest.id FROM learning_content_packages newest WHERE newest.catalogue_project_id=pc.id AND newest.status='published' ORDER BY newest.version_number DESC,newest.id DESC LIMIT 1)
             ORDER BY pc.title, i.sort_order"
        )->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as &$row) {
            $row['project_id'] = (int) $row['project_id']; $row['package_id'] = (int) $row['package_id'];
            $row['setting_id'] = $row['setting_id'] !== null ? (int) $row['setting_id'] : null;
            $row['duration_minutes'] = $row['duration_minutes'] !== null ? (int) $row['duration_minutes'] : null;
            $row['max_attempts'] = $row['max_attempts'] !== null ? (int) $row['max_attempts'] : 3;
            $row['max_violations'] = $row['max_violations'] !== null ? (int) $row['max_violations'] : 3;
            $row['attempts_count'] = (int) $row['attempts_count']; $row['review_count'] = (int) $row['review_count'];
            $row['show_score_on_submit'] = (bool) $row['show_score_on_submit'];
            $row['log_resume_as_violation'] = (bool) $row['log_resume_as_violation'];
            $content = external_assessment_load_package($pdo, (int) $row['project_id'], (string) $row['stable_key']);
            $row['question_count'] = count($content['assessment']['questions'] ?? []);
            unset($row['package_id']);
        }
        unset($row);
        la_reply(200, ['success' => true, 'assessments' => $rows]);
    }

    if ($method === 'GET' && $action === 'attempts') {
        $settingId = filter_var($_GET['setting_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if (!$settingId) la_reply(422, ['success' => false, 'message' => 'A valid assessment setting is required.']);
        $stmt = $pdo->prepare(
            'SELECT a.id, a.user_id, u.full_name, u.email, a.started_at, a.ends_at, a.submitted_at,
                    a.status, a.submission_reason, a.score, a.violation_count, a.review_notes,
                    (SELECT COUNT(*) FROM external_assessment_violations v WHERE v.attempt_id=a.id AND v.violation_type <> \'technical_problem\') AS logged_violations,
                    (SELECT COUNT(*) FROM external_assessment_answers aa WHERE aa.attempt_id=a.id AND aa.answer_json <> \'null\' AND aa.answer_json <> \'""\') AS saved_answers
             FROM external_assessment_attempts a INNER JOIN users u ON u.id=a.user_id
             WHERE a.setting_id=:setting ORDER BY a.started_at DESC LIMIT 200'
        );
        $stmt->execute(['setting' => (int) $settingId]);
        $attempts = $stmt->fetchAll(PDO::FETCH_ASSOC);
        foreach ($attempts as &$attempt) { $attempt['id']=(int)$attempt['id']; $attempt['violation_count']=(int)$attempt['violation_count']; $attempt['logged_violations']=(int)$attempt['logged_violations']; $attempt['saved_answers']=(int)$attempt['saved_answers']; $attempt['score']=$attempt['score']===null?null:(float)$attempt['score']; }
        unset($attempt);
        la_reply(200, ['success' => true, 'attempts' => $attempts]);
    }

    if ($method === 'GET' && $action === 'attempt-detail') {
        $attemptId = filter_var($_GET['attempt_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if (!$attemptId) la_reply(422, ['success' => false, 'message' => 'A valid attempt is required.']);
        $stmt = $pdo->prepare('SELECT a.*, u.full_name, u.email, s.stable_key, s.show_score_on_submit FROM external_assessment_attempts a INNER JOIN users u ON u.id=a.user_id INNER JOIN external_assessment_settings s ON s.id=a.setting_id WHERE a.id=:id LIMIT 1');
        $stmt->execute(['id' => $attemptId]); $attempt = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$attempt) la_reply(404, ['success' => false, 'message' => 'Attempt not found.']);
        $content = external_assessment_load_package($pdo, (int) $attempt['project_id'], (string) $attempt['stable_key']);
        $answers = external_assessment_active_answers($pdo, (int) $attemptId);
        $violations = $pdo->prepare('SELECT violation_type,details,occurred_at FROM external_assessment_violations WHERE attempt_id=:id ORDER BY occurred_at');
        $violations->execute(['id' => $attemptId]);
        $key = [];
        foreach ($content['key_map'] as $questionId => $entry) {
            $key[$questionId] = [
                'correct_option_id' => $entry['correct_option_id'] ?? null,
                'correct_option_ids' => $entry['correct_option_ids'] ?? null,
                'explanation' => $entry['explanation'] ?? null,
            ];
        }
        unset($attempt['active_slot']);
        la_reply(200, ['success' => true, 'attempt' => $attempt, 'questions' => external_assessment_safe_questions($content['assessment']), 'answers' => $answers, 'answer_key' => $key, 'violations' => $violations->fetchAll(PDO::FETCH_ASSOC)]);
    }

    if ($method !== 'POST') { header('Allow: GET, POST'); la_reply(405, ['success' => false, 'message' => 'Method not allowed.']); }
    $origin = (string) ($_SERVER['HTTP_ORIGIN'] ?? '');
    if ($origin !== '') {
        $expected = ((isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http') . '://' . (string) ($_SERVER['HTTP_HOST'] ?? '');
        if (!hash_equals($expected, $origin)) la_reply(403, ['success' => false, 'message' => 'Cross-origin request denied.']);
    }
    $body = json_decode((string) file_get_contents('php://input'), true);
    if (!is_array($body)) la_reply(400, ['success' => false, 'message' => 'A valid JSON request is required.']);

    if ($action === 'save-settings') {
        $projectId = filter_var($body['project_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $itemKey = trim((string) ($body['item_key'] ?? ''));
        $durationRaw = $body['duration_minutes'] ?? null;
        $duration = $durationRaw === null || $durationRaw === '' ? null : filter_var($durationRaw, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 480]]);
        $maxAttempts = filter_var($body['max_attempts'] ?? 3, FILTER_VALIDATE_INT, ['options' => ['min_range' => 3, 'max_range' => 3]]);
        $maxViolations = filter_var($body['max_violations'] ?? 3, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 20]]);
        $status = (string) ($body['status'] ?? 'draft');
        if (!$projectId || $itemKey === '' || strlen($itemKey) > 500 || $duration === false || $maxAttempts === false || $maxViolations === false || !in_array($status, ['draft','upcoming','active','in_progress','submitted','under_review','completed','cancelled'], true)) {
            la_reply(422, ['success' => false, 'message' => 'Assessment settings are invalid. Choose a duration from 1 to 480 minutes and valid attempt limits.']);
        }
        $assessment = la_latest_assessment($pdo, (int) $projectId, $itemKey);
        if (!$assessment) la_reply(404, ['success' => false, 'message' => 'This assessment is not in the latest published package.']);
        if (in_array($status, ['active','in_progress'], true) && !$duration) la_reply(422, ['success' => false, 'message' => 'A duration is required before an assessment can go live.']);
        $availableFrom = la_parse_datetime($body['available_from'] ?? null);
        $deadline = la_parse_datetime($body['deadline_at'] ?? null);
        if (($body['available_from'] ?? '') !== '' && $availableFrom === null) la_reply(422, ['success' => false, 'message' => 'The available-from date is invalid.']);
        if (($body['deadline_at'] ?? '') !== '' && $deadline === null) la_reply(422, ['success' => false, 'message' => 'The deadline is invalid.']);
        if ($availableFrom && $deadline && $deadline <= $availableFrom) la_reply(422, ['success' => false, 'message' => 'The deadline must be later than the available-from date.']);
        $save = $pdo->prepare(
            'INSERT INTO external_assessment_settings(project_id,stable_key,status,duration_minutes,available_from,deadline_at,max_attempts,max_violations,show_score_on_submit,log_resume_as_violation)
             VALUES(:project,:key,:status,:duration,:available,:deadline,:attempts,:violations,:score,:resume)
             ON DUPLICATE KEY UPDATE status=VALUES(status),duration_minutes=VALUES(duration_minutes),available_from=VALUES(available_from),deadline_at=VALUES(deadline_at),max_attempts=VALUES(max_attempts),max_violations=VALUES(max_violations),show_score_on_submit=VALUES(show_score_on_submit),log_resume_as_violation=VALUES(log_resume_as_violation)'
        );
        $save->execute(['project'=>(int)$projectId,'key'=>$itemKey,'status'=>$status,'duration'=>$duration === null ? null : (int)$duration,'available'=>$availableFrom,'deadline'=>$deadline,'attempts'=>(int)$maxAttempts,'violations'=>(int)$maxViolations,'score'=>1,'resume'=>!empty($body['log_resume_as_violation'])?1:0]);
        la_reply(200, ['success' => true, 'message' => 'Assessment settings saved.']);
    }

    if ($action === 'grade') {
        $attemptId = filter_var($body['attempt_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $score = filter_var($body['score'] ?? null, FILTER_VALIDATE_FLOAT);
        $notes = trim((string) ($body['review_notes'] ?? ''));
        if (!$attemptId || $score === false || $score < 0 || $score > 100 || strlen($notes) > 5000) la_reply(422, ['success' => false, 'message' => 'Enter a score from 0 to 100 and review notes under 5,000 characters.']);
        $grade = $pdo->prepare("UPDATE external_assessment_attempts SET score=:score,status='completed',review_notes=:notes,reviewed_by_admin_id=:admin,reviewed_at=UTC_TIMESTAMP() WHERE id=:id AND status IN ('under_review','submitted','auto_submitted_timeout','auto_submitted_violations')");
        $grade->execute(['score'=>$score,'notes'=>$notes!==''?$notes:null,'admin'=>(int)($admin['id']??0),'id'=>$attemptId]);
        if (!$grade->rowCount()) la_reply(409, ['success' => false, 'message' => 'This attempt is not awaiting a grade or was already closed.']);
        $attemptStmt=$pdo->prepare('SELECT a.setting_id,a.user_id,a.project_id,s.stable_key,s.max_attempts FROM external_assessment_attempts a INNER JOIN external_assessment_settings s ON s.id=a.setting_id WHERE a.id=:id LIMIT 1');
        $attemptStmt->execute(['id'=>$attemptId]); $gradedAttempt=$attemptStmt->fetch(PDO::FETCH_ASSOC);
        if ($gradedAttempt) {
            $progress=external_assessment_student_progress($pdo,(int)$gradedAttempt['setting_id'],(int)$gradedAttempt['user_id'],(int)$gradedAttempt['max_attempts']);
            external_assessment_record_progress($pdo,(int)$gradedAttempt['user_id'],(int)$gradedAttempt['project_id'],(string)$gradedAttempt['stable_key'],$progress);
            external_learning_try_issue_certificate($pdo,(int)$gradedAttempt['user_id'],(int)$gradedAttempt['project_id']);
        }
        la_reply(200, ['success' => true, 'message' => 'Assessment grade saved.']);
    }

    if ($action === 'reset-attempt') {
        $attemptId = filter_var($body['attempt_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $reason = trim((string) ($body['reason'] ?? ''));
        if (!$attemptId || strlen($reason) < 5 || strlen($reason) > 1000) la_reply(422, ['success' => false, 'message' => 'Provide a reset reason between 5 and 1,000 characters.']);
        $pdo->beginTransaction();
        $stmt = $pdo->prepare('SELECT a.id,a.status,a.setting_id,a.user_id,a.project_id,s.stable_key,s.max_attempts FROM external_assessment_attempts a INNER JOIN external_assessment_settings s ON s.id=a.setting_id WHERE a.id=:id FOR UPDATE');
        $stmt->execute(['id'=>$attemptId]); $attempt=$stmt->fetch(PDO::FETCH_ASSOC);
        if (!$attempt || $attempt['status'] === 'in_progress' || $attempt['status'] === 'closed') { $pdo->rollBack(); la_reply(409, ['success'=>false,'message'=>'Only a submitted or closed attempt can be reset.']); }
        $certificateCheck=$pdo->prepare('SELECT 1 FROM external_student_certificates WHERE user_id=:user AND project_id=:project LIMIT 1');
        $certificateCheck->execute(['user'=>(int)$attempt['user_id'],'project'=>(int)$attempt['project_id']]);
        if ($certificateCheck->fetchColumn()) { $pdo->rollBack(); la_reply(409, ['success'=>false,'message'=>'This learner already has an issued project certificate; a completed attempt cannot be reset.']); }
        $update=$pdo->prepare("UPDATE external_assessment_attempts SET status='closed',submission_reason='staff_reset' WHERE id=:id");$update->execute(['id'=>$attemptId]);
        $progress=external_assessment_student_progress($pdo,(int)$attempt['setting_id'],(int)$attempt['user_id'],(int)$attempt['max_attempts']);
        if (empty($progress['passed']) && empty($progress['failed'])) {
            $unlock=$pdo->prepare("UPDATE external_student_item_progress SET status='in_progress',completed_at=NULL WHERE user_id=:user AND project_id=:project AND stable_key=:key");
            $unlock->execute(['user'=>(int)$attempt['user_id'],'project'=>(int)$attempt['project_id'],'key'=>(string)$attempt['stable_key']]);
        }
        $log=$pdo->prepare("INSERT INTO external_assessment_violations(attempt_id,violation_type,details,occurred_at) VALUES(:id,'staff_reset',:details,UTC_TIMESTAMP())");$log->execute(['id'=>$attemptId,'details'=>'Admin #'.(int)($admin['id']??0).' reset: '.$reason]);
        $pdo->commit();
        la_reply(200, ['success'=>true,'message'=>'Attempt reset. The student may start a new attempt if attempts remain.']);
    }

    la_reply(422, ['success' => false, 'message' => 'Unsupported assessment management action.']);
} catch (Throwable $error) {
    if (isset($pdo) && $pdo->inTransaction()) $pdo->rollBack();
    error_log('[Foundev learning assessments admin] ' . get_class($error) . ': ' . $error->getMessage());
    la_reply(500, ['success' => false, 'message' => 'Unable to manage learning assessments.']);
}
