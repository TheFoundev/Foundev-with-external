
<?php
/**
 * Foundev — Super Admin Institute Project Access API
 *
 * File: backend/api/admin/institute-project-access.php
 *
 * GET:
 *   ?action=bootstrap
 *   ?action=details&institution_id=123
 *
 * POST JSON:
 *   {
 *     "action": "save",
 *     "institution_id": 123,
 *     "project_ids": [1, 2, 3]
 *   }
 *
 * Database:
 *   institute_applications
 *   project_catalogue
 *   institute_project_access
 */

ini_set('display_errors', '0');
ini_set('display_startup_errors', '0');
ini_set('log_errors', '1');

error_reporting(E_ALL);

require_once __DIR__ . '/project-catalogue-helper.php';

/* =========================================================
   RESPONSE
========================================================= */

function institute_access_response(int $status, array $body): void
{
    catalogue_response($body, $status);
}

/* =========================================================
   VALIDATE POSITIVE INTEGER
========================================================= */

function institute_access_id($value): ?int
{
    $id = filter_var($value, FILTER_VALIDATE_INT);

    if ($id === false || $id === null || $id < 1) {
        return null;
    }

    return (int) $id;
}

/* =========================================================
   VERIFY APPROVED INSTITUTION
========================================================= */

function institute_access_get_institution(PDO $pdo, int $institutionId): ?array
{
    $stmt = $pdo->prepare(
        "SELECT
            id,
            official_name,
            display_name,
            institution_type,
            official_email,
            status
         FROM institute_applications
         WHERE id = :id
           AND status = 'approved'
         LIMIT 1"
    );

    $stmt->execute([
        'id' => $institutionId
    ]);

    $institution = $stmt->fetch(PDO::FETCH_ASSOC);

    return $institution ?: null;
}

/* =========================================================
   GET PUBLISHED PROJECTS
========================================================= */

