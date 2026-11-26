
<?php

/*
|--------------------------------------------------------------------------
| Foundev — Learning Content API
| File: backend/api/admin/learning-content.php
|--------------------------------------------------------------------------
|
| Method:
|   GET
|
| Purpose:
|   Return catalogue projects and their latest learning-content package.
|
| Authentication:
|   Existing Foundev Super Admin session.
|
| Database:
|   foundev_db
|
| Tables:
|   project_catalogue
|   learning_content_packages
|
*/

ini_set('display_errors', '0');
ini_set('display_startup_errors', '0');
ini_set('log_errors', '1');
error_reporting(E_ALL);

require_once __DIR__ . '/project-catalogue-helper.php';

/*
|--------------------------------------------------------------------------
| JSON response helper
|--------------------------------------------------------------------------
*/

function lc_api_respond(array $payload, int $status = 200): void
{
    catalogue_response($payload, $status);
    exit;
}

/*
|--------------------------------------------------------------------------
| Status labels
|--------------------------------------------------------------------------
*/

function lc_api_status_label(?string $status): string
{
    $labels = [
        'not_uploaded'     => 'Not uploaded',
        'uploaded'         => 'Uploaded',
        'validating'       => 'Validating',
        'validation_failed'=> 'Validation failed',
        'validated'        => 'Validated',
        'in_review'        => 'Under review',
        'approved'         => 'Approved',
        'published'        => 'Published',
        'rejected'         => 'Rejected',
        'archived'         => 'Archived',
    ];

    if ($status === null || $status === '') {
        return $labels['not_uploaded'];
    }

    return $labels[$status] ?? 'Unknown';
}

/*
|--------------------------------------------------------------------------
| Decode stored JSON safely
|--------------------------------------------------------------------------
*/

function lc_api_decode_json(?string $value): ?array
{
    if ($value === null || trim($value) === '') {
        return null;
    }

    $decoded = json_decode($value, true);

    if (json_last_error() !== JSON_ERROR_NONE || !is_array($decoded)) {
        return null;
    }

    return $decoded;
}

/*
|--------------------------------------------------------------------------
| Main request
|--------------------------------------------------------------------------
*/

