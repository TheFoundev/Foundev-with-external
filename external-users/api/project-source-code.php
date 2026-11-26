<?php
declare(strict_types=1);

require_once __DIR__ . '/_learning-common.php';
require_once __DIR__ . '/../../backend/lib/learning-package.php';

try {
    if (strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET')) !== 'GET') {
        header('Allow: GET');
        external_learning_json(405, ['success' => false, 'message' => 'Method not allowed.']);
    }
    $user = external_learning_user($pdo);
    $projectId = filter_var($_GET['project'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    if (!$projectId) external_learning_json(422, ['success' => false, 'message' => 'A valid project is required.']);
    $access = external_learning_access($pdo, (int) $user['id'], (int) $projectId);
    if (!$access) external_learning_json(403, ['success' => false, 'code' => 'not_enrolled', 'message' => 'This project is not in your purchases.']);
    if (!external_learning_access_active($access)) external_learning_json(403, ['success' => false, 'code' => 'access_expired', 'message' => 'Project access has expired.']);

    $stmt = $pdo->prepare(
        "SELECT original_filename, storage_path, sha256, file_size_bytes
         FROM learning_project_resources
         WHERE project_id = :project_id AND resource_type = 'source_code'
         LIMIT 1"
    );
    $stmt->execute(['project_id' => (int) $projectId]);
    $resource = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$resource) external_learning_json(404, ['success' => false, 'message' => 'Source code is not available for this project yet.']);

    $path = foundev_package_path((string) $resource['storage_path']);
    $realPath = realpath($path);
    $root = realpath(foundev_private_storage_root());
    if ($realPath === false || $root === false || !is_file($realPath)
        || strncasecmp($realPath, $root . DIRECTORY_SEPARATOR, strlen($root . DIRECTORY_SEPARATOR)) !== 0
        || !hash_equals((string) $resource['sha256'], (string) hash_file('sha256', $realPath))) {
        external_learning_json(404, ['success' => false, 'message' => 'The source code archive is unavailable.']);
    }

    $filename = preg_replace('/[^A-Za-z0-9._ -]/', '_', basename((string) $resource['original_filename'])) ?: 'source-code.zip';
    header('Content-Type: application/zip');
    header('Content-Disposition: attachment; filename="' . rawurlencode($filename) . '"');
    header('Content-Length: ' . (string) filesize($realPath));
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: private, no-store, max-age=0');
    header("Content-Security-Policy: default-src 'none'; frame-ancestors 'none'");
    readfile($realPath);
    exit;
} catch (Throwable $error) {
    error_log('[Foundev project source download] ' . get_class($error) . ': ' . $error->getMessage());
    external_learning_json(500, ['success' => false, 'message' => 'Unable to download this project source code.']);
}
