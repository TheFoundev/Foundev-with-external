<?php
declare(strict_types=1);
require_once __DIR__ . '/_learning-common.php';
require_once __DIR__ . '/../../backend/lib/learning-package.php';

$method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
if (!in_array($method, ['GET','POST'], true)) { header('Allow: GET, POST'); external_learning_json(405, ['success' => false, 'message' => 'Method not allowed.']); }
if ($method === 'POST') external_learning_require_same_origin();

try {
    $user = external_learning_user($pdo);
    $projectId = filter_var($_GET['project'] ?? $_POST['project_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    $key = trim((string) ($_GET['item'] ?? $_POST['item_key'] ?? ''));
    if (!$projectId || $key === '' || strlen($key) > 500) external_learning_json(422, ['success' => false, 'message' => 'A valid project assignment is required.']);
    $access = external_learning_access($pdo, (int) $user['id'], (int) $projectId);
    if (!$access || !external_learning_access_active($access)) external_learning_json(403, ['success' => false, 'message' => 'Active project access is required.']);
    $package = external_learning_latest_package($pdo, (int) $projectId);
    if (!$package) external_learning_json(404, ['success' => false, 'message' => 'Published learning content was not found.']);
    $itemStmt = $pdo->prepare("SELECT stable_key, module_key, sort_order FROM learning_package_items WHERE package_id = :package_id AND stable_key = :key AND item_kind = 'assignment' AND is_protected = 0 AND is_available = 1");
    $itemStmt->execute(['package_id' => (int) $package['id'], 'key' => $key]);
    $item = $itemStmt->fetch(PDO::FETCH_ASSOC);
    if (!$item) external_learning_json(404, ['success' => false, 'message' => 'Assignment not found.']);
    $lockStmt = $pdo->prepare('SELECT learning_sequential_lock FROM project_catalogue WHERE id = :id');
    $lockStmt->execute(['id' => $projectId]);
    if ((bool) $lockStmt->fetchColumn() && $item['module_key'] !== null) {
        $blockedStmt = $pdo->prepare("SELECT COUNT(*) FROM learning_package_items before_item LEFT JOIN external_student_item_progress p ON p.user_id = :user_id AND p.project_id = :project_id AND p.stable_key = before_item.stable_key WHERE before_item.package_id = :package_id AND before_item.module_key <> :module_key AND before_item.sort_order < :sort_order AND before_item.is_available = 1 AND before_item.is_protected = 0 AND before_item.item_kind IN ('lesson','assignment','assessment') AND COALESCE(p.status, 'not_started') <> 'completed'");
        $blockedStmt->execute(['user_id' => (int) $user['id'], 'project_id' => (int) $projectId, 'package_id' => (int) $package['id'], 'module_key' => $item['module_key'], 'sort_order' => (int) $item['sort_order']]);
        if ((int) $blockedStmt->fetchColumn() > 0) external_learning_json(423, ['success' => false, 'message' => 'Complete the previous module to unlock this assignment.']);
    }
    if ($method === 'GET') {
        $stmt = $pdo->prepare('SELECT id, submission_type, original_filename, response_text, status, submitted_at, file_path FROM external_student_assignment_submissions WHERE user_id = :user_id AND project_id = :project_id AND stable_key = :key LIMIT 1');
        $stmt->execute(['user_id' => (int) $user['id'], 'project_id' => (int) $projectId, 'key' => $key]);
        $submission = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($submission) {
            $submission['file_url'] = $submission['file_path'] ? '../api/learning-submission-file.php?id=' . (int) $submission['id'] : null;
            unset($submission['file_path']);
        }
        external_learning_json(200, ['success' => true, 'submission' => $submission ?: null]);
    }

    if (strlen((string) ($_POST['response_text'] ?? '')) > 10000) external_learning_json(422, ['success' => false, 'message' => 'Text submissions are limited to 10,000 characters.']);
    $responseText = trim((string) ($_POST['response_text'] ?? ''));
    $link = trim((string) ($_POST['link'] ?? ''));
    $newPath = null; $originalName = null; $submissionType = '';
    if (isset($_FILES['submission_file']) && (int) ($_FILES['submission_file']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
        $file = $_FILES['submission_file'];
        if ((int) $file['error'] !== UPLOAD_ERR_OK || (int) $file['size'] < 1 || (int) $file['size'] > 10 * 1024 * 1024 || !is_uploaded_file((string) $file['tmp_name'])) {
            external_learning_json(422, ['success' => false, 'message' => 'Choose a valid file up to 10 MB.']);
        }
        $originalName = basename((string) $file['name']);
        $extension = strtolower(pathinfo($originalName, PATHINFO_EXTENSION));
        $allowed = ['zip','pdf','txt','md','py','js','ipynb','csv','docx','pptx','xlsx','jpg','jpeg','png'];
        if (!in_array($extension, $allowed, true)) external_learning_json(422, ['success' => false, 'message' => 'This file type is not allowed for assignment submission.']);
        $directory = foundev_private_storage_root() . DIRECTORY_SEPARATOR . 'learning-submissions' . DIRECTORY_SEPARATOR . (int) $user['id'] . DIRECTORY_SEPARATOR . (int) $projectId;
        if (!is_dir($directory) && !mkdir($directory, 0750, true) && !is_dir($directory)) throw new RuntimeException('Private submission storage is unavailable.');
        $storedName = bin2hex(random_bytes(24)) . '.' . $extension;
        $absolute = $directory . DIRECTORY_SEPARATOR . $storedName;
        if (!move_uploaded_file((string) $file['tmp_name'], $absolute)) throw new RuntimeException('The submitted file could not be stored.');
        @chmod($absolute, 0640);
        $newPath = 'private://learning-submissions/' . (int) $user['id'] . '/' . (int) $projectId . '/' . $storedName;
        $submissionType = 'file';
    } elseif ($link !== '') {
        if (strlen($link) > 2000 || !filter_var($link, FILTER_VALIDATE_URL) || !in_array(strtolower((string) parse_url($link, PHP_URL_SCHEME)), ['http','https'], true)) external_learning_json(422, ['success' => false, 'message' => 'Enter a valid http or https link.']);
        $responseText = $link . ($responseText !== '' ? "\n\n" . $responseText : '');
        $submissionType = 'link';
    } elseif ($responseText !== '') {
        $submissionType = 'text';
    } else {
        external_learning_json(422, ['success' => false, 'message' => 'Add a file, link, or written response.']);
    }

    $old = $pdo->prepare('SELECT file_path FROM external_student_assignment_submissions WHERE user_id = :user_id AND project_id = :project_id AND stable_key = :key');
    $old->execute(['user_id' => (int) $user['id'], 'project_id' => (int) $projectId, 'key' => $key]);
    $oldPath = $old->fetchColumn();
    try {
        $stmt = $pdo->prepare(
            "INSERT INTO external_student_assignment_submissions
              (user_id, project_id, stable_key, submission_type, file_path, original_filename, response_text, status, submitted_at)
             VALUES (:user_id, :project_id, :key, :type, :file_path, :filename, :response_text, 'under_review', UTC_TIMESTAMP())
             ON DUPLICATE KEY UPDATE submission_type = VALUES(submission_type), file_path = VALUES(file_path),
               original_filename = VALUES(original_filename), response_text = VALUES(response_text), status = 'under_review', submitted_at = UTC_TIMESTAMP()"
        );
        $stmt->execute(['user_id' => (int) $user['id'], 'project_id' => (int) $projectId, 'key' => $key, 'type' => $submissionType, 'file_path' => $newPath, 'filename' => $originalName, 'response_text' => $responseText]);
        $idStmt = $pdo->prepare('SELECT id FROM external_student_assignment_submissions WHERE user_id = :user_id AND project_id = :project_id AND stable_key = :key');
        $idStmt->execute(['user_id' => (int) $user['id'], 'project_id' => (int) $projectId, 'key' => $key]);
        $id = (int) $idStmt->fetchColumn();
        if ($oldPath && $oldPath !== $newPath && str_starts_with((string) $oldPath, 'private://')) {
            $oldFile = foundev_package_path((string) $oldPath);
            if (is_file($oldFile)) @unlink($oldFile);
        }
        external_learning_json(201, ['success' => true, 'submission' => ['id' => $id, 'type' => $submissionType, 'status' => 'under_review', 'file_url' => $newPath ? '../api/learning-submission-file.php?id=' . $id : null]]);
    } catch (Throwable $error) {
        if ($newPath) { try { $newFile = foundev_package_path($newPath); if (is_file($newFile)) @unlink($newFile); } catch (Throwable) {} }
        throw $error;
    }
} catch (Throwable $error) {
    error_log('[Foundev assignment submission] ' . get_class($error) . ': ' . $error->getMessage());
    external_learning_json(500, ['success' => false, 'message' => 'Unable to save the assignment submission.']);
}
