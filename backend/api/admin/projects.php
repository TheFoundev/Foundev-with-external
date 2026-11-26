
<?php

/*
|--------------------------------------------------------------------------
| Foundev — Super Admin Project Catalogue API
| File: backend/api/admin/projects.php
|--------------------------------------------------------------------------
|
| GET:
|   ?search=keyword
|   ?domain=Cybersecurity
|   ?type=mini
|   ?difficulty=beginner
|   ?status=published
|   ?id=123
|
| POST JSON:
|   {"action":"publish","id":123}
|   {"action":"unpublish","id":123}
|   {"action":"delete","id":123}
|
| Project creation and updates with file uploads are handled by:
|   backend/api/admin/project-upload.php
|
| IMPORTANT:
| Pricing is managed separately through the Project Pricing module.
| This API intentionally excludes pricing fields.
|
*/

ini_set('display_errors', '0');
ini_set('display_startup_errors', '0');
ini_set('log_errors', '1');

error_reporting(E_ALL);

require_once __DIR__ . '/project-catalogue-helper.php';

/*
|--------------------------------------------------------------------------
| JSON Response Helper
|--------------------------------------------------------------------------
*/

function projects_api_response(int $status, array $body): void
{
    catalogue_response($body, $status);
}

/*
|--------------------------------------------------------------------------
| Validate Project ID
|--------------------------------------------------------------------------
*/

function projects_api_id($value): ?int
{
    $id = filter_var($value, FILTER_VALIDATE_INT);

    if ($id === false || $id === null || $id < 1) {
        return null;
    }

    return (int) $id;
}

/*
|--------------------------------------------------------------------------
| Main API
|--------------------------------------------------------------------------
*/

