<?php

declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| Foundev — Learning Content Delete API
|--------------------------------------------------------------------------
| File: backend/api/admin/learning-content-delete.php
|
| Method: POST
| Input:  { "project_id": 123 }
|
| Deletes:
| - All learning-content package records for the catalogue project
| - Their associated ZIP files
|
| Preserves:
| - The original project_catalogue record
|--------------------------------------------------------------------------
*/

ini_set('display_errors', '0');
ini_set('display_startup_errors', '0');
ini_set('log_errors', '1');
error_reporting(E_ALL);

require_once __DIR__ . '/project-catalogue-helper.php';
require_once __DIR__ . '/../../lib/learning-package.php';

function lcd_response(array $payload, int $status = 200): void
{
    catalogue_response($payload, $status);
}

function lcd_fail(string $message, int $status = 422): void
{
    lcd_response([
        'success' => false,
        'message' => $message
    ], $status);
}

try {
    // 1. Validate request method.

    if (strtoupper($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
        header('Allow: POST');
        lcd_fail('Method not allowed.', 405);
    }

    // 2. Verify database connection.

    if (!isset($pdo) || !($pdo instanceof PDO)) {
        lcd_fail('Database connection is unavailable.', 500);
    }

    // 3. Authenticate Super Admin.

    $admin = catalogue_require_admin($pdo);

    // 4. Read and validate JSON input.

    $input = json_decode(
        file_get_contents('php://input'),
        true
    );

    if (!is_array($input)) {
        lcd_fail('Invalid request data.');
    }

    $projectId = filter_var(
        $input['project_id'] ?? null,
        FILTER_VALIDATE_INT
    );

    if ($projectId === false || $projectId === null || $projectId < 1) {
        lcd_fail('A valid project ID is required.');
    }

    // 5. Resolve the private ZIP storage directory.

    $projectRoot = dirname(__DIR__, 3);

    // 6. Start transaction and lock the project.

    $pdo->beginTransaction();

    $projectStmt = $pdo->prepare(
        'SELECT id, title
         FROM project_catalogue
         WHERE id = :id
         LIMIT 1
         FOR UPDATE'
    );

    $projectStmt->execute([
        'id' => $projectId
    ]);

    $project = $projectStmt->fetch(PDO::FETCH_ASSOC);

    if (!$project) {
        $pdo->rollBack();
        lcd_fail('The selected catalogue project does not exist.', 404);
    }

    // 7. Retrieve every package version belonging to this project.

    $packageStmt = $pdo->prepare(
        'SELECT id, storage_path, extracted_path
         FROM learning_content_packages
         WHERE catalogue_project_id = :project_id
         FOR UPDATE'
    );

    $packageStmt->execute([
        'project_id' => $projectId
    ]);

    $packages = $packageStmt->fetchAll(PDO::FETCH_ASSOC);

    if (!$packages) {
        $pdo->rollBack();

        lcd_fail(
            'This project does not have any learning content to delete.',
            404
        );
    }

    // 8. Validate all stored paths before deleting database records.

    $filesToDelete = [];

    $expectedPrefix = 'storage/learning-content-packages/';

    foreach ($packages as $package) {
        $relativePath = str_replace(
            '\\',
            '/',
            (string) ($package['storage_path'] ?? '')
        );

        if (str_starts_with($relativePath, 'private://')) {
            $absolutePath = foundev_package_path($relativePath);
            if (is_file($absolutePath)) $filesToDelete[] = $absolutePath;
            $extractedPath = (string) ($package['extracted_path'] ?? '');
            if ($extractedPath !== '') {
                $directory = foundev_package_path($extractedPath);
                if (is_dir($directory)) $filesToDelete[] = $directory;
            }
            continue;
        }

        if (!str_starts_with($relativePath, $expectedPrefix)) {
            throw new RuntimeException(
                'A package contains an invalid storage path. No records were deleted.'
            );
        }

        $filename = substr($relativePath, strlen($expectedPrefix));

        // Only generated ZIP filenames are accepted.
        if (
            $filename === ''
            || basename($filename) !== $filename
            || !preg_match('/^[a-f0-9]{48}\.zip$/i', $filename)
        ) {
            throw new RuntimeException(
                'A package contains an unsafe storage filename. No records were deleted.'
            );
        }

        $storageRealPath = realpath($projectRoot . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'learning-content-packages');
        if ($storageRealPath === false) continue;
        $absolutePath = $storageRealPath
            . DIRECTORY_SEPARATOR
            . $filename;

        if (is_file($absolutePath)) {
            $realFilePath = realpath($absolutePath);

            $allowedPrefix = $storageRealPath
                . DIRECTORY_SEPARATOR;

            if (
                $realFilePath === false
                || strncasecmp(
                    $realFilePath,
                    $allowedPrefix,
                    strlen($allowedPrefix)
                ) !== 0
            ) {
                throw new RuntimeException(
                    'A package file is outside the permitted storage directory.'
                );
            }

            $filesToDelete[] = $realFilePath;
        }
    }

    // 9. Delete package records only.
    // The project_catalogue record is never deleted here.

    $deleteStmt = $pdo->prepare(
        'DELETE FROM learning_content_packages
         WHERE catalogue_project_id = :project_id'
    );

    $deleteStmt->execute([
        'project_id' => $projectId
    ]);

    $deletedPackages = $deleteStmt->rowCount();

    // 10. Commit database deletion.

    $pdo->commit();

    // 11. Remove ZIP files after successful database commit.

    $deletedFiles = 0;
    $failedFiles = 0;

    foreach ($filesToDelete as $filePath) {
        if (is_dir($filePath)) {
            foundev_safe_remove_tree($filePath);
            $deletedFiles++;
            continue;
        }
        if (!is_file($filePath)) {
            continue;
        }

        if (@unlink($filePath)) {
            $deletedFiles++;
        } else {
            $failedFiles++;

            error_log(
                '[Foundev Learning Content Delete] Could not remove ZIP: '
                . $filePath
            );
        }
    }

    // 12. Return result.

    lcd_response([
        'success' => true,
        'message' => $failedFiles > 0
            ? 'Learning content records were deleted, but some ZIP files could not be removed.'
            : 'All learning content packages were deleted successfully.',
        'project_id' => (int) $projectId,
        'project_title' => (string) $project['title'],
        'deleted_packages' => $deletedPackages,
        'deleted_files' => $deletedFiles,
        'failed_files' => $failedFiles
    ], 200);

} catch (Throwable $e) {

    if (isset($pdo) && $pdo instanceof PDO && $pdo->inTransaction()) {
        $pdo->rollBack();
    }

    error_log(
        '[Foundev Learning Content Delete API] '
        . get_class($e)
        . ': '
        . substr($e->getMessage(), 0, 1000)
    );

    lcd_fail(
        'The learning content could not be deleted. Check the PHP error log.',
        500
    );
}
