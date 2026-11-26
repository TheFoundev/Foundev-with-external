<?php
declare(strict_types=1);

require_once __DIR__ . '/_learning-common.php';

try {
    $user = external_learning_user($pdo);
    $sql = "SELECT pc.id AS project_id, pc.title, pc.description, pc.domain, pc.technologies,
                   MAX(o.access_starts_at) AS access_starts_at,
                   MAX(o.access_expires_at) AS access_expires_at,
                   (SELECT p.id FROM learning_content_packages p
                    WHERE p.catalogue_project_id = pc.id AND p.status = 'published'
                    ORDER BY p.version_number DESC, p.id DESC LIMIT 1) AS package_id,
                   0 AS is_test_access
            FROM external_student_project_orders o
            INNER JOIN project_catalogue pc ON pc.id = o.project_id
            WHERE o.user_id = :user_id AND o.payment_status = 'paid' AND o.project_id IS NOT NULL
            GROUP BY pc.id, pc.title, pc.description, pc.domain, pc.technologies
            UNION ALL
            SELECT pc.id AS project_id, pc.title, pc.description, pc.domain, pc.technologies,
                   t.starts_at AS access_starts_at, t.expires_at AS access_expires_at,
                   (SELECT p.id FROM learning_content_packages p
                    WHERE p.catalogue_project_id = pc.id AND p.status = 'published'
                    ORDER BY p.version_number DESC, p.id DESC LIMIT 1) AS package_id,
                   1 AS is_test_access
            FROM external_student_learning_test_access t
            INNER JOIN project_catalogue pc ON pc.id = t.project_id
            WHERE t.user_id = :test_user
              AND NOT EXISTS (
                  SELECT 1 FROM external_student_project_orders paid
                  WHERE paid.user_id = t.user_id AND paid.project_id = t.project_id
                    AND paid.payment_status = 'paid'
              )
            ORDER BY access_starts_at DESC, title ASC";
    $stmt = $pdo->prepare($sql);
    $stmt->execute(['user_id' => (int) $user['id'], 'test_user' => (int) $user['id']]);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $projects = [];
    $allSkills = [];
    foreach ($rows as $row) {
        $projectId = (int) $row['project_id'];
        $packageId = $row['package_id'] !== null ? (int) $row['package_id'] : null;
        $total = 0;
        $complete = 0;
        $next = null;
        $lastOpened = null;
        if ($packageId !== null) {
            $items = $pdo->prepare(
                "SELECT i.stable_key, i.display_title, i.item_kind, i.estimated_minutes, i.module_title,
                        COALESCE(pr.status, 'not_started') AS progress_status, pr.last_opened_at
                 FROM learning_package_items i
                 LEFT JOIN external_student_item_progress pr
                   ON pr.user_id = :user_id AND pr.project_id = :project_id AND pr.stable_key = i.stable_key
                 WHERE i.package_id = :package_id AND i.is_available = 1 AND i.is_protected = 0
                   AND i.item_kind IN ('lesson','assignment','assessment')
                 ORDER BY i.sort_order"
            );
            $items->execute(['user_id' => (int) $user['id'], 'project_id' => $projectId, 'package_id' => $packageId]);
            foreach ($items->fetchAll(PDO::FETCH_ASSOC) as $item) {
                $total++;
                if ($item['progress_status'] === 'completed') $complete++;
                elseif ($next === null) $next = [
                    'key' => (string) $item['stable_key'], 'title' => (string) $item['display_title'],
                    'type' => (string) $item['item_kind'], 'module' => (string) ($item['module_title'] ?? ''),
                    'estimated_minutes' => $item['estimated_minutes'] !== null ? (int) $item['estimated_minutes'] : null,
                ];
                if ($item['last_opened_at'] && ($lastOpened === null || $item['last_opened_at'] > $lastOpened['at'])) {
                    $lastOpened = ['key' => (string) $item['stable_key'], 'title' => (string) $item['display_title'], 'at' => (string) $item['last_opened_at']];
                }
            }
        }
        $expiry = external_learning_utc_timestamp($row['access_expires_at'] ?? null);
        $start = external_learning_utc_timestamp($row['access_starts_at'] ?? null);
        $accessState = $expiry !== false && $expiry <= time() ? 'expired'
            : ($start !== false && $start > time() ? 'not_started' : 'active');
        $technologies = $row['technologies'] ?? '';
        if (is_string($technologies)) {
            $decoded = json_decode($technologies, true);
            $technologies = is_array($decoded) ? $decoded : preg_split('/[,|]/', $technologies);
        }
        $technologies = array_values(array_filter(array_map(static fn($skill) => trim((string) $skill), is_array($technologies) ? $technologies : [])));
        if ($complete > 0) {
            foreach ($technologies as $skill) {
                $skillKey = function_exists('mb_strtolower') ? mb_strtolower($skill) : strtolower($skill);
                $allSkills[$skillKey] = $skill;
            }
        }
        $projects[] = [
            'id' => $projectId, 'title' => (string) $row['title'], 'description' => (string) $row['description'],
            'domain' => (string) $row['domain'], 'skills' => $technologies,
            'package_id' => $packageId, 'content_status' => $packageId === null ? 'preparing' : 'available',
            'access_status' => $accessState, 'access_starts_at' => $row['access_starts_at'],
            'access_expires_at' => $row['access_expires_at'], 'total_items' => $total,
            'access_type' => !empty($row['is_test_access']) ? 'test' : 'purchase',
            'completed_items' => $complete, 'progress_percent' => $total > 0 ? (int) round($complete * 100 / $total) : 0,
            'next_item' => $next, 'last_opened' => $lastOpened,
        ];
    }

    $calendarStmt = $pdo->prepare(
        'SELECT DATE(completed_at) AS activity_date, COUNT(*) AS completed_items,
                SUM(minutes_learned) AS minutes_learned
         FROM external_student_learning_activity
         WHERE user_id = :user_id
         GROUP BY DATE(completed_at) ORDER BY activity_date'
    );
    $calendarStmt->execute(['user_id' => (int) $user['id']]);
    $activity = $calendarStmt->fetchAll(PDO::FETCH_ASSOC);
    $recentStmt = $pdo->prepare(
        'SELECT DATE(completed_at) AS activity_date, COUNT(*) AS completed_items,
                SUM(minutes_learned) AS minutes_learned
         FROM external_student_learning_activity
         WHERE user_id = :user_id AND completed_at >= UTC_DATE() - INTERVAL 27 DAY
         GROUP BY DATE(completed_at) ORDER BY activity_date'
    );
    $recentStmt->execute(['user_id' => (int) $user['id']]);
    $recentActivity = $recentStmt->fetchAll(PDO::FETCH_ASSOC);
    $goalStmt = $pdo->prepare('SELECT daily_item_target FROM external_student_learning_goals WHERE user_id = :id');
    $goalStmt->execute(['id' => (int) $user['id']]);
    $goal = (int) ($goalStmt->fetchColumn() ?: 1);
    $daysMet = 0; $itemsDone = 0; $minutes = 0;
    foreach ($activity as &$day) {
        $day['completed_items'] = (int) $day['completed_items'];
        $day['minutes_learned'] = (int) $day['minutes_learned'];
        $day['goal_met'] = $day['completed_items'] >= $goal;
    }
    unset($day);
    foreach ($recentActivity as $day) {
        $itemsDone += (int) $day['completed_items'];
        $minutes += (int) $day['minutes_learned'];
        if ((int) $day['completed_items'] >= $goal) $daysMet++;
    }

    $certStmt = $pdo->prepare(
        'SELECT c.project_id, c.certificate_code, c.issued_at, c.final_score, c.student_name, c.project_title, p.title
         FROM external_student_certificates c INNER JOIN project_catalogue p ON p.id = c.project_id
         WHERE c.user_id = :id ORDER BY c.issued_at DESC'
    );
    $certStmt->execute(['id' => (int) $user['id']]);

    external_learning_json(200, [
        'success' => true,
        'student' => ['id' => (int) $user['id'], 'name' => (string) $user['full_name'], 'email' => (string) $user['email']],
        'projects' => $projects, 'skills' => array_values($allSkills),
        'activity' => $activity, 'daily_goal' => $goal,
        'last_four_weeks' => ['goals_met' => $daysMet, 'items_completed' => $itemsDone, 'minutes_learned' => $minutes],
        'certificates' => $certStmt->fetchAll(PDO::FETCH_ASSOC),
    ]);
} catch (Throwable $error) {
    error_log('[Foundev external My Learning] ' . get_class($error) . ': ' . $error->getMessage());
    external_learning_json(500, ['success' => false, 'message' => 'Unable to load My Learning right now.']);
}
