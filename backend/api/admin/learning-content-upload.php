<?php
declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| Foundev — Learning Content Upload API
|--------------------------------------------------------------------------
| File: backend/api/admin/learning-content-upload.php
|
| Method: POST multipart/form-data
| Required fields:
|   project_id       Existing project_catalogue.id
|   content_package  ZIP archive
|
| ZIP storage:
|   <project-root>/storage/learning-content-packages/
|
| Packages remain unpublished until explicitly reviewed and published.
|--------------------------------------------------------------------------
*/

ini_set('display_errors', '0');
ini_set('display_startup_errors', '0');
ini_set('log_errors', '1');
error_reporting(E_ALL);

require_once __DIR__ . '/project-catalogue-helper.php';
require_once __DIR__ . '/../../lib/learning-package.php';

/*
|--------------------------------------------------------------------------
| Response helpers
|--------------------------------------------------------------------------
*/

function lcu_response(int $status, array $body): void
{
    catalogue_response($body, $status);
}

function lcu_fail(string $message, int $status = 422): void
{
    lcu_response($status, [
        'success' => false,
        'message' => $message,
    ]);
}

/*
|--------------------------------------------------------------------------
| Database schema helper
|--------------------------------------------------------------------------
*/

function lcu_table_columns(PDO $pdo, string $table): array
{
    // Only fixed, internal table names should be passed here.
    $stmt = $pdo->query("SHOW COLUMNS FROM `{$table}`");
    $columns = [];

    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $columns[$row['Field']] = $row;
    }

    return $columns;
}

/*
|--------------------------------------------------------------------------
| ZIP validation
|--------------------------------------------------------------------------
*/

function lcu_validate_zip(string $temporaryPath): array
{
    if (!class_exists(ZipArchive::class)) {
        throw new RuntimeException(
            'PHP ZipArchive is unavailable. Enable the PHP zip extension.'
        );
    }

    $zip = new ZipArchive();
    $opened = $zip->open($temporaryPath, ZipArchive::CHECKCONS);

    if ($opened !== true) {
        throw new InvalidArgumentException(
            'The uploaded file is not a valid ZIP archive.'
        );
    }

    try {
        if ($zip->numFiles < 1) {
            throw new InvalidArgumentException(
                'The ZIP archive contains no files.'
            );
        }

        $maxEntries = filter_var(getenv('FOUNDEV_PACKAGE_MAX_ENTRIES') ?: 5000, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 100000]]) ?: 5000;
        $maxTotalBytes = filter_var(getenv('FOUNDEV_PACKAGE_MAX_TOTAL_BYTES') ?: (200 * 1024 * 1024), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) ?: (200 * 1024 * 1024);
        $maxRatio = filter_var(getenv('FOUNDEV_PACKAGE_MAX_COMPRESSION_RATIO') ?: 200, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 10000]]) ?: 200;
        if ($zip->numFiles > $maxEntries) {
            throw new InvalidArgumentException(
                'The ZIP contains too many entries. Maximum: ' . $maxEntries . '.'
            );
        }

        $totalUncompressed = 0;
        $hasReadableFile = false;
        $fileNames = [];

        for ($i = 0; $i < $zip->numFiles; $i++) {
            $stat = $zip->statIndex($i);

            if (!is_array($stat) || !isset($stat['name'])) {
                throw new InvalidArgumentException(
                    'The ZIP contains an unreadable entry.'
                );
            }

            $opsys = 0;
            $externalAttributes = 0;
            if ($zip->getExternalAttributesIndex($i, $opsys, $externalAttributes)) {
                $entryType = ($externalAttributes >> 16) & 0170000;
                if ($entryType === 0120000) {
                    throw new InvalidArgumentException('The ZIP contains a symbolic link.');
                }
            }

            // Normalize Windows separators before validating paths.
            $name = str_replace('\\', '/', (string) $stat['name']);
            $isDirectory = str_ends_with($name, '/');

            // Reject absolute paths, drive paths and directory traversal.
            if (
                $name === ''
                || str_starts_with($name, '/')
                || preg_match('/^[A-Za-z]:\//', $name) === 1
                || preg_match('~(^|/)\.\.(/|$)~', $name) === 1
                || str_contains($name, "\0")
                || preg_match('/[\x00-\x1F]/', $name) === 1
            ) {
                throw new InvalidArgumentException(
                    'The ZIP contains an unsafe file path.'
                );
            }

            $normalizedName = preg_replace('~/+~', '/', $name);

            if (!is_string($normalizedName) || $normalizedName === '') {
                throw new InvalidArgumentException(
                    'The ZIP contains an invalid file path.'
                );
            }

            if (isset($fileNames[$normalizedName])) {
                throw new InvalidArgumentException(
                    'The ZIP contains duplicate file paths.'
                );
            }

            $fileNames[$normalizedName] = true;

            $size = (int) ($stat['size'] ?? 0);
            $compressed = (int) ($stat['comp_size'] ?? 0);

            if ($size < 0 || $compressed < 0) {
                throw new InvalidArgumentException(
                    'The ZIP contains invalid file metadata.'
                );
            }

            if (!$isDirectory && $size > 0) {
                $hasReadableFile = true;
            }

            $totalUncompressed += $size;

            // Limits can be set in the server environment for larger deployments.
            if ($totalUncompressed > $maxTotalBytes) {
                throw new InvalidArgumentException(
                    'The expanded ZIP contents exceed the configured limit.'
                );
            }

            // Reject suspicious compression ratios for large entries.
            if (
                $compressed > 0
                && $size > 20 * 1024 * 1024
                && ($size / $compressed) > $maxRatio
            ) {
                throw new InvalidArgumentException(
                    'The ZIP contains a suspicious compression ratio.'
                );
            }
        }

        if (!$hasReadableFile) {
            throw new InvalidArgumentException(
                'The ZIP does not contain any non-empty files.'
            );
        }

        return [
            'file_count' => $zip->numFiles,
            'uncompressed_bytes' => $totalUncompressed,
        ];
    } finally {
        $zip->close();
    }
}

