
<?php


/*
|--------------------------------------------------------------------------
| Foundev — Learning Content Publishing API
| File: backend/api/admin/learning-content-publish.php
|--------------------------------------------------------------------------
| Method: POST application/json
| Required: project_id, package_id
|--------------------------------------------------------------------------
*/

ini_set('display_errors', '0');
ini_set('display_startup_errors', '0');
ini_set('log_errors', '1');
error_reporting(E_ALL);

require_once __DIR__ . '/project-catalogue-helper.php';

function lcp_respond(array $payload, int $status = 200): void
{
    catalogue_response($payload, $status);
    exit;
}

function lcp_columns(PDO $pdo, string $table): array
{
    $stmt = $pdo->query("SHOW COLUMNS FROM `{$table}`");
    $columns = [];

    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $columns[$row['Field']] = true;
    }

    return $columns;
}

function lcp_validation_passed(?string $json): bool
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

        lcp_respond([
            'success' => false,
            'message' => 'Method not allowed.',
        ], 405);
    }

    if (!isset($pdo) || !($pdo instanceof PDO)) {
        lcp_respond([
            'success' => false,
            'message' => 'Database connection is unavailable.',
        ], 500);
    }

    catalogue_require_admin($pdo);

    $body = json_decode(
        file_get_contents('php://input') ?: '',
        true
    );

    if (!is_array($body)) {
        lcp_respond([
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
        lcp_respond([
            'success' => false,
            'message' => 'Valid project_id and package_id values are required.',
        ], 422);
    }

    $columns = lcp_columns($pdo, 'learning_content_packages');

    foreach ([
        'id',
        'catalogue_project_id',
        'status',
        'validation_report_json',
        'published_at'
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

        lcp_respond([
            'success' => false,
            'message' => 'The package does not belong to this catalogue project.',
        ], 404);
    }

    $status = strtolower((string) $package['status']);

    if ($status === 'published') {
        $pdo->rollBack();

        lcp_respond([
            'success' => true,
            'message' => 'This package is already published.',
            'project_id' => (int) $projectId,
            'package_id' => (int) $packageId,
            'status' => 'published',
        ]);
    }

    if ($status !== 'approved') {
        $pdo->rollBack();

        lcp_respond([
            'success' => false,
            'message' => 'The package must be approved before publishing.',
        ], 409);
    }

    if (!lcp_validation_passed(
        $package['validation_report_json'] ?? null
    )) {
        $pdo->rollBack();

        lcp_respond([
            'success' => false,
            'message' =>
                'Publishing denied. The saved validation report must have validation_passed set to true.',
        ], 422);
    }

    $updates = [
        'status = :status',
        'published_at = CURRENT_TIMESTAMP',
    ];

    $params = [
        'status' => 'published',
        'package_id' => $packageId,
        'project_id' => $projectId,
    ];

    // Optional publisher column, if present in the current schema.
    if (isset($columns['published_by_admin_id'])) {
        $updates[] = 'published_by_admin_id = :published_by';

        // The session is already authenticated above. If your schema
        // requires this field, wire the admin ID from your auth helper.
        $admin = null;
        // catalogue_require_admin() may return an admin record or null;
        // do not invent an ID if your helper does not expose one.
    }

    $sql = 'UPDATE learning_content_packages
            SET ' . implode(', ', $updates) . '
            WHERE id = :package_id
              AND catalogue_project_id = :project_id';

    // Avoid writing an optional publisher column without a real admin ID.
    if (isset($columns['published_by_admin_id'])) {
        $updates = [
            'status = :status',
            'published_at = CURRENT_TIMESTAMP',
        ];

        $sql = 'UPDATE learning_content_packages
                SET ' . implode(', ', $updates) . '
                WHERE id = :package_id
                  AND catalogue_project_id = :project_id';
    }

    $update = $pdo->prepare($sql);
    $update->execute($params);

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

    if ($check->fetchColumn() !== 'published') {
        throw new RuntimeException(
            'The package publishing update could not be confirmed.'
        );
    }

    $pdo->commit();

    lcp_respond([
        'success' => true,
        'message' => 'Learning content published successfully.',
        'project_id' => (int) $projectId,
        'package_id' => (int) $packageId,
        'status' => 'published',
    ]);

} catch (Throwable $e) {
    if (isset($pdo) && $pdo instanceof PDO && $pdo->inTransaction()) {
        $pdo->rollBack();
    }

    error_log(
        '[Foundev Learning Content Publish] '
        . get_class($e) . ': ' . $e->getMessage()
    );

    lcp_respond([
        'success' => false,
        'message' => 'A server error occurred while publishing the package.',
    ], 500);
}
