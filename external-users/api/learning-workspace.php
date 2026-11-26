<?php
declare(strict_types=1);
require_once __DIR__ . '/_learning-common.php';

try {
    $user = external_learning_user($pdo);
    $projectId = filter_var($_GET['project'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    if (!$projectId) external_learning_json(422, ['success' => false, 'message' => 'A valid project is required.']);
    $access = external_learning_access($pdo, (int) $user['id'], (int) $projectId);
    if (!$access) external_learning_json(403, ['success' => false, 'code' => 'not_enrolled', 'message' => 'This project is not in your purchases.']);
    if (!external_learning_access_active($access)) external_learning_json(403, ['success' => false, 'code' => 'access_expired', 'message' => 'Your access to this project has expired.']);

    $projectStmt = $pdo->prepare('SELECT id, title, domain, learning_sequential_lock FROM project_catalogue WHERE id = :id LIMIT 1');
    $projectStmt->execute(['id' => $projectId]);
    $project = $projectStmt->fetch(PDO::FETCH_ASSOC);
    if (!$project) external_learning_json(404, ['success' => false, 'message' => 'Project not found.']);
    $package = external_learning_latest_package($pdo, (int) $projectId);
    if (!$package || empty($package['indexed_at']) || empty($package['extracted_path'])) {
        external_learning_json(200, ['success' => true, 'content_status' => 'preparing', 'project' => ['id' => (int) $project['id'], 'title' => (string) $project['title']], 'modules' => [], 'files' => []]);
    }

    $itemsStmt = $pdo->prepare(
        'SELECT i.stable_key, i.module_key, i.module_title, i.relative_path, i.display_title,
                i.item_kind, i.content_type, i.estimated_minutes, i.sort_order,
                COALESCE(pr.status, \'not_started\') AS progress_status,
                COALESCE(pr.last_position_seconds, 0) AS last_position_seconds
         FROM learning_package_items i
         LEFT JOIN external_student_item_progress pr
           ON pr.user_id = :user_id AND pr.project_id = :project_id AND pr.stable_key = i.stable_key
         WHERE i.package_id = :package_id AND i.is_available = 1 AND i.is_protected = 0
         ORDER BY i.sort_order'
    );
    $itemsStmt->execute(['user_id' => (int) $user['id'], 'project_id' => (int) $projectId, 'package_id' => (int) $package['id']]);
    $items = $itemsStmt->fetchAll(PDO::FETCH_ASSOC);

    $moduleComplete = [];
    foreach ($items as $item) {
        if ($item['module_key'] === null || !in_array($item['item_kind'], ['lesson','assignment','assessment'], true)) continue;
        $module = (string) $item['module_key'];
        $moduleComplete[$module] ??= true;
        if ($item['progress_status'] !== 'completed') $moduleComplete[$module] = false;
    }
    $modules = [];
    $seenModules = [];
    $previousModulesComplete = true;
    foreach ($items as $item) {
        $item['estimated_minutes'] = $item['estimated_minutes'] !== null ? (int) $item['estimated_minutes'] : null;
        $item['last_position_seconds'] = (int) $item['last_position_seconds'];
        $moduleKey = $item['module_key'] !== null ? (string) $item['module_key'] : null;
        $item['locked'] = (bool) $project['learning_sequential_lock'] && $moduleKey !== null && !$previousModulesComplete;
        if ($moduleKey !== null && !isset($seenModules[$moduleKey])) {
            if ($seenModules) {
                $last = array_key_last($seenModules);
                $previousModulesComplete = $previousModulesComplete && ($moduleComplete[$last] ?? true);
            }
            $seenModules[$moduleKey] = true;
            $modules[$moduleKey] = ['key' => $moduleKey, 'title' => (string) ($item['module_title'] ?? $moduleKey), 'items' => []];
            $item['locked'] = (bool) $project['learning_sequential_lock'] && !$previousModulesComplete;
        }
        if ($moduleKey !== null && in_array($item['item_kind'], ['lesson','assignment','assessment'], true)) {
            $modules[$moduleKey]['items'][] = $item;
        }
    }
    $globalItems = array_values(array_filter($items, static fn($item) => $item['module_key'] === null && in_array($item['item_kind'], ['lesson','assignment','assessment'], true)));
    $sourceStmt = $pdo->prepare(
        "SELECT original_filename, file_size_bytes, sha256
         FROM learning_project_resources
         WHERE project_id = :project_id AND resource_type = 'source_code'
         LIMIT 1"
    );
    $sourceStmt->execute(['project_id' => (int) $projectId]);
    $sourceResource = $sourceStmt->fetch(PDO::FETCH_ASSOC) ?: null;
    if ($sourceResource) {
        $sourceResource = [
            'filename' => (string) $sourceResource['original_filename'],
            'size_bytes' => (int) $sourceResource['file_size_bytes'],
            'download_url' => '../api/project-source-code.php?project=' . (int) $projectId,
        ];
    }
    $activityStmt = $pdo->prepare('SELECT COUNT(*) FROM external_student_learning_activity WHERE user_id = :user_id AND completed_at >= UTC_DATE()');
    $activityStmt->execute(['user_id' => (int) $user['id']]);
    $todayDone = (int) $activityStmt->fetchColumn();
    $goalStmt = $pdo->prepare('SELECT daily_item_target FROM external_student_learning_goals WHERE user_id = :user_id');
    $goalStmt->execute(['user_id' => (int) $user['id']]);
    $dailyGoal = (int) ($goalStmt->fetchColumn() ?: 1);

    external_learning_json(200, [
        'success' => true, 'content_status' => 'available',
        'project' => ['id' => (int) $project['id'], 'title' => (string) $project['title'], 'domain' => (string) $project['domain']],
        'package' => ['id' => (int) $package['id'], 'version' => (int) $package['version_number']],
        'access' => ['expires_at' => (string) $access['access_expires_at']],
        'today' => ['completed_items' => $todayDone, 'goal' => $dailyGoal],
        'sequential_lock' => (bool) $project['learning_sequential_lock'],
        'modules' => array_values($modules), 'global_items' => $globalItems,
        'source_code' => $sourceResource,
    ]);
} catch (Throwable $error) {
    error_log('[Foundev learning workspace] ' . get_class($error) . ': ' . $error->getMessage());
    external_learning_json(500, ['success' => false, 'message' => 'Unable to load this learning workspace.']);
}
