
<?php


/*
|--------------------------------------------------------------------------
| Foundev — Learning Content Approval API
| File: backend/api/admin/learning-content-approve.php
|--------------------------------------------------------------------------
| Method: POST application/json
| Required: project_id, package_id
| Requires: learning_content_packages.validation_report_json
|--------------------------------------------------------------------------
*/

ini_set('display_errors', '0');
ini_set('display_startup_errors', '0');
ini_set('log_errors', '1');
error_reporting(E_ALL);

require_once __DIR__ . '/project-catalogue-helper.php';

function lca_respond(array $payload, int $status = 200): void
{
    catalogue_response($payload, $status);
    exit;
}

function lca_columns(PDO $pdo, string $table): array
{
    // The table name is a fixed internal constant at every call site.
    $stmt = $pdo->query("SHOW COLUMNS FROM `{$table}`");
    $columns = [];

    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $columns[$row['Field']] = true;
    }

    return $columns;
}

function lca_validation_passed(?string $json): bool
{
    if ($json === null || trim($json) === '') {
        return false;
    }

    $report = json_decode($json, true);

    return is_array($report)
        && ($report['validation_passed'] ?? false) === true;
}

try {
    if (strtoupper($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
        header('Allow: POST');
        lca_respond([
            'success' => false,
            'message' => 'Method not allowed.',
        ], 405);
    }

    if (!isset($pdo) || !($pdo instanceof PDO)) {
        lca_respond([
            'success' => false,
            'message' => 'Database connection is unavailable.',
        ], 500);
    }

    // Uses the existing Foundev super-admin authentication.
    $admin = catalogue_require_admin($pdo);

    $body = json_decode(
        file_get_contents('php://input') ?: '',
        true
    );

    if (!is_array($body)) {
        lca_respond([
            'success' => false,
            'message' => 'A valid JSON request body is required.',
        ], 400);
    }

    $projectId = filter_var(
        $body['project_id'] ?? null,
        FILTER_VALIDATE_INT
    );

    $packageId = filter_var(
        $body['package_id'] ?? null,
        FILTER_VALIDATE_INT
    );

    if (!$projectId || $projectId < 1 || !$packageId || $packageId < 1) {
        lca_respond([
            'success' => false,
            'message' => 'Valid project_id and package_id values are required.',
        ], 422);
    }

    $columns = lca_columns($pdo, 'learning_content_packages');

    foreach ([
        'id',
        'catalogue_project_id',
        'status',
        'validation_report_json',
        'reviewed_at'
    ] as $requiredColumn) {
        if (!isset($columns[$requiredColumn])) {
            throw new RuntimeException(
                "Required database column is missing: {$requiredColumn}"
            );
        }
    }

    $pdo->beginTransaction();

    $stmt = $pdo->prepare(
        'SELECT
            id,
            catalogue_project_id,
            status,
            validation_report_json
         FROM learning_content_packages
         WHERE id = :package_id
           AND catalogue_project_id = :project_id
         LIMIT 1
         FOR UPDATE'
    );

    $stmt->execute([
        'package_id' => $packageId,
        'project_id' => $projectId,
    ]);

    $package = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$package) {
        $pdo->rollBack();

        lca_respond([
            'success' => false,
            'message' => 'The package does not belong to this catalogue project.',
        ], 404);
    }

    $status = strtolower((string) $package['status']);

    if ($status === 'published') {
        $pdo->rollBack();

        lca_respond([
            'success' => false,
            'message' => 'This package is already published.',
        ], 409);
    }

    if ($status === 'approved') {
        $pdo->rollBack();

        lca_respond([
            'success' => true,
            'message' => 'This package has already been approved.',
            'package_id' => (int) $packageId,
            'status' => 'approved',
        ]);
    }

    if (!lca_validation_passed(
        $package['validation_report_json'] ?? null
    )) {
        $pdo->rollBack();

        lca_respond([
            'success' => false,
            'message' =>
                'Approval denied. The saved validation report must have validation_passed set to true.',
        ], 422);
    }

    $updates = [
        'status = :status',
        'reviewed_at = CURRENT_TIMESTAMP',
    ];

    $params = [
        'status' => 'approved',
        'package_id' => $packageId,
        'project_id' => $projectId,
    ];

    // Support optional reviewer columns without requiring a schema change.
    if (isset($columns['reviewed_by_admin_id'])) {
        $adminId = is_array($admin)
            ? ($admin['id'] ?? $admin['admin_id'] ?? null)
            : null;

        if ($adminId !== null) {
            $updates[] = 'reviewed_by_admin_id = :reviewed_by';
            $params['reviewed_by'] = (int) $adminId;
        }
    }

    $sql = 'UPDATE learning_content_packages
            SET ' . implode(', ', $updates) . '
            WHERE id = :package_id
              AND catalogue_project_id = :project_id';

    $update = $pdo->prepare($sql);
    $update->execute($params);

    if ($update->rowCount() < 1) {
        // The row may be unchanged only if its state changed concurrently.
        $check = $pdo->prepare(
            'SELECT status
             FROM learning_content_packages
             WHERE id = :package_id
               AND catalogue_project_id = :project_id'
        );

        $check->execute([
            'package_id' => $packageId,
            'project_id' => $projectId,
        ]);

        if ($check->fetchColumn() !== 'approved') {
            throw new RuntimeException(
                'The package approval update could not be confirmed.'
            );
        }
    }

    $pdo->commit();

    lca_respond([
        'success' => true,
        'message' => 'Learning content approved successfully.',
        'project_id' => (int) $projectId,
        'package_id' => (int) $packageId,
        'status' => 'approved',
    ]);

} catch (Throwable $e) {
    if (isset($pdo) && $pdo instanceof PDO && $pdo->inTransaction()) {
        $pdo->rollBack();
    }

    error_log(
        '[Foundev Learning Content Approval] '
        . get_class($e) . ': ' . $e->getMessage()
    );

    lca_respond([
        'success' => false,
        'message' => 'A server error occurred while approving the package.',
    ], 500);
}