function institute_access_get_projects(PDO $pdo): array
{
    $stmt = $pdo->query(
        "SELECT
            id,
            title,
            description,
            domain,
            project_type,
            difficulty_level,
            status,
            is_featured
         FROM project_catalogue
         WHERE status = 'published'
         ORDER BY created_at DESC, id DESC"
    );

    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

/* =========================================================
   MAIN API
========================================================= */

try {

    /* -----------------------------------------------------
       1. DATABASE AND AUTHENTICATION
    ----------------------------------------------------- */

    if (!isset($pdo) || !($pdo instanceof PDO)) {
        institute_access_response(500, [
            'success' => false,
            'message' => 'Database connection is unavailable.'
        ]);
    }

    // Uses the existing Foundev Super Admin session.
    catalogue_require_admin($pdo);

    $method = strtoupper(
        (string) ($_SERVER['REQUEST_METHOD'] ?? 'GET')
    );

    /* -----------------------------------------------------
       2. GET REQUESTS
    ----------------------------------------------------- */

    if ($method === 'GET') {

        $action = strtolower(
            trim((string) ($_GET['action'] ?? ''))
        );

        /* -------------------------------------------------
           BOOTSTRAP
        ------------------------------------------------- */

        if ($action === 'bootstrap') {

            // Approved institutions only.
            $institutionStmt = $pdo->query(
                "SELECT
                    id,
                    official_name,
                    display_name,
                    institution_type,
                    official_email,
                    status
                 FROM institute_applications
                 WHERE status = 'approved'
                 ORDER BY display_name ASC, official_name ASC"
            );

            $institutions = $institutionStmt->fetchAll(
                PDO::FETCH_ASSOC
            );

            // Published projects only.
            $projects = institute_access_get_projects($pdo);

            // Count active assignment records.
            $assignmentStmt = $pdo->query(
                "SELECT COUNT(*)
                 FROM institute_project_access
                 WHERE is_active = 1"
            );

            $totalAssignments = (int) $assignmentStmt->fetchColumn();

            institute_access_response(200, [
                'success' => true,

                'data' => [
                    'institutions' => $institutions,

                    'projects' => $projects,

                    'summary' => [
                        'total_institutions' => count($institutions),
                        'total_projects' => count($projects),
                        'total_assignments' => $totalAssignments
                    ]
                ]
            ]);
        }

        /* -------------------------------------------------
           INSTITUTION DETAILS
        ------------------------------------------------- */

        if ($action === 'details') {

            $institutionId = institute_access_id(
                $_GET['institution_id'] ?? null
            );

            if ($institutionId === null) {
                institute_access_response(422, [
                    'success' => false,
                    'message' => 'A valid institution ID is required.'
                ]);
            }

            $institution = institute_access_get_institution(
                $pdo,
                $institutionId
            );

            if ($institution === null) {
                institute_access_response(404, [
                    'success' => false,
                    'message' => 'Approved institution not found.'
                ]);
            }

            $projects = institute_access_get_projects($pdo);

            // Return only active assignments.
            $assignmentStmt = $pdo->prepare(
                "SELECT
                    id,
                    institution_id,
                    project_id,
                    is_active,
                    assigned_at,
                    updated_at
                 FROM institute_project_access
                 WHERE institution_id = :institution_id
                   AND is_active = 1
                 ORDER BY project_id ASC"
            );

            $assignmentStmt->execute([
                'institution_id' => $institutionId
            ]);

            $assignments = $assignmentStmt->fetchAll(
                PDO::FETCH_ASSOC
            );

            institute_access_response(200, [
                'success' => true,

                'data' => [
                    'institution' => $institution,
                    'projects' => $projects,
                    'assignments' => $assignments
                ]
            ]);
        }

        institute_access_response(400, [
            'success' => false,
            'message' => 'Unknown institute project access action.'
        ]);
    }

    /* -----------------------------------------------------
       3. ONLY GET AND POST ARE SUPPORTED
    ----------------------------------------------------- */

    if ($method !== 'POST') {

        header('Allow: GET, POST');

        institute_access_response(405, [
            'success' => false,
            'message' => 'Method not allowed.'
        ]);
    }

    /* -----------------------------------------------------
       4. READ POST INPUT
    ----------------------------------------------------- */

    $data = catalogue_input();

    $action = strtolower(
        catalogue_text($data['action'] ?? '', 30)
    );

    if ($action !== 'save') {
        institute_access_response(400, [
            'success' => false,
            'message' => 'Unknown institute project access action.'
        ]);
    }

    /* -----------------------------------------------------
       5. VALIDATE INSTITUTION
    ----------------------------------------------------- */

    $institutionId = institute_access_id(
        $data['institution_id'] ?? null
    );

    if ($institutionId === null) {
        institute_access_response(422, [
            'success' => false,
            'message' => 'A valid institution ID is required.'
        ]);
    }

    $institution = institute_access_get_institution(
        $pdo,
        $institutionId
    );

    if ($institution === null) {
        institute_access_response(404, [
            'success' => false,
            'message' => 'Approved institution not found.'
        ]);
    }

    /* -----------------------------------------------------
       6. VALIDATE PROJECT IDS
    ----------------------------------------------------- */

    $projectIds = $data['project_ids'] ?? null;

    if (!is_array($projectIds)) {
        institute_access_response(422, [
            'success' => false,
            'message' => 'Project IDs must be supplied as an array.'
        ]);
    }

    if (count($projectIds) > 1000) {
        institute_access_response(422, [
            'success' => false,
            'message' => 'Too many projects were submitted.'
        ]);
    }

    $validatedProjectIds = [];

    foreach ($projectIds as $value) {

        $projectId = institute_access_id($value);

        if ($projectId === null) {
            institute_access_response(422, [
                'success' => false,
                'message' => 'One or more project IDs are invalid.'
            ]);
        }

        $validatedProjectIds[] = $projectId;
    }

    // Remove duplicate IDs.
    $validatedProjectIds = array_values(
        array_unique($validatedProjectIds)
    );

    /* -----------------------------------------------------
       7. VERIFY ALL PROJECTS ARE PUBLISHED
    ----------------------------------------------------- */

    if (!empty($validatedProjectIds)) {

        $placeholders = implode(
            ',',
            array_fill(0, count($validatedProjectIds), '?')
        );

        $projectCheck = $pdo->prepare(
            "SELECT id
             FROM project_catalogue
             WHERE status = 'published'
               AND id IN ($placeholders)"
        );

        $projectCheck->execute($validatedProjectIds);

        $validIds = array_map(
            'intval',
            $projectCheck->fetchAll(PDO::FETCH_COLUMN)
        );

        sort($validIds);

        $submittedIds = $validatedProjectIds;
        sort($submittedIds);

        if ($validIds !== $submittedIds) {
            institute_access_response(422, [
                'success' => false,
                'message' => 'One or more selected projects do not exist or are not published. Refresh the project list and try again.'
            ]);
        }
    }

    /* -----------------------------------------------------
       8. SAVE ASSIGNMENTS TRANSACTIONALLY
    ----------------------------------------------------- */

    $pdo->beginTransaction();

    try {

        /*
         * Deactivate existing assignments for this
         * institution only.
         *
         * Other institutions are never affected.
         */

        $deactivateStmt = $pdo->prepare(
            "UPDATE institute_project_access
             SET is_active = 0
             WHERE institution_id = :institution_id"
        );

        $deactivateStmt->execute([
            'institution_id' => $institutionId
        ]);

        /*
         * Activate or create the selected assignments.
         *
         * The unique key on:
         * (institution_id, project_id)
         *
         * prevents duplicate records.
         */

        if (!empty($validatedProjectIds)) {

            $insertStmt = $pdo->prepare(
                "INSERT INTO institute_project_access (
                    institution_id,
                    project_id,
                    is_active
                ) VALUES (
                    :institution_id,
                    :project_id,
                    1
                )
                ON DUPLICATE KEY UPDATE
                    is_active = 1"
            );

            foreach ($validatedProjectIds as $projectId) {

                $insertStmt->execute([
                    'institution_id' => $institutionId,
                    'project_id' => $projectId
                ]);
            }
        }

        $pdo->commit();

    } catch (Throwable $e) {

        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }

        throw $e;
    }

    /* -----------------------------------------------------
       9. RETURN SAVED ASSIGNMENTS
    ----------------------------------------------------- */

    $savedStmt = $pdo->prepare(
        "SELECT
            id,
            institution_id,
            project_id,
            is_active,
            assigned_at,
            updated_at
         FROM institute_project_access
         WHERE institution_id = :institution_id
           AND is_active = 1
         ORDER BY project_id ASC"
    );

    $savedStmt->execute([
        'institution_id' => $institutionId
    ]);

    $savedAssignments = $savedStmt->fetchAll(
        PDO::FETCH_ASSOC
    );

    institute_access_response(200, [
        'success' => true,

        'message' => 'Institution project access saved successfully.',

        'data' => [
            'institution_id' => $institutionId,
            'total_assigned' => count($savedAssignments),
            'assignments' => $savedAssignments
        ]
    ]);

} catch (Throwable $e) {

    /* -----------------------------------------------------
       10. LOG SERVER ERRORS
    ----------------------------------------------------- */

    error_log(
        '[Foundev Institute Project Access API] '
        . get_class($e)
        . ': '
        . $e->getMessage()
        . ' in '
        . $e->getFile()
        . ':'
        . $e->getLine()
    );

    institute_access_response(500, [
        'success' => false,
        'message' => 'A server error occurred while processing institute project access. Check the PHP error log.'
    ]);
}
