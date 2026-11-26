
<?php
// backend/api/admin/project-upload.php

require_once __DIR__ . '/project-catalogue-helper.php';

/*
|--------------------------------------------------------------------------
| JSON Upload Error
|--------------------------------------------------------------------------
*/

if (!function_exists('project_upload_error')) {
    function project_upload_error($message, $status = 400)
    {
        catalogue_response([
            'success' => false,
            'message' => $message
        ], $status);
    }
}

/*
|--------------------------------------------------------------------------
| Convert PHP Size Values to Bytes
|--------------------------------------------------------------------------
|
| Supports values such as:
| 400M, 1G, 512K
|
*/

if (!function_exists('project_upload_size_to_bytes')) {
    function project_upload_size_to_bytes($value)
    {
        $value = trim((string) $value);

        if ($value === '') {
            return 0;
        }

        if (!preg_match('/^(\d+(?:\.\d+)?)\s*([KMG])?$/i', $value, $matches)) {
            return 0;
        }

        $number = (float) $matches[1];
        $unit = strtoupper($matches[2] ?? '');

        switch ($unit) {
            case 'G':
                $number *= 1024 * 1024 * 1024;
                break;

            case 'M':
                $number *= 1024 * 1024;
                break;

            case 'K':
                $number *= 1024;
                break;
        }

        return (int) $number;
    }
}

/*
|--------------------------------------------------------------------------
| Project Upload Directory
|--------------------------------------------------------------------------
*/

if (!function_exists('project_upload_directory')) {
    function project_upload_directory()
    {
        return dirname(__DIR__, 3)
            . DIRECTORY_SEPARATOR
            . 'uploads'
            . DIRECTORY_SEPARATOR
            . 'project-packages'
            . DIRECTORY_SEPARATOR;
    }
}

/*
|--------------------------------------------------------------------------
| Main Upload Handler
|--------------------------------------------------------------------------
*/