try {

    /*
    |--------------------------------------------------------------------------
    | 1. Authenticate Every Request
    |--------------------------------------------------------------------------
    */

    catalogue_require_admin($pdo);

    if (!isset($pdo) || !($pdo instanceof PDO)) {
        projects_api_response(500, [
            'success' => false,
            'message' => 'Database connection is unavailable.'
        ]);
    }

    $method = strtoupper(
        (string) ($_SERVER['REQUEST_METHOD'] ?? 'GET')
    );

    /*
    |--------------------------------------------------------------------------
    | 2. GET — List Projects or Retrieve One Project
    |--------------------------------------------------------------------------
    */

    if ($method === 'GET') {

        $id = projects_api_id($_GET['id'] ?? null);

        if (isset($_GET['id']) && $id === null) {
            projects_api_response(422, [
                'success' => false,
                'message' => 'A valid project ID is required.'
            ]);
        }

        /*
        |--------------------------------------------------------------------------
        | Retrieve One Project
        |--------------------------------------------------------------------------
        |
        | Explicitly select catalogue fields.
        | Pricing fields are excluded.
        |
        */

        if ($id !== null) {

            $stmt = $pdo->prepare(
                'SELECT
                    id,
                    title,
                    description,
                    domain,
                    project_type,
                    difficulty_level,
                    technologies,
                    status,
                    is_featured,
                    package_path,
                    created_at,
                    updated_at
                 FROM project_catalogue
                 WHERE id = :id
                 LIMIT 1'
            );

            $stmt->execute([
                'id' => $id
            ]);

            $project = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!$project) {
                projects_api_response(404, [
                    'success' => false,
                    'message' => 'Project not found.'
                ]);
            }

            projects_api_response(200, [
                'success' => true,
                'project' => $project
            ]);
        }

        /*
        |--------------------------------------------------------------------------
        | Read Filters
        |--------------------------------------------------------------------------
        */

        $search = trim(
            (string) ($_GET['search'] ?? '')
        );

        $domain = trim(
            (string) ($_GET['domain'] ?? '')
        );

        $type = strtolower(
            trim((string) ($_GET['type'] ?? ''))
        );

        $difficulty = strtolower(
            trim((string) ($_GET['difficulty'] ?? ''))
        );

        $status = strtolower(
            trim((string) ($_GET['status'] ?? ''))
        );

        /*
        |--------------------------------------------------------------------------
        | Validate Filters
        |--------------------------------------------------------------------------
        */

        if (strlen($search) > 200) {
            projects_api_response(422, [
                'success' => false,
                'message' => 'Search text must be 200 characters or fewer.'
            ]);
        }

        if (strlen($domain) > 150) {
            projects_api_response(422, [
                'success' => false,
                'message' => 'Invalid domain filter.'
            ]);
        }

        if (
            $type !== '' &&
            !in_array($type, ['mini', 'major'], true)
        ) {
            projects_api_response(422, [
                'success' => false,
                'message' => 'Invalid project type filter.'
            ]);
        }

        if (
            $difficulty !== '' &&
            !in_array(
                $difficulty,
                ['beginner', 'intermediate', 'advanced'],
                true
            )
        ) {
            projects_api_response(422, [
                'success' => false,
                'message' => 'Invalid difficulty level filter.'
            ]);
        }

        /*
        |--------------------------------------------------------------------------
        | Prevent Simultaneous Type and Difficulty Filters
        |--------------------------------------------------------------------------
        */

        if ($type !== '' && $difficulty !== '') {
            projects_api_response(422, [
                'success' => false,
                'message' => 'Filter by project type or difficulty level, not both.'
            ]);
        }

        if (
            $status !== '' &&
            !in_array($status, ['draft', 'published'], true)
        ) {
            projects_api_response(422, [
                'success' => false,
                'message' => 'Invalid project status filter.'
            ]);
        }

        /*
        |--------------------------------------------------------------------------
        | Build Project Query
        |--------------------------------------------------------------------------
        */

        $where = [];
        $params = [];

        if ($search !== '') {

            $where[] = '(
                title LIKE ?
                OR description LIKE ?
                OR technologies LIKE ?
            )';

            $term = '%' . $search . '%';

            $params[] = $term;
            $params[] = $term;
            $params[] = $term;
        }

        if ($domain !== '') {
            $where[] = 'domain = ?';
            $params[] = $domain;
        }

        if ($type !== '') {
            $where[] = 'project_type = ?';
            $params[] = $type;
        }

        if ($difficulty !== '') {
            $where[] = 'difficulty_level = ?';
            $params[] = $difficulty;
        }

        if ($status !== '') {
            $where[] = 'status = ?';
            $params[] = $status;
        }

        /*
        |--------------------------------------------------------------------------
        | Retrieve Catalogue Projects
        |--------------------------------------------------------------------------
        |
        | Pricing columns are intentionally not selected.
        |
        */

        $sql = 'SELECT
                    id,
                    title,
                    description,
                    domain,
                    project_type,
                    difficulty_level,
                    technologies,
                    status,
                    is_featured,
                    package_path,
                    created_at,
                    updated_at
                FROM project_catalogue';

        if (!empty($where)) {
            $sql .= ' WHERE ' . implode(' AND ', $where);
        }

        $sql .= ' ORDER BY created_at DESC, id DESC';

        $stmt = $pdo->prepare($sql);

        $stmt->execute($params);

        $projects = $stmt->fetchAll(PDO::FETCH_ASSOC);

        /*
        |--------------------------------------------------------------------------
        | Calculate Summary Metrics
        |--------------------------------------------------------------------------
        |
        | Metrics are calculated across the complete catalogue,
        | independently of selected filters.
        |
        */

        $summaryStmt = $pdo->query(
            "SELECT
                COUNT(*) AS total,

                COALESCE(
                    SUM(
                        CASE
                            WHEN status = 'published' THEN 1
                            ELSE 0
                        END
                    ),
                    0
                ) AS published,

                COALESCE(
                    SUM(
                        CASE
                            WHEN project_type = 'mini' THEN 1
                            ELSE 0
                        END
                    ),
                    0
                ) AS mini,

                COALESCE(
                    SUM(
                        CASE
                            WHEN project_type = 'major' THEN 1
                            ELSE 0
                        END
                    ),
                    0
                ) AS major,

                COALESCE(
                    SUM(
                        CASE
                            WHEN difficulty_level = 'beginner' THEN 1
                            ELSE 0
                        END
                    ),
                    0
                ) AS beginner,

                COALESCE(
                    SUM(
                        CASE
                            WHEN difficulty_level = 'intermediate' THEN 1
                            ELSE 0
                        END
                    ),
                    0
                ) AS intermediate,

                COALESCE(
                    SUM(
                        CASE
                            WHEN difficulty_level = 'advanced' THEN 1
                            ELSE 0
                        END
                    ),
                    0
                ) AS advanced

             FROM project_catalogue"
        );

        $summary = $summaryStmt->fetch(PDO::FETCH_ASSOC) ?: [];

        /*
        |--------------------------------------------------------------------------
        | Return Project List and Summary
        |--------------------------------------------------------------------------
        */

        projects_api_response(200, [
            'success' => true,

            'projects' => $projects,

            'summary' => [
                'total' => (int) ($summary['total'] ?? 0),

                'published' => (int) ($summary['published'] ?? 0),

                'mini' => (int) ($summary['mini'] ?? 0),

                'major' => (int) ($summary['major'] ?? 0),

                'beginner' => (int) ($summary['beginner'] ?? 0),

                'intermediate' => (int) ($summary['intermediate'] ?? 0),

                'advanced' => (int) ($summary['advanced'] ?? 0)
            ]
        ]);
    }

    /*
    |--------------------------------------------------------------------------
    | 3. Only GET and POST Are Supported
    |--------------------------------------------------------------------------
    */

    if ($method !== 'POST') {
        header('Allow: GET, POST');

        projects_api_response(405, [
            'success' => false,
            'message' => 'Method not allowed.'
        ]);
    }

    /*
    |--------------------------------------------------------------------------
    | 4. POST — JSON Management Actions
    |--------------------------------------------------------------------------
    |
    | Create and update are handled by project-upload.php.
    |
    */

    $data = catalogue_input();

    $action = strtolower(
        catalogue_text($data['action'] ?? '', 30)
    );

    /*
    |--------------------------------------------------------------------------
    | Reject Create and Update on This Endpoint
    |--------------------------------------------------------------------------
    */

    if (in_array($action, ['create', 'update'], true)) {
        projects_api_response(400, [
            'success' => false,
            'message' => 'Use project-upload.php for project creation and updates.'
        ]);
    }

    /*
    |--------------------------------------------------------------------------
    | 5. Validate ID
    |--------------------------------------------------------------------------
    */

    $id = projects_api_id($data['id'] ?? null);

    if ($id === null) {
        projects_api_response(422, [
            'success' => false,
            'message' => 'A valid project ID is required.'
        ]);
    }

    /*
    |--------------------------------------------------------------------------
    | 6. Publish or Unpublish
    |--------------------------------------------------------------------------
    */

    if ($action === 'publish' || $action === 'unpublish') {

        $newStatus = ($action === 'publish')
            ? 'published'
            : 'draft';

        $stmt = $pdo->prepare(
            'UPDATE project_catalogue
             SET status = :status
             WHERE id = :id'
        );

        $stmt->execute([
            'status' => $newStatus,
            'id' => $id
        ]);

        if ($stmt->rowCount() === 0) {

            /*
            |--------------------------------------------------------------------------
            | Check Whether Project Exists
            |--------------------------------------------------------------------------
            |
            | rowCount() may return zero when the project already
            | has the requested status.
            |
            */

            $check = $pdo->prepare(
                'SELECT id, status
                 FROM project_catalogue
                 WHERE id = :id
                 LIMIT 1'
            );

            $check->execute([
                'id' => $id
            ]);

            $existing = $check->fetch(PDO::FETCH_ASSOC);

            if (!$existing) {
                projects_api_response(404, [
                    'success' => false,
                    'message' => 'Project not found.'
                ]);
            }
        }

        projects_api_response(200, [
            'success' => true,

            'message' => $newStatus === 'published'
                ? 'Project published successfully.'
                : 'Project moved to drafts successfully.',

            'id' => $id,

            'status' => $newStatus
        ]);
    }

    /*
    |--------------------------------------------------------------------------
    | 7. Delete Project
    |--------------------------------------------------------------------------
    */

   /*
|--------------------------------------------------------------------------
| 7. Delete Project Safely
|--------------------------------------------------------------------------
| If learning content references this project, move it to Draft.
| Otherwise, permanently delete it.
|--------------------------------------------------------------------------
*/

