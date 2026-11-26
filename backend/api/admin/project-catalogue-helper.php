
<?php
// backend/api/admin/project-catalogue-helper.php

require_once __DIR__ . '/../../config/db.php';
require_once __DIR__ . '/../../config/admin-auth.php';

header('Content-Type: application/json; charset=UTF-8');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');

/*
|--------------------------------------------------------------------------
| JSON Response
|--------------------------------------------------------------------------
*/

if (!function_exists('catalogue_response')) {
    function catalogue_response($data, $status = 200)
    {
        http_response_code((int) $status);

        echo json_encode(
            $data,
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
        );

        exit;
    }
}

/*
|--------------------------------------------------------------------------
| Admin Authentication
|--------------------------------------------------------------------------
*/

if (!function_exists('catalogue_require_admin')) {
    function catalogue_require_admin($pdo)
    {
        // Uses the dedicated foundev_admin_sid session.
        $admin = admin_current($pdo);

        if ($admin === null) {
            catalogue_response([
                'success' => false,
                'authenticated' => false,
                'message' => 'Your admin session has expired.'
            ], 401);
        }

        return $admin;
    }
}

/*
|--------------------------------------------------------------------------
| JSON Input
|--------------------------------------------------------------------------
*/

if (!function_exists('catalogue_input')) {
    function catalogue_input()
    {
        $raw = file_get_contents('php://input');
        $data = json_decode($raw, true);

        return is_array($data) ? $data : [];
    }
}

/*
|--------------------------------------------------------------------------
| Input Sanitization
|--------------------------------------------------------------------------
*/

if (!function_exists('catalogue_text')) {
    function catalogue_text($value, $maxLength = 5000)
    {
        if (!is_string($value) && !is_numeric($value)) {
            return '';
        }

        return trim(substr((string) $value, 0, $maxLength));
    }
}

/*
|--------------------------------------------------------------------------
| Project Catalogue Validation
|--------------------------------------------------------------------------
|
| This helper validates catalogue information only.
|
| Pricing is managed separately through the Project Pricing module.
|
| Supported classification:
|   - project_type: mini OR major
|   - difficulty_level: beginner OR intermediate OR advanced
|
| Exactly one classification must be selected.
|
*/

if (!function_exists('catalogue_validate')) {
    function catalogue_validate($data)
    {
        /*
        |--------------------------------------------------------------------------
        | Read Input
        |--------------------------------------------------------------------------
        */

        $title = catalogue_text(
            $data['title'] ?? '',
            200
        );

        $description = catalogue_text(
            $data['description'] ?? '',
            10000
        );

        $domain = catalogue_text(
            $data['domain'] ?? '',
            80
        );

        $type = catalogue_text(
            $data['project_type'] ?? '',
            10
        );

        $difficulty = catalogue_text(
            $data['difficulty_level'] ?? '',
            20
        );

        $technologies = catalogue_text(
            $data['technologies'] ?? '',
            2000
        );

        $status = catalogue_text(
            $data['status'] ?? 'draft',
            20
        );

        $featured = filter_var(
            $data['is_featured'] ?? false,
            FILTER_VALIDATE_BOOLEAN
        );

        /*
        |--------------------------------------------------------------------------
        | Required Fields
        |--------------------------------------------------------------------------
        */

        if (
            $title === '' ||
            $description === '' ||
            $domain === ''
        ) {
            catalogue_response([
                'success' => false,
                'message' => 'Title, description and domain are required.'
            ], 422);
        }

        /*
        |--------------------------------------------------------------------------
        | Classification Validation
        |--------------------------------------------------------------------------
        */

        $hasProjectType = $type !== '';
        $hasDifficulty = $difficulty !== '';

        // Exactly one classification must be selected.
        if ($hasProjectType === $hasDifficulty) {
            catalogue_response([
                'success' => false,
                'message' => 'Select either a project type or a difficulty level, not both.'
            ], 422);
        }

        /*
        |--------------------------------------------------------------------------
        | Validate Project Type
        |--------------------------------------------------------------------------
        */

        if (
            $hasProjectType &&
            !in_array($type, ['mini', 'major'], true)
        ) {
            catalogue_response([
                'success' => false,
                'message' => 'Invalid project type.'
            ], 422);
        }

        /*
        |--------------------------------------------------------------------------
        | Validate Difficulty Level
        |--------------------------------------------------------------------------
        */

        if (
            $hasDifficulty &&
            !in_array(
                $difficulty,
                ['beginner', 'intermediate', 'advanced'],
                true
            )
        ) {
            catalogue_response([
                'success' => false,
                'message' => 'Invalid difficulty level.'
            ], 422);
        }

        /*
        |--------------------------------------------------------------------------
        | Validate Publication Status
        |--------------------------------------------------------------------------
        */

        if (!in_array($status, ['draft', 'published'], true)) {
            catalogue_response([
                'success' => false,
                'message' => 'Invalid publication status.'
            ], 422);
        }

        /*
        |--------------------------------------------------------------------------
        | Return Validated Catalogue Data
        |--------------------------------------------------------------------------
        |
        | Pricing fields are intentionally excluded.
        | They will be handled by the separate pricing module.
        |
        */

        return [
            'title' => $title,
            'description' => $description,
            'domain' => $domain,

            'project_type' => $hasProjectType
                ? $type
                : null,

            'difficulty_level' => $hasDifficulty
                ? $difficulty
                : null,

            'technologies' => $technologies,

            'status' => $status,

            'is_featured' => $featured ? 1 : 0
        ];
    }
}