try {

    /*
    |--------------------------------------------------------------------------
    | 1. Authenticate Admin
    |--------------------------------------------------------------------------
    */

    catalogue_require_admin($pdo);

    /*
    |--------------------------------------------------------------------------
    | 2. Validate Request Method
    |--------------------------------------------------------------------------
    */

    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
        header('Allow: POST');

        project_upload_error(
            'Method not allowed. Use POST.',
            405
        );
    }

    /*
    |--------------------------------------------------------------------------
    | 3. Detect post_max_size Rejection
    |--------------------------------------------------------------------------
    |
    | PHP may empty both $_POST and $_FILES when the multipart
    | request exceeds post_max_size.
    |
    */

    $contentLength = (int) ($_SERVER['CONTENT_LENGTH'] ?? 0);

    $postMaxBytes = project_upload_size_to_bytes(
        ini_get('post_max_size')
    );

    if (
        $contentLength > 0 &&
        empty($_POST) &&
        empty($_FILES) &&
        $postMaxBytes > 0 &&
        $contentLength > $postMaxBytes
    ) {
        project_upload_error(
            'The request exceeds PHP post_max_size. Increase post_max_size in php.ini and restart Apache.',
            413
        );
    }

    /*
    |--------------------------------------------------------------------------
    | 4. Validate Action and Project ID
    |--------------------------------------------------------------------------
    */

    $maxFileSize = 400 * 1024 * 1024; // 400 MiB

    $action = catalogue_text(
        $_POST['action'] ?? 'create',
        20
    );

    $id = filter_var(
        $_POST['id'] ?? null,
        FILTER_VALIDATE_INT
    );

    if (!in_array($action, ['create', 'update'], true)) {
        project_upload_error(
            'Invalid upload action.',
            422
        );
    }

    if ($action === 'update' && (!$id || $id < 1)) {
        project_upload_error(
            'A valid project ID is required.',
            422
        );
    }

    /*
    |--------------------------------------------------------------------------
    | 5. Validate Catalogue Data
    |--------------------------------------------------------------------------
    |
    | Expected fields:
    |
    | title
    | description
    | domain
    | project_type
    | difficulty_level
    | technologies
    | status
    | is_featured
    |
    | Pricing is intentionally excluded.
    |
    */

    $project = catalogue_validate($_POST);

    /*
    |--------------------------------------------------------------------------
    | 6. Load Existing Project When Updating
    |--------------------------------------------------------------------------
    */

    $existingPath = null;

    if ($action === 'update') {

        $stmt = $pdo->prepare(
            'SELECT package_path
             FROM project_catalogue
             WHERE id = :id
             LIMIT 1'
        );

        $stmt->execute([
            'id' => $id
        ]);

        $existing = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$existing) {
            project_upload_error(
                'Project not found.',
                404
            );
        }

        $existingPath = $existing['package_path'] ?? null;
    }

    $newRelativePath = $existingPath;
    $newAbsolutePath = null;

    /*
    |--------------------------------------------------------------------------
    | 7. Validate and Store ZIP Upload
    |--------------------------------------------------------------------------
    */

    if (
        isset($_FILES['project_file']) &&
        (int) $_FILES['project_file']['error'] !== UPLOAD_ERR_NO_FILE
    ) {

        $file = $_FILES['project_file'];

        /*
        |--------------------------------------------------------------------------
        | Check Upload Error
        |--------------------------------------------------------------------------
        */

        if ((int) $file['error'] !== UPLOAD_ERR_OK) {

            $uploadErrors = [
                UPLOAD_ERR_INI_SIZE =>
                    'The ZIP exceeds PHP upload_max_filesize. Increase it in php.ini.',

                UPLOAD_ERR_FORM_SIZE =>
                    'The ZIP exceeds the form upload limit.',

                UPLOAD_ERR_PARTIAL =>
                    'The ZIP upload was incomplete. Please try again.',

                UPLOAD_ERR_NO_TMP_DIR =>
                    'PHP upload temporary directory is missing.',

                UPLOAD_ERR_CANT_WRITE =>
                    'PHP could not write the uploaded file. Check disk space and permissions.',

                UPLOAD_ERR_EXTENSION =>
                    'A PHP extension stopped the upload.'
            ];

            project_upload_error(
                $uploadErrors[(int) $file['error']]
                    ?? 'The file upload failed.',
                422
            );
        }

        /*
        |--------------------------------------------------------------------------
        | Validate File Size
        |--------------------------------------------------------------------------
        */

        if ((int) $file['size'] > $maxFileSize) {
            project_upload_error(
                'ZIP files must be 400 MiB or smaller.',
                413
            );
        }

        /*
        |--------------------------------------------------------------------------
        | Validate Temporary Upload
        |--------------------------------------------------------------------------
        */

        if (
            empty($file['tmp_name']) ||
            !is_uploaded_file($file['tmp_name'])
        ) {
            project_upload_error(
                'Invalid uploaded file.',
                422
            );
        }

        /*
        |--------------------------------------------------------------------------
        | Validate Extension
        |--------------------------------------------------------------------------
        */

        $extension = strtolower(
            pathinfo(
                (string) $file['name'],
                PATHINFO_EXTENSION
            )
        );

        if ($extension !== 'zip') {
            project_upload_error(
                'Upload a ZIP file containing the project source.',
                422
            );
        }

        /*
        |--------------------------------------------------------------------------
        | Validate MIME Type
        |--------------------------------------------------------------------------
        */

        if (!class_exists('finfo')) {
            project_upload_error(
                'The PHP fileinfo extension is required to validate ZIP uploads.',
                500
            );
        }

        $finfo = new finfo(FILEINFO_MIME_TYPE);
        $mime = $finfo->file($file['tmp_name']);

        $allowedMimes = [
            'application/zip',
            'application/x-zip',
            'application/x-zip-compressed',
            'multipart/x-zip',
            'application/octet-stream'
        ];

        if (!in_array($mime, $allowedMimes, true)) {
            project_upload_error(
                'The uploaded file does not appear to be a ZIP archive.',
                422
            );
        }

        /*
        |--------------------------------------------------------------------------
        | Create Upload Directory
        |--------------------------------------------------------------------------
        */

        $uploadDir = project_upload_directory();

        if (
            !is_dir($uploadDir) &&
            !mkdir($uploadDir, 0750, true) &&
            !is_dir($uploadDir)
        ) {
            throw new RuntimeException(
                'Unable to create the project upload directory.'
            );
        }

        if (!is_writable($uploadDir)) {
            throw new RuntimeException(
                'The project upload directory is not writable.'
            );
        }

        /*
        |--------------------------------------------------------------------------
        | Generate Secure Filename
        |--------------------------------------------------------------------------
        */

        $filename = bin2hex(random_bytes(24)) . '.zip';

        $destination = $uploadDir . $filename;

        if (!move_uploaded_file($file['tmp_name'], $destination)) {
            throw new RuntimeException(
                'Unable to store the uploaded project package.'
            );
        }

        $newRelativePath = 'uploads/project-packages/' . $filename;
        $newAbsolutePath = $destination;

    } elseif ($action === 'create') {

        /*
        |--------------------------------------------------------------------------
        | ZIP Required for New Projects
        |--------------------------------------------------------------------------
        */

        project_upload_error(
            'Select a ZIP package before creating a project.',
            422
        );
    }

    /*
    |--------------------------------------------------------------------------
    | 8. Insert or Update Catalogue Record
    |--------------------------------------------------------------------------
    |
    | IMPORTANT:
    | external_price and university_price are no longer included.
    | The database currently has DEFAULT 0.00 for both columns.
    |
    */

    try {

        $pdo->beginTransaction();

        if ($action === 'create') {

            /*
            |--------------------------------------------------------------------------
            | Create Project
            |--------------------------------------------------------------------------
            */

            $stmt = $pdo->prepare(
                'INSERT INTO project_catalogue (
                    title,
                    description,
                    domain,
                    project_type,
                    difficulty_level,
                    technologies,
                    status,
                    is_featured,
                    package_path
                ) VALUES (
                    :title,
                    :description,
                    :domain,
                    :project_type,
                    :difficulty_level,
                    :technologies,
                    :status,
                    :is_featured,
                    :package_path
                )'
            );

            $params = $project;

            $params['package_path'] = $newRelativePath;

            $stmt->execute($params);

            $projectId = (int) $pdo->lastInsertId();

        } else {

            /*
            |--------------------------------------------------------------------------
            | Update Existing Project
            |--------------------------------------------------------------------------
            */

            $stmt = $pdo->prepare(
                'UPDATE project_catalogue
                 SET
                    title = :title,
                    description = :description,
                    domain = :domain,
                    project_type = :project_type,
                    difficulty_level = :difficulty_level,
                    technologies = :technologies,
                    status = :status,
                    is_featured = :is_featured,
                    package_path = :package_path
                 WHERE id = :id'
            );

            $params = $project;

            $params['package_path'] = $newRelativePath;
            $params['id'] = $id;

            $stmt->execute($params);

            $projectId = (int) $id;
        }

        /*
        |--------------------------------------------------------------------------
        | Commit Transaction
        |--------------------------------------------------------------------------
        */

        $pdo->commit();

    } catch (Throwable $e) {

        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }

        /*
        |--------------------------------------------------------------------------
        | Remove Newly Uploaded ZIP if Database Save Failed
        |--------------------------------------------------------------------------
        */

        if (
            $newAbsolutePath &&
            is_file($newAbsolutePath)
        ) {
            @unlink($newAbsolutePath);
        }

        throw $e;
    }

    /*
    |--------------------------------------------------------------------------
    | 9. Remove Previous ZIP After Successful Update
    |--------------------------------------------------------------------------
    */

    if (
        $newAbsolutePath &&
        $existingPath &&
        $existingPath !== $newRelativePath
    ) {

        $oldRelativePath = str_replace(
            ['/', '\\'],
            DIRECTORY_SEPARATOR,
            ltrim($existingPath, '/\\')
        );

        $oldAbsolutePath = dirname(__DIR__, 3)
            . DIRECTORY_SEPARATOR
            . $oldRelativePath;

        // Only remove files from the project-packages directory.
        $packagePrefix = 'uploads/project-packages/';

        if (
            strpos(
                str_replace('\\', '/', $existingPath),
                $packagePrefix
            ) === 0 &&
            is_file($oldAbsolutePath)
        ) {
            @unlink($oldAbsolutePath);
        }
    }

    /*
    |--------------------------------------------------------------------------
    | 10. Return Success
    |--------------------------------------------------------------------------
    */

    catalogue_response([
        'success' => true,

        'message' => $action === 'create'
            ? 'Project uploaded successfully.'
            : 'Project updated successfully.',

        'id' => $projectId

    ], $action === 'create' ? 201 : 200);

} catch (Throwable $e) {

    /*
    |--------------------------------------------------------------------------
    | Log Error
    |--------------------------------------------------------------------------
    */

    error_log(
        '[Foundev project upload] '
        . get_class($e)
        . ': '
        . $e->getMessage()
    );

    /*
    |--------------------------------------------------------------------------
    | Return Generic Error
    |--------------------------------------------------------------------------
    */

    catalogue_response([
        'success' => false,
        'message' => 'Upload failed. Check the PHP error log.'
    ], 500);
}
