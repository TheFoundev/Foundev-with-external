
<?php

/*
|--------------------------------------------------------------------------
| Foundev — Super Admin Dashboard API
| File: backend/api/admin/dashboard.php
|--------------------------------------------------------------------------
*/

ini_set('display_errors', '0');
ini_set('display_startup_errors', '0');
ini_set('log_errors', '1');
error_reporting(E_ALL);

require_once __DIR__ . '/../../config/admin-auth.php';

global $pdo;

header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') {
    header('Allow: GET');

    admin_json_response(405, [
        'success' => false,
        'message' => 'Method not allowed.',
    ]);
}

if (!isset($pdo) || !($pdo instanceof PDO)) {
    error_log('[Foundev Dashboard] PDO connection unavailable.');

    admin_json_response(500, [
        'success' => false,
        'message' => 'A server error occurred.',
    ]);
}

try {
    // Require an authenticated Super Admin.
    $admin = admin_current($pdo);

    if ($admin === null) {
        admin_json_response(401, [
            'success' => false,
            'authenticated' => false,
            'message' => 'Not authenticated.',
        ]);
    }

    // Platform metrics.
    $metrics = [
        'students' => (int) $pdo->query(
            "SELECT COUNT(*) FROM users"
        )->fetchColumn(),

        // Temporary proxy: approved institution applications.
        // Replace this query when a dedicated institutions table exists.
        'institutions' => (int) $pdo->query(
            "SELECT COUNT(*)
             FROM institute_applications
             WHERE status = 'approved'"
        )->fetchColumn(),

        'pending' => (int) $pdo->query(
            "SELECT COUNT(*)
             FROM institute_applications
             WHERE status IN ('submitted', 'under_review')"
        )->fetchColumn(),

        'approved' => (int) $pdo->query(
            "SELECT COUNT(*)
             FROM institute_applications
             WHERE status = 'approved'"
        )->fetchColumn(),

        'projects' => (int) $pdo->query(
            "SELECT COUNT(*) FROM projects"
        )->fetchColumn(),

        // project_ai_analyses has one row per project in this schema.
        'aiAnalyses' => (int) $pdo->query(
            "SELECT COUNT(*) FROM project_ai_analyses"
        )->fetchColumn(),
    ];

    // Latest institution applications.
    $applicationsQuery = $pdo->query(
        "SELECT
            application_number,
            official_name,
            display_name,
            status,
            COALESCE(submitted_at, created_at) AS activity_date
         FROM institute_applications
         WHERE status <> 'draft'
         ORDER BY COALESCE(submitted_at, created_at) DESC, id DESC
         LIMIT 6"
    );

    $applications = $applicationsQuery->fetchAll(PDO::FETCH_ASSOC);

    // Recent projects.
    $projectsQuery = $pdo->query(
        "SELECT
            p.id,
            p.title,
            p.status,
            p.created_at,
            u.full_name AS creator_name
         FROM projects p
         LEFT JOIN users u ON u.id = p.user_id
         ORDER BY p.created_at DESC, p.id DESC
         LIMIT 5"
    );

    $projects = $projectsQuery->fetchAll(PDO::FETCH_ASSOC);

    // Build a lightweight activity feed from real records.
    // This is not an audit log; it does not claim to record admin actions.
    $activity = [];

    foreach ($applications as $application) {
        $activity[] = [
            'type' => 'application',
            'title' => 'Institution application updated',
            'description' => (string) (
                $application['display_name']
                ?: $application['official_name']
            ),
            'status' => (string) $application['status'],
            'date' => $application['activity_date'],
        ];
    }

    foreach ($projects as $project) {
        $activity[] = [
            'type' => 'project',
            'title' => 'Project created',
            'description' => (string) $project['title'],
            'status' => (string) $project['status'],
            'date' => $project['created_at'],
        ];
    }

    usort($activity, static function ($a, $b) {
        return strtotime((string) ($b['date'] ?? ''))
            <=> strtotime((string) ($a['date'] ?? ''));
    });

    $activity = array_slice($activity, 0, 6);

    admin_json_response(200, [
        'success' => true,
        'generated_at' => date(DATE_ATOM),
        'admin' => [
            'full_name' => (string) $admin['full_name'],
        ],
        'metrics' => $metrics,
        'applications' => $applications,
        'projects' => $projects,
        'activity' => $activity,
    ]);

} catch (Throwable $e) {
    error_log(
        '[Foundev Dashboard] Failed to load dashboard: '
        . substr($e->getMessage(), 0, 400)
    );

    admin_json_response(500, [
        'success' => false,
        'message' => 'Unable to load dashboard data.',
    ]);
}
