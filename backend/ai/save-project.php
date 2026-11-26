
<?php

/*
 * Foundev — Save Project and AI Analysis
 * File: backend/ai/save-project.php
 */

ini_set('display_errors', '0');
ini_set('log_errors', '1');
error_reporting(E_ALL);

header('Content-Type: application/json; charset=UTF-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');

function foundev_save_response($status, $success, $message, $extra = [])
{
    http_response_code($status);

    echo json_encode(array_merge([
        'success' => $success,
        'message' => $message
    ], $extra), JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);

    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    header('Allow: POST');
    foundev_save_response(405, false, 'Method not allowed.');
}

if (stripos($_SERVER['CONTENT_TYPE'] ?? '', 'application/json') === false) {
    foundev_save_response(415, false, 'Content-Type must be application/json.');
}

if (session_status() !== PHP_SESSION_ACTIVE && !session_start()) {
    foundev_save_response(500, false, 'Unable to initialize your session.');
}

if (
    empty($_SESSION['authenticated']) ||
    empty($_SESSION['user_id']) ||
    !filter_var($_SESSION['user_id'], FILTER_VALIDATE_INT) ||
    (int) $_SESSION['user_id'] < 1
) {
    foundev_save_response(401, false, 'Please sign in before saving your project.');
}

$userId = (int) $_SESSION['user_id'];

$rawInput = file_get_contents('php://input');

if ($rawInput === false || strlen($rawInput) > 150000) {
    foundev_save_response(413, false, 'Project data is too large.');
}

try {
    $input = json_decode($rawInput, true, 32, JSON_THROW_ON_ERROR);
} catch (JsonException $e) {
    foundev_save_response(400, false, 'Invalid JSON request.');
}

if (!is_array($input)) {
    foundev_save_response(400, false, 'Invalid request format.');
}

$title = trim((string) ($input['title'] ?? ''));
$description = trim((string) ($input['description'] ?? ''));
$inputType = $input['input_type'] ?? '';
$analysis = $input['analysis'] ?? null;
$model = trim((string) ($input['model'] ?? 'unknown'));

if (
    $title === '' ||
    mb_strlen($title) > 200 ||
    $description === '' ||
    mb_strlen($description) > 20000 ||
    !in_array($inputType, ['idea', 'readme', 'code'], true)
) {
    foundev_save_response(422, false, 'Project details are invalid.');
}

if (!is_array($analysis) || empty($analysis)) {
    foundev_save_response(422, false, 'A valid AI analysis is required.');
}

try {
    $analysisJson = json_encode(
        $analysis,
        JSON_UNESCAPED_SLASHES |
        JSON_UNESCAPED_UNICODE |
        JSON_THROW_ON_ERROR
    );
} catch (JsonException $e) {
    foundev_save_response(422, false, 'The AI analysis is invalid.');
}

if (strlen($analysisJson) > 100000) {
    foundev_save_response(413, false, 'The AI analysis is too large.');
}

if ($model === '' || strlen($model) > 100) {
    $model = 'unknown';
}

$projectType = trim((string) ($input['project_type'] ?? ''));
$skillLevel = trim((string) ($input['skill_level'] ?? ''));
$deadline = trim((string) ($input['deadline'] ?? ''));
$teamSize = trim((string) ($input['team_size'] ?? ''));
$environment = trim((string) ($input['environment'] ?? ''));
$purpose = trim((string) ($input['purpose'] ?? ''));

$limits = [
    'project_type' => [$projectType, 100],
    'skill_level' => [$skillLevel, 30],
    'team_size' => [$teamSize, 40],
    'environment' => [$environment, 60],
    'purpose' => [$purpose, 60]
];

foreach ($limits as $field => $details) {
    if (mb_strlen($details[0]) > $details[1]) {
        foundev_save_response(422, false, 'A setup field is too long.');
    }
}

if ($deadline !== '') {
    $date = DateTimeImmutable::createFromFormat('!Y-m-d', $deadline);
    $dateErrors = DateTimeImmutable::getLastErrors();

    if (
        !$date ||
        ($dateErrors !== false &&
            ($dateErrors['warning_count'] > 0 || $dateErrors['error_count'] > 0)) ||
        $date->format('Y-m-d') !== $deadline
    ) {
        foundev_save_response(422, false, 'The project deadline is invalid.');
    }
} else {
    $deadline = null;
}

try {
    require_once dirname(__DIR__) . '/config/db.php';

    $stmt = $pdo->prepare(
        "SELECT id
         FROM users
         WHERE id = :id
           AND account_status = 'active'
           AND email_verified_at IS NOT NULL
         LIMIT 1"
    );

    $stmt->execute(['id' => $userId]);

    if (!$stmt->fetchColumn()) {
        foundev_save_response(403, false, 'Your account cannot save projects.');
    }

    $pdo->beginTransaction();

    $stmt = $pdo->prepare(
        "INSERT INTO projects (
            user_id, title, description, input_type,
            project_type, skill_level, deadline,
            team_size, environment, purpose, status
        ) VALUES (
            :user_id, :title, :description, :input_type,
            :project_type, :skill_level, :deadline,
            :team_size, :environment, :purpose, 'analyzed'
        )"
    );

    $stmt->execute([
        'user_id' => $userId,
        'title' => $title,
        'description' => $description,
        'input_type' => $inputType,
        'project_type' => $projectType !== '' ? $projectType : null,
        'skill_level' => $skillLevel !== '' ? $skillLevel : null,
        'deadline' => $deadline,
        'team_size' => $teamSize !== '' ? $teamSize : null,
        'environment' => $environment !== '' ? $environment : null,
        'purpose' => $purpose !== '' ? $purpose : null
    ]);

    $projectId = (int) $pdo->lastInsertId();

    $stmt = $pdo->prepare(
        'INSERT INTO project_ai_analyses
            (project_id, analysis_json, model)
         VALUES
            (:project_id, :analysis_json, :model)'
    );

    $stmt->execute([
        'project_id' => $projectId,
        'analysis_json' => $analysisJson,
        'model' => $model
    ]);

    $pdo->commit();

    foundev_save_response(
        201,
        true,
        'Project and AI analysis saved successfully.',
        ['project_id' => $projectId]
    );

} catch (Throwable $e) {
    if (isset($pdo) && $pdo instanceof PDO && $pdo->inTransaction()) {
        $pdo->rollBack();
    }

    error_log('[Foundev Save] Project persistence failed: ' . $e->getMessage());

    foundev_save_response(
        500,
        false,
        'We could not save your project. Please try again.'
    );
}