if ($action === 'delete') {

    /*
    |--------------------------------------------------------------------------
    | Check Learning Content Dependencies
    |--------------------------------------------------------------------------
    */

    $dependencyStmt = $pdo->prepare(
        'SELECT COUNT(*)
         FROM learning_content_packages
         WHERE catalogue_project_id = :project_id'
    );

    $dependencyStmt->execute([
        'project_id' => $id
    ]);

    $dependencyCount = (int) $dependencyStmt->fetchColumn();

    /*
    |--------------------------------------------------------------------------
    | Preserve Projects Used By Learning Content
    |--------------------------------------------------------------------------
    */

    if ($dependencyCount > 0) {

        $updateStmt = $pdo->prepare(
            "UPDATE project_catalogue
             SET status = 'draft'
             WHERE id = :id"
        );

        $updateStmt->execute([
            'id' => $id
        ]);

        projects_api_response(200, [
            'success' => true,
            'message' => 'This project is used by learning content and has been moved to Draft instead of permanently deleted.',
            'id' => $id,
            'status' => 'draft',
            'preserved_learning_packages' => $dependencyCount
        ]);
    }

    /*
    |--------------------------------------------------------------------------
    | Permanently Delete Unreferenced Project
    |--------------------------------------------------------------------------
    */

    $stmt = $pdo->prepare(
        'DELETE FROM project_catalogue
         WHERE id = :id'
    );

    $stmt->execute([
        'id' => $id
    ]);

    if ($stmt->rowCount() === 0) {

        projects_api_response(404, [
            'success' => false,
            'message' => 'Project not found or already deleted.'
        ]);
    }

    projects_api_response(200, [
        'success' => true,
        'message' => 'Project deleted successfully.',
        'id' => $id
    ]);
}
    /*
    |--------------------------------------------------------------------------
    | 8. Unknown Action
    |--------------------------------------------------------------------------
    */

    projects_api_response(400, [
        'success' => false,
        'message' => 'Unknown action.'
    ]);

} catch (Throwable $e) {

    /*
    |--------------------------------------------------------------------------
    | Log Error
    |--------------------------------------------------------------------------
    */

    error_log(
        '[Foundev Projects API] '
        . get_class($e)
        . ': '
        . $e->getMessage()
        . ' in '
        . $e->getFile()
        . ':'
        . $e->getLine()
    );

    projects_api_response(500, [
        'success' => false,
        'message' => 'A server error occurred while processing projects. Check the PHP error log.'
    ]);
}
