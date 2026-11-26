<?php
declare(strict_types=1);

/** Issue one immutable project certificate once every published learning item is complete. */
function external_learning_issue_certificate(PDO $pdo, int $userId, int $projectId): array|false
{
    $package = external_learning_latest_package($pdo, $projectId);
    if (!$package) return false;
    $items = $pdo->prepare("SELECT stable_key,item_kind FROM learning_package_items WHERE package_id=:package AND is_available=1 AND is_protected=0 AND item_kind IN ('lesson','assignment','assessment') ORDER BY sort_order");
    $items->execute(['package' => (int) $package['id']]);
    $rows = $items->fetchAll(PDO::FETCH_ASSOC);
    if (!$rows) return false;
    $progressStmt = $pdo->prepare('SELECT status FROM external_student_item_progress WHERE user_id=:user AND project_id=:project AND stable_key=:key LIMIT 1');
    $scores = [];
    foreach ($rows as $item) {
        $progressStmt->execute(['user' => $userId, 'project' => $projectId, 'key' => $item['stable_key']]);
        if ($progressStmt->fetchColumn() !== 'completed') return false;
        if ($item['item_kind'] !== 'assessment') continue;
        $setting = $pdo->prepare('SELECT id,max_attempts FROM external_assessment_settings WHERE project_id=:project AND stable_key=:key LIMIT 1');
        $setting->execute(['project' => $projectId, 'key' => $item['stable_key']]);
        $config = $setting->fetch(PDO::FETCH_ASSOC);
        if (!$config) return false;
        $outcome = external_assessment_student_progress($pdo, (int) $config['id'], $userId, (int) $config['max_attempts']);
        if (empty($outcome['passed']) && empty($outcome['failed'])) return false;
        if (!empty($outcome['passed'])) {
            $best = $pdo->prepare('SELECT MAX(score) FROM external_assessment_attempts WHERE setting_id=:setting AND user_id=:user AND status NOT IN (\'in_progress\',\'closed\') AND score > 50');
            $best->execute(['setting' => (int) $config['id'], 'user' => $userId]);
            $scores[] = (float) $best->fetchColumn();
        } else {
            $scores[] = 0.0;
        }
    }
    if (!$scores) return false;
    $finalScore = round(array_sum($scores) / count($scores), 2);
    $user = $pdo->prepare('SELECT full_name FROM users WHERE id=:id LIMIT 1');
    $user->execute(['id' => $userId]);
    $name = (string) ($user->fetchColumn() ?: 'Student');
    $project = $pdo->prepare('SELECT title FROM project_catalogue WHERE id=:id LIMIT 1');
    $project->execute(['id' => $projectId]);
    $title = (string) ($project->fetchColumn() ?: 'Foundev Learning Project');
    $code = bin2hex(random_bytes(16));
    $insert = $pdo->prepare('INSERT IGNORE INTO external_student_certificates(user_id,project_id,certificate_code,issued_at,final_score,student_name,project_title) VALUES(:user,:project,:code,UTC_TIMESTAMP(),:score,:name,:title)');
    $insert->execute(['user' => $userId, 'project' => $projectId, 'code' => $code, 'score' => $finalScore, 'name' => $name, 'title' => $title]);
    $result = $pdo->prepare('SELECT project_id,certificate_code,issued_at,final_score,student_name,project_title FROM external_student_certificates WHERE user_id=:user AND project_id=:project LIMIT 1');
    $result->execute(['user' => $userId, 'project' => $projectId]);
    return $result->fetch(PDO::FETCH_ASSOC) ?: false;
}

function external_learning_try_issue_certificate(PDO $pdo, int $userId, int $projectId): array|false
{
    try {
        return external_learning_issue_certificate($pdo, $userId, $projectId);
    } catch (Throwable $error) {
        error_log('[Foundev certificate issue] ' . get_class($error) . ': ' . $error->getMessage());
        return false;
    }
}
