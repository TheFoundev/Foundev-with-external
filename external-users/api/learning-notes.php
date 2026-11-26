<?php
declare(strict_types=1);
require_once __DIR__ . '/_learning-common.php';

$method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
if (!in_array($method, ['GET','POST','DELETE'], true)) {
    header('Allow: GET, POST, DELETE');
    external_learning_json(405, ['success' => false, 'message' => 'Method not allowed.']);
}
if ($method !== 'GET') external_learning_require_same_origin();

try {
    $user = external_learning_user($pdo);
    $projectId = filter_var($_GET['project'] ?? $_POST['project_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    if (!$projectId) external_learning_json(422, ['success' => false, 'message' => 'A valid project is required.']);
    $access = external_learning_access($pdo, (int) $user['id'], (int) $projectId);
    if (!$access || !external_learning_access_active($access)) external_learning_json(403, ['success' => false, 'message' => 'Active project access is required.']);

    if ($method === 'GET') {
        $key = trim((string) ($_GET['item'] ?? ''));
        if (strlen($key) > 500) external_learning_json(422, ['success' => false, 'message' => 'Invalid learning item.']);
        $stmt = $pdo->prepare('SELECT id, stable_key, body, video_timestamp_seconds, created_at, updated_at FROM external_student_learning_notes WHERE user_id = :user_id AND project_id = :project_id' . ($key !== '' ? ' AND stable_key = :stable_key' : '') . ' ORDER BY updated_at DESC LIMIT 200');
        $params = ['user_id' => (int) $user['id'], 'project_id' => (int) $projectId];
        if ($key !== '') $params['stable_key'] = $key;
        $stmt->execute($params);
        external_learning_json(200, ['success' => true, 'notes' => $stmt->fetchAll(PDO::FETCH_ASSOC)]);
    }

    $input = json_decode((string) file_get_contents('php://input'), true);
    if (!is_array($input)) external_learning_json(400, ['success' => false, 'message' => 'Invalid request body.']);
    if ($method === 'DELETE') {
        $noteId = filter_var($input['note_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if (!$noteId) external_learning_json(422, ['success' => false, 'message' => 'A valid note is required.']);
        $stmt = $pdo->prepare('DELETE FROM external_student_learning_notes WHERE id = :id AND user_id = :user_id AND project_id = :project_id');
        $stmt->execute(['id' => $noteId, 'user_id' => (int) $user['id'], 'project_id' => (int) $projectId]);
        external_learning_json(200, ['success' => true, 'deleted' => $stmt->rowCount() === 1]);
    }

    $noteId = filter_var($input['note_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    $key = trim((string) ($input['item_key'] ?? ''));
    $body = trim((string) ($input['body'] ?? ''));
    $timestamp = isset($input['video_timestamp_seconds']) ? filter_var($input['video_timestamp_seconds'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => 86400]]) : null;
    if ($key === '' || strlen($key) > 500 || $body === '' || strlen($body) > 10000 || ($timestamp === false)) {
        external_learning_json(422, ['success' => false, 'message' => 'Notes must be 1–10,000 characters and tied to a valid item.']);
    }
    $package = external_learning_latest_package($pdo, (int) $projectId);
    if (!$package) external_learning_json(404, ['success' => false, 'message' => 'Published learning content was not found.']);
    $itemCheck = $pdo->prepare('SELECT 1 FROM learning_package_items WHERE package_id = :package_id AND stable_key = :key AND is_protected = 0');
    $itemCheck->execute(['package_id' => (int) $package['id'], 'key' => $key]);
    if (!$itemCheck->fetchColumn()) external_learning_json(404, ['success' => false, 'message' => 'Learning item not found.']);

    if ($noteId) {
        $stmt = $pdo->prepare('UPDATE external_student_learning_notes SET body = :body, video_timestamp_seconds = :timestamp WHERE id = :id AND user_id = :user_id AND project_id = :project_id AND stable_key = :key');
        $stmt->execute(['body' => $body, 'timestamp' => $timestamp, 'id' => $noteId, 'user_id' => (int) $user['id'], 'project_id' => (int) $projectId, 'key' => $key]);
        $exists = $pdo->prepare('SELECT 1 FROM external_student_learning_notes WHERE id = :id AND user_id = :user_id AND project_id = :project_id AND stable_key = :key');
        $exists->execute(['id' => $noteId, 'user_id' => (int) $user['id'], 'project_id' => (int) $projectId, 'key' => $key]);
        if (!$exists->fetchColumn()) external_learning_json(404, ['success' => false, 'message' => 'Note not found.']);
        external_learning_json(200, ['success' => true, 'note_id' => (int) $noteId]);
    }
    $stmt = $pdo->prepare('INSERT INTO external_student_learning_notes (user_id, project_id, stable_key, body, video_timestamp_seconds) VALUES (:user_id, :project_id, :key, :body, :timestamp)');
    $stmt->execute(['user_id' => (int) $user['id'], 'project_id' => (int) $projectId, 'key' => $key, 'body' => $body, 'timestamp' => $timestamp]);
    external_learning_json(201, ['success' => true, 'note_id' => (int) $pdo->lastInsertId()]);
} catch (Throwable $error) {
    error_log('[Foundev learning notes] ' . get_class($error) . ': ' . $error->getMessage());
    external_learning_json(500, ['success' => false, 'message' => 'Unable to save learning notes.']);
}
