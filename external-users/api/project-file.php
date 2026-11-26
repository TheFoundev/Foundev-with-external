<?php
declare(strict_types=1);

require_once __DIR__ . '/_learning-common.php';
require_once __DIR__ . '/../../backend/lib/learning-package.php';

function external_assessment_hide_grading_data(mixed $value): mixed
{
    if (!is_array($value)) return $value;
    $safe = [];
    foreach ($value as $key => $entry) {
        if (is_string($key) && preg_match('/^(correct.*|answer(?:_?key)?|answers?|solution|explanation|rationale|grading_?key)$/i', $key)) continue;
        $safe[$key] = external_assessment_hide_grading_data($entry);
    }
    return $safe;
}

try {
    $user = external_learning_user($pdo);
    $projectId = filter_var($_GET['project'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    $key = trim((string) ($_GET['path'] ?? ''));
    if (!$projectId || $key === '' || strlen($key) > 500
        || str_contains($key, "\0") || str_contains($key, '\\')
        || str_starts_with($key, '/') || preg_match('~(^|/)\.\.(/|$)~', $key)) {
        external_learning_json(422, ['success' => false, 'message' => 'Invalid project file path.']);
    }
    $access = external_learning_access($pdo, (int) $user['id'], (int) $projectId);
    if (!$access) external_learning_json(403, ['success' => false, 'code' => 'not_enrolled', 'message' => 'This project is not in your purchases.']);
    if (!external_learning_access_active($access)) external_learning_json(403, ['success' => false, 'code' => 'access_expired', 'message' => 'Project access has expired.']);
    $package = external_learning_latest_package($pdo, (int) $projectId);
    if (!$package || empty($package['extracted_path'])) external_learning_json(404, ['success' => false, 'message' => 'Learning content is being prepared.']);

    $itemStmt = $pdo->prepare(
        'SELECT id, relative_path, item_kind, content_type, is_protected, is_available, module_key, sort_order
         FROM learning_package_items WHERE package_id = :package_id AND stable_key = :stable_key LIMIT 1'
    );
    $itemStmt->execute(['package_id' => (int) $package['id'], 'stable_key' => $key]);
    $item = $itemStmt->fetch(PDO::FETCH_ASSOC);
    if (!$item || !(int) $item['is_available'] || (int) $item['is_protected']) {
        external_learning_json(404, ['success' => false, 'message' => 'The requested project file is unavailable.']);
    }

    if ($item['module_key'] !== null && in_array($item['item_kind'], ['lesson','assignment','assessment'], true)) {
        $projectStmt = $pdo->prepare('SELECT learning_sequential_lock FROM project_catalogue WHERE id = :id');
        $projectStmt->execute(['id' => $projectId]);
        if ((bool) $projectStmt->fetchColumn()) {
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
                'user_id' => (int) $user['id'], 'project_id' => (int) $projectId,
                'package_id' => (int) $package['id'], 'module_key' => $item['module_key'],
                'sort_order' => (int) $item['sort_order'],
            ]);
            if ((int) $blocked->fetchColumn() > 0) {
                external_learning_json(423, ['success' => false, 'code' => 'item_locked', 'message' => 'Complete the previous module to unlock this item.']);
            }
        }
    }

    $root = foundev_package_path((string) $package['extracted_path']);
    $relativePath = str_replace('/', DIRECTORY_SEPARATOR, (string) $item['relative_path']);
    $candidate = $root . DIRECTORY_SEPARATOR . $relativePath;
    $realRoot = realpath($root);
    $realFile = realpath($candidate);
    if ($realRoot === false || $realFile === false || !is_file($realFile)
        || strncasecmp($realFile, $realRoot . DIRECTORY_SEPARATOR, strlen($realRoot . DIRECTORY_SEPARATOR)) !== 0) {
        external_learning_json(404, ['success' => false, 'message' => 'The requested project file is unavailable.']);
    }

    $extension = strtolower(pathinfo($realFile, PATHINFO_EXTENSION));
    $mime = (string) $item['content_type'];
    if (in_array($extension, ['php','phtml','phar','sh','exe','bat','cmd','ps1','htaccess','ini'], true)) {
        $mime = 'application/octet-stream';
    }
    $download = ($_GET['download'] ?? '') === '1' || $mime === 'application/octet-stream';
    $filename = str_replace(["\r", "\n", '"'], '', basename($realFile));
    if ($item['item_kind'] === 'assessment' && $extension === 'json') {
        $rawAssessment = file_get_contents($realFile);
        $parsedAssessment = is_string($rawAssessment) ? json_decode($rawAssessment, true) : null;
        if (!is_array($parsedAssessment)) external_learning_json(422, ['success' => false, 'message' => 'Assessment data is invalid.']);
        $safeAssessment = json_encode(external_assessment_hide_grading_data($parsedAssessment), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        header('Content-Type: application/json; charset=utf-8');
        header('X-Content-Type-Options: nosniff');
        header('Cache-Control: private, no-store, max-age=0');
        header("Content-Security-Policy: default-src 'none'; frame-ancestors 'self'");
        header('Content-Disposition: inline; filename="' . rawurlencode($filename) . '"');
        header('Content-Length: ' . strlen((string) $safeAssessment));
        echo $safeAssessment;
        exit;
    }
    header('Content-Type: ' . $mime);
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: private, no-store, max-age=0');
    header("Content-Security-Policy: default-src 'none'; img-src 'self' data:; media-src 'self'; style-src 'unsafe-inline'; font-src 'self'; connect-src 'none'; form-action 'none'; base-uri 'none'; frame-ancestors 'self'");
    header('Content-Disposition: ' . ($download ? 'attachment' : 'inline') . '; filename="' . rawurlencode($filename) . '"');
    $size = (int) filesize($realFile);
    header('Accept-Ranges: bytes');
    if ($size === 0) { header('Content-Length: 0'); exit; }
    $start = 0; $end = max(0, $size - 1); $status = 200;
    $range = (string) ($_SERVER['HTTP_RANGE'] ?? '');
    if ($range !== '' && preg_match('/^bytes=(\d*)-(\d*)$/', trim($range), $matches)) {
        if ($matches[1] === '' && $matches[2] !== '') {
            $suffix = (int) $matches[2];
            $start = max(0, $size - $suffix);
        } else {
            $start = (int) $matches[1];
            if ($matches[2] !== '') $end = (int) $matches[2];
        }
        if ($start > $end || $start >= $size) {
            http_response_code(416);
            header('Content-Range: bytes */' . $size);
            exit;
        }
        $end = min($end, $size - 1);
        $status = 206;
    }
    if ($status === 206) {
        http_response_code(206);
        header("Content-Range: bytes {$start}-{$end}/{$size}");
    }
    header('Content-Length: ' . (string) ($end - $start + 1));
    $stream = fopen($realFile, 'rb');
    if ($stream === false) external_learning_json(500, ['success' => false, 'message' => 'The project file could not be opened.']);
    fseek($stream, $start);
    $remaining = $end - $start + 1;
    while ($remaining > 0 && !feof($stream)) {
        $chunk = fread($stream, min(8192, $remaining));
        if ($chunk === false || $chunk === '') break;
        echo $chunk;
        $remaining -= strlen($chunk);
    }
    fclose($stream);
    exit;
} catch (Throwable $error) {
    error_log('[Foundev project file] ' . get_class($error) . ': ' . $error->getMessage());
    external_learning_json(500, ['success' => false, 'message' => 'Unable to serve this project file.']);
}
