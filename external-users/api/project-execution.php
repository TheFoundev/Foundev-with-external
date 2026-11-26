<?php
declare(strict_types=1);

require_once __DIR__ . '/_learning-common.php';

header('X-Robots-Tag: noindex, nofollow');
header('Referrer-Policy: same-origin');

try {
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') {
        header('Allow: GET');
        external_learning_json(405, ['success' => false, 'message' => 'Method not allowed.']);
    }

    $user = external_learning_user($pdo);
    $projectId = filter_var($_GET['project'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    if (!$projectId) {
        external_learning_json(422, ['success' => false, 'message' => 'A valid project is required.']);
    }

    $access = external_learning_access($pdo, (int) $user['id'], (int) $projectId);
    if (!$access) {
        external_learning_json(403, ['success' => false, 'code' => 'not_enrolled', 'message' => 'This project is not available in your learning workspace.']);
    }
    if (!external_learning_access_active($access)) {
        external_learning_json(403, ['success' => false, 'code' => 'access_expired', 'message' => 'Access to this project has expired.']);
    }

    $projectStmt = $pdo->prepare('SELECT id, title, domain FROM project_catalogue WHERE id = :id LIMIT 1');
    $projectStmt->execute(['id' => (int) $projectId]);
    $project = $projectStmt->fetch(PDO::FETCH_ASSOC);
    if (!$project) {
        external_learning_json(404, ['success' => false, 'message' => 'Project not found.']);
    }

    $flowPath = dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'storage'
        . DIRECTORY_SEPARATOR . 'project-execution-flows.json';
    if (!is_file($flowPath) || !is_readable($flowPath)) {
        throw new RuntimeException('The project execution flow data is unavailable.');
    }
    $flowData = json_decode((string) file_get_contents($flowPath), true);
    if (!is_array($flowData) || !is_array($flowData['projects'] ?? null)) {
        throw new RuntimeException('The project execution flow data is invalid.');
    }

    $title = trim((string) $project['title']);
    $cleanTitle = preg_replace('/^\[(?:test|demo)\]\s*/i', '', $title) ?? $title;
    $candidates = [$cleanTitle];
    if (str_contains($cleanTitle, ':')) {
        $candidates[] = trim(substr($cleanTitle, strpos($cleanTitle, ':') + 1));
    }
    $flow = false;
    foreach ($candidates as $candidate) {
        $key = strtolower(str_replace('&', ' and ', $candidate));
        $key = function_exists('iconv') ? (iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $key) ?: $key) : $key;
        $key = trim(preg_replace('/[^a-z0-9]+/', '-', $key) ?? '', '-');
        if (isset($flowData['projects'][$key]) && is_array($flowData['projects'][$key])) {
            $flow = $flowData['projects'][$key];
            break;
        }
    }
    if (!$flow || !is_array($flow['steps'] ?? null) || !$flow['steps']) {
        external_learning_json(404, ['success' => false, 'message' => 'An execution flow is not available for this project yet.']);
    }

    external_learning_json(200, [
        'success' => true,
        'project' => ['id' => (int) $project['id'], 'title' => $title, 'domain' => (string) $project['domain']],
        'flow' => $flow,
    ]);
} catch (Throwable $error) {
    error_log('[Foundev project execution flow] ' . get_class($error) . ': ' . $error->getMessage());
    external_learning_json(500, ['success' => false, 'message' => 'Unable to load the project execution flow.']);
}