try {
    /*
    |--------------------------------------------------------------------------
    | 1. Validate HTTP method
    |--------------------------------------------------------------------------
    */

    $method = strtoupper(
        (string) ($_SERVER['REQUEST_METHOD'] ?? 'GET')
    );

    if ($method !== 'GET') {
        header('Allow: GET');

        lc_api_respond([
            'success' => false,
            'message' => 'Method not allowed.',
        ], 405);
    }

    /*
    |--------------------------------------------------------------------------
    | 2. Verify database connection and administrator
    |--------------------------------------------------------------------------
    */

    if (!isset($pdo) || !($pdo instanceof PDO)) {
        lc_api_respond([
            'success' => false,
            'message' => 'Database connection is unavailable.',
        ], 500);
    }

    $admin = catalogue_require_admin($pdo);

    /*
    |--------------------------------------------------------------------------
    | 3. Fetch each catalogue project and its latest package
    |--------------------------------------------------------------------------
    |
    | Latest package:
    |   Highest version_number, then highest id.
    |
    | Projects without packages are still returned.
    |
    */

    $sql = "
        SELECT
            pc.id AS catalogue_id,
            pc.title,
            pc.description,
            pc.domain,
            pc.project_type,
            pc.technologies,
            pc.status AS catalogue_status,
            pc.created_at AS catalogue_created_at,

            lcp.id AS package_id,
            lcp.version_number AS package_version,
            lcp.original_filename,
            lcp.storage_path,
            lcp.status AS package_status,
            lcp.manifest_json,
            lcp.validation_report_json,
            lcp.review_notes,
            lcp.uploaded_at,
            lcp.reviewed_at,
            lcp.published_at,
            lcp.created_at AS package_created_at,
            lcp.updated_at AS package_updated_at

        FROM project_catalogue AS pc

        LEFT JOIN learning_content_packages AS lcp
            ON lcp.id = (
                SELECT latest.id
                FROM learning_content_packages AS latest
                WHERE latest.catalogue_project_id = pc.id
                ORDER BY
                    latest.version_number DESC,
                    latest.id DESC
                LIMIT 1
            )

        ORDER BY
            pc.created_at DESC,
            pc.id DESC
    ";

    $stmt = $pdo->query($sql);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    /*
    |--------------------------------------------------------------------------
    | 4. Initialize summary counters
    |--------------------------------------------------------------------------
    */

    $summary = [
        'total_projects'    => 0,
        'not_uploaded'      => 0,
        'uploaded'          => 0,
        'validating'        => 0,
        'validation_failed' => 0,
        'validated'         => 0,
        'in_review'         => 0,
        'approved'          => 0,
        'published'         => 0,
        'rejected'          => 0,
        'archived'          => 0,
        'unknown'           => 0,
    ];

    $projects = [];

    /*
    |--------------------------------------------------------------------------
    | 5. Normalize project and package data
    |--------------------------------------------------------------------------
    */

    foreach ($rows as $row) {
        $packageId = $row['package_id'] !== null
            ? (int) $row['package_id']
            : null;

        $packageStatus = $row['package_status'] !== null
            ? (string) $row['package_status']
            : null;

        $effectiveStatus = $packageStatus ?? 'not_uploaded';

        $validationReport = lc_api_decode_json(
            $row['validation_report_json'] !== null
                ? (string) $row['validation_report_json']
                : null
        );

        /*
         * Do not return the full manifest or ZIP storage path here.
         * The review endpoint can return the curriculum to authorized
         * administrators when they open a specific package.
         */

        $package = null;

        if ($packageId !== null) {
            $package = [
                'id' => $packageId,

                'version_number' => (int) (
                    $row['package_version'] ?? 1
                ),

                'original_filename' => (string) (
                    $row['original_filename'] ?? ''
                ),

                'status' => $packageStatus,

                'status_label' => lc_api_status_label(
                    $packageStatus
                ),

                'has_manifest' => (
                    $row['manifest_json'] !== null
                    && trim((string) $row['manifest_json']) !== ''
                ),

                'validation_report' => $validationReport,

                'review_notes' => $row['review_notes'] !== null
                    ? (string) $row['review_notes']
                    : null,

                'uploaded_at' => $row['uploaded_at'],
                'reviewed_at' => $row['reviewed_at'],
                'published_at' => $row['published_at'],
                'created_at' => $row['package_created_at'],
                'updated_at' => $row['package_updated_at'],
            ];
        }

        $projects[] = [
            'catalogue_id' => (int) $row['catalogue_id'],

            'title' => (string) $row['title'],

            'description' => (string) (
                $row['description'] ?? ''
            ),

            'domain' => (string) (
                $row['domain'] ?? ''
            ),

            'project_type' => (string) (
                $row['project_type'] ?? ''
            ),

            'technologies' => $row['technologies'],

            'catalogue_status' => (string) (
                $row['catalogue_status'] ?? ''
            ),

            'catalogue_created_at' => $row['catalogue_created_at'],

            'package_id' => $packageId,

            'learning_content_status' => $effectiveStatus,

            'learning_content_label' => lc_api_status_label(
                $effectiveStatus
            ),

            'learning_content_available' => $packageId !== null,

            'package' => $package,
        ];

        /*
         * Count one latest-package status per catalogue project.
         */

        $summary['total_projects']++;

        if (array_key_exists($effectiveStatus, $summary)) {
            $summary[$effectiveStatus]++;
        } else {
            $summary['unknown']++;
        }
    }

    /*
    |--------------------------------------------------------------------------
    | 6. Return successful JSON response
    |--------------------------------------------------------------------------
    */

    lc_api_respond([
        'success' => true,

        'message' => 'Learning content projects retrieved successfully.',

        'projects' => $projects,

        'summary' => $summary,

        'meta' => [
            'total' => count($projects),
            'returned' => count($projects),
        ],
    ], 200);

} catch (Throwable $e) {
    /*
     * Log technical details server-side only.
     */

    error_log(
        '[Foundev Learning Content API] '
        . get_class($e)
        . ': '
        . substr($e->getMessage(), 0, 1000)
    );

    lc_api_respond([
        'success' => false,
        'message' => 'A server error occurred while loading learning content.',
    ], 500);
}