/*
|--------------------------------------------------------------------------
| Main request
|--------------------------------------------------------------------------
*/

$destination = null;

try {
    /*
    |--------------------------------------------------------------------------
    | 1. Validate request method and database
    |--------------------------------------------------------------------------
    */

    if (strtoupper($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
        header('Allow: POST');
        lcu_fail('Method not allowed.', 405);
    }

    if (!isset($pdo) || !($pdo instanceof PDO)) {
        lcu_fail('Database connection is unavailable.', 500);
    }

    /*
    |--------------------------------------------------------------------------
    | 2. Authenticate administrator
    |--------------------------------------------------------------------------
    */

    $admin = catalogue_require_admin($pdo);

    /*
    |--------------------------------------------------------------------------
    | 3. Validate project ID
    |--------------------------------------------------------------------------
    */

    $projectId = filter_var(
        $_POST['project_id'] ?? null,
        FILTER_VALIDATE_INT
    );

    if (
        $projectId === false
        || $projectId === null
        || $projectId < 1
    ) {
        lcu_fail('A valid catalogue project ID is required.');
    }

    /*
    |--------------------------------------------------------------------------
    | 4. Validate uploaded file
    |--------------------------------------------------------------------------
    */

    if (
        !isset($_FILES['content_package'])
        || !is_array($_FILES['content_package'])
    ) {
        lcu_fail('Select a ZIP package to upload.');
    }

    $file = $_FILES['content_package'];

    $uploadError = (int) (
        $file['error'] ?? UPLOAD_ERR_NO_FILE
    );

    if ($uploadError !== UPLOAD_ERR_OK) {
        $uploadErrors = [
            UPLOAD_ERR_INI_SIZE =>
                'The file exceeds the server upload limit.',
            UPLOAD_ERR_FORM_SIZE =>
                'The file exceeds the permitted upload size.',
            UPLOAD_ERR_PARTIAL =>
                'The file was only partially uploaded.',
            UPLOAD_ERR_NO_FILE =>
                'No file was selected.',
            UPLOAD_ERR_NO_TMP_DIR =>
                'The server temporary directory is missing.',
            UPLOAD_ERR_CANT_WRITE =>
                'The server could not write the uploaded file.',
            UPLOAD_ERR_EXTENSION =>
                'A PHP extension blocked the upload.',
        ];

        lcu_fail(
            $uploadErrors[$uploadError]
                ?? 'The file upload failed.',
            400
        );
    }

    $maxUploadBytes = filter_var(getenv('FOUNDEV_PACKAGE_MAX_UPLOAD_BYTES') ?: (50 * 1024 * 1024), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1024, 'max_range' => 1024 * 1024 * 1024]]) ?: (50 * 1024 * 1024);
    $temporaryPath = (string) ($file['tmp_name'] ?? '');
    $originalName = basename((string) ($file['name'] ?? ''));
    $fileSize = (int) ($file['size'] ?? 0);

    if (
        $temporaryPath === ''
        || !is_uploaded_file($temporaryPath)
    ) {
        lcu_fail(
            'The uploaded file could not be verified.',
            400
        );
    }

    if ($fileSize < 1 || $fileSize > $maxUploadBytes) {
        lcu_fail(
            'The ZIP exceeds the configured upload-size limit.'
        );
    }

    if (
        strtolower(pathinfo($originalName, PATHINFO_EXTENSION)) !== 'zip'
    ) {
        lcu_fail('Only ZIP packages are supported.');
    }

    if (!class_exists('finfo')) {
        lcu_fail(
            'The PHP fileinfo extension is required.',
            500
        );
    }

    $finfo = new finfo(FILEINFO_MIME_TYPE);
    $mime = $finfo->file($temporaryPath);

    $allowedMimes = [
        'application/zip',
        'application/x-zip',
        'application/x-zip-compressed',
        'application/octet-stream',
    ];

    if (!in_array($mime, $allowedMimes, true)) {
        lcu_fail(
            'The uploaded file does not appear to be a ZIP archive.'
        );
    }

    /*
    |--------------------------------------------------------------------------
    | 5. Validate ZIP integrity and safety
    |--------------------------------------------------------------------------
    */

    $archiveInfo = lcu_validate_zip($temporaryPath);

    /*
    |--------------------------------------------------------------------------
    | 6. Verify catalogue project
    |--------------------------------------------------------------------------
    */

    $projectStmt = $pdo->prepare(
        'SELECT id, title
         FROM project_catalogue
         WHERE id = :id
         LIMIT 1'
    );

    $projectStmt->execute([
        'id' => $projectId,
    ]);

    $project = $projectStmt->fetch(PDO::FETCH_ASSOC);

    if (!$project) {
        lcu_fail(
            'The selected catalogue project does not exist.',
            404
        );
    }

    /*
    |--------------------------------------------------------------------------
    | 7. Verify package table schema
    |--------------------------------------------------------------------------
    */

    $columns = lcu_table_columns(
        $pdo,
        'learning_content_packages'
    );

    $requiredColumns = [
        'id',
        'catalogue_project_id',
        'version_number',
        'original_filename',
        'storage_path',
        'status',
        'manifest_json',
        'validation_report_json',
    ];

    foreach ($requiredColumns as $column) {
        if (!isset($columns[$column])) {
            error_log(
                '[Foundev Learning Content Upload] Missing column: '
                . $column
            );

            lcu_fail(
                'The learning content package schema is incomplete. '
                . 'Check the database table structure.',
                500
            );
        }
    }

    /*
    |--------------------------------------------------------------------------
    | 8. Identify authenticated administrator ID
    |--------------------------------------------------------------------------
    */

    $adminId = null;

    $adminIdKeys = [
        'id',
        'admin_id',
        'super_admin_id',
        'super_admins_id',
    ];

    foreach ($adminIdKeys as $key) {
        $candidate = null;

        if (is_array($admin) && isset($admin[$key])) {
            $candidate = $admin[$key];
        } elseif (is_object($admin) && isset($admin->{$key})) {
            $candidate = $admin->{$key};
        }

        if ($candidate === null) {
            continue;
        }

        $validatedId = filter_var(
            $candidate,
            FILTER_VALIDATE_INT
        );

        if ($validatedId !== false && $validatedId > 0) {
            $adminId = (int) $validatedId;
            break;
        }
    }

    /*
    |--------------------------------------------------------------------------
    | 9. Resolve private storage directory
    |--------------------------------------------------------------------------
    |
    | __DIR__ = <project-root>/backend/api/admin
    | dirname(__DIR__, 3) = <project-root>
    |--------------------------------------------------------------------------
    */

    $storageDirectory = foundev_private_storage_root()
        . DIRECTORY_SEPARATOR . 'learning-content-packages'
        . DIRECTORY_SEPARATOR;

    if (
        !is_dir($storageDirectory)
        && !mkdir($storageDirectory, 0750, true)
        && !is_dir($storageDirectory)
    ) {
        throw new RuntimeException(
            'Unable to create the learning content storage directory.'
        );
    }

    if (!is_writable($storageDirectory)) {
        throw new RuntimeException(
            'The learning content storage directory is not writable.'
        );
    }

    /*
    |--------------------------------------------------------------------------
    | 10. Allocate version and save package
    |--------------------------------------------------------------------------
    |
    | Lock the project row to serialize version allocation for uploads
    | targeting the same project.
    |--------------------------------------------------------------------------
    */

    $pdo->beginTransaction();

    $lockProject = $pdo->prepare(
        'SELECT id
         FROM project_catalogue
         WHERE id = :id
         FOR UPDATE'
    );

    $lockProject->execute([
        'id' => $projectId,
    ]);

    if (!$lockProject->fetchColumn()) {
        throw new InvalidArgumentException(
            'The selected catalogue project no longer exists.'
        );
    }

    $versionStmt = $pdo->prepare(
        'SELECT COALESCE(MAX(version_number), 0) + 1
         FROM learning_content_packages
         WHERE catalogue_project_id = :project_id'
    );

    $versionStmt->execute([
        'project_id' => $projectId,
    ]);

    $version = (int) $versionStmt->fetchColumn();

    if ($version < 1) {
        throw new RuntimeException(
            'Unable to determine the next package version.'
        );
    }

    /*
    |--------------------------------------------------------------------------
    | 11. Move ZIP to private storage
    |--------------------------------------------------------------------------
    */

    $storedFilename = bin2hex(random_bytes(24)) . '.zip';
    $destination = $storageDirectory . $storedFilename;

    if (!move_uploaded_file($temporaryPath, $destination)) {
        throw new RuntimeException(
            'Unable to store the uploaded learning content ZIP.'
        );
    }

    // A storage token is stored instead of an absolute path or web URL.
    $relativePath = 'private://learning-content-packages/' . $storedFilename;

    /*
    |--------------------------------------------------------------------------
    | 12. Prepare initial validation report
    |--------------------------------------------------------------------------
    |
    | ZIP integrity has been checked. Curriculum validation has not yet run.
    |--------------------------------------------------------------------------
    */

    $validationReport = [
        'status' => 'pending',
        'validation_passed' => false,
        'checks' => [
            'zip_integrity' => true,
            'archive_entries' => $archiveInfo['file_count'],
            'uncompressed_bytes' => $archiveInfo['uncompressed_bytes'],
            'curriculum_manifest' => 'not_checked',
            'curriculum_structure' => 'not_checked',
        ],
        'errors' => [],
        'warnings' => [],
        'validated_at' => null,
    ];

    /*
    |--------------------------------------------------------------------------
    | 13. Insert package record
    |--------------------------------------------------------------------------
    */

    $insertData = [
        'catalogue_project_id' => $projectId,
        'version_number' => $version,
        'original_filename' => substr($originalName, 0, 255),
        'storage_path' => $relativePath,
        'status' => 'uploaded',
        'manifest_json' => null,
        'validation_report_json' => json_encode(
            $validationReport,
            JSON_UNESCAPED_SLASHES
                | JSON_UNESCAPED_UNICODE
                | JSON_THROW_ON_ERROR
        ),
    ];

    if (isset($columns['uploaded_by_admin_id'])) {
        $insertData['uploaded_by_admin_id'] = $adminId;
    }

    $fields = array_keys($insertData);

    // These field names originate from our fixed internal array.
    $quotedFields = array_map(
        static fn(string $field): string => '`' . $field . '`',
        $fields
    );

    $placeholders = array_map(
        static fn(string $field): string => ':' . $field,
        $fields
    );

    $insertSql = sprintf(
        'INSERT INTO `learning_content_packages` (%s) VALUES (%s)',
        implode(', ', $quotedFields),
        implode(', ', $placeholders)
    );

    $insertStmt = $pdo->prepare($insertSql);
    $insertStmt->execute($insertData);

    $packageId = (int) $pdo->lastInsertId();

    if ($packageId < 1) {
        throw new RuntimeException(
            'The package record was not created successfully.'
        );
    }

    /*
    |--------------------------------------------------------------------------
    | 14. Commit transaction
    |--------------------------------------------------------------------------
    */

    $pdo->commit();

    /*
    |--------------------------------------------------------------------------
    | 15. Return success response
    |--------------------------------------------------------------------------
    */

    lcu_response(201, [
        'success' => true,
        'message' => 'ZIP uploaded successfully. Curriculum validation is pending.',
        'project_id' => (int) $projectId,
        'project_title' => (string) $project['title'],
        'package_id' => $packageId,
        'version_number' => $version,
        'status' => 'uploaded',
        'original_filename' => substr($originalName, 0, 255),
        'archive' => $archiveInfo,
        'validation_passed' => false,
        'next_step' => 'validate_and_review',
    ]);

} catch (InvalidArgumentException $e) {
    if (isset($pdo) && $pdo instanceof PDO && $pdo->inTransaction()) {
        $pdo->rollBack();
    }

    if ($destination !== null && is_file($destination)) {
        @unlink($destination);
    }

    lcu_fail($e->getMessage(), 422);

} catch (Throwable $e) {
    if (isset($pdo) && $pdo instanceof PDO && $pdo->inTransaction()) {
        $pdo->rollBack();
    }

    if ($destination !== null && is_file($destination)) {
        @unlink($destination);
    }

    error_log(
        '[Foundev Learning Content Upload] '
        . get_class($e)
        . ': '
        . substr($e->getMessage(), 0, 1000)
    );

    lcu_fail(
        'The learning content package could not be saved. '
        . 'Check the PHP error log.',
        500
    );
}
