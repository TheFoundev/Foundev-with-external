
<?php

/**
 * Foundev — Approved Institutions API
 * Path: backend/api/institute-students/institutions.php
 *
 * Returns approved institutions with their institution type.
 */

ini_set('display_errors', '0');
ini_set('log_errors', '1');
error_reporting(E_ALL);

header('Content-Type: application/json; charset=UTF-8');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('X-Content-Type-Options: nosniff');

require_once __DIR__ . '/../../config/db.php';

function institutions_response(
    int $status,
    bool $success,
    string $message,
    array $data = []
): never {
    http_response_code($status);

    echo json_encode(
        array_merge([
            'success' => $success,
            'message' => $message
        ], $data),
        JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE
    );

    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') {
    header('Allow: GET');

    institutions_response(
        405,
        false,
        'Only GET requests are allowed.'
    );
}

try {

    if (!isset($pdo) || !($pdo instanceof PDO)) {
        throw new RuntimeException(
            'Database connection is unavailable.'
        );
    }

    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

    $sql = "
        SELECT
            id,
            institution_type,
            official_name,
            display_name
        FROM institute_applications
        WHERE status = 'approved'
        ORDER BY
            COALESCE(NULLIF(display_name, ''), official_name) ASC
    ";

    $stmt = $pdo->prepare($sql);
    $stmt->execute();

    $institutions = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $result = [];

    foreach ($institutions as $institution) {

        $institutionType = strtolower(
            trim((string) $institution['institution_type'])
        );

        $institutionName = trim(
            (string) (
                $institution['display_name']
                ?: $institution['official_name']
            )
        );

        if (
            (int) $institution['id'] < 1 ||
            $institutionName === '' ||
            $institutionType === ''
        ) {
            continue;
        }

        $result[] = [
            'id' => (int) $institution['id'],
            'name' => $institutionName,
            'institution_type' => $institutionType
        ];
    }

    institutions_response(
        200,
        true,
        'Approved institutions retrieved successfully.',
        [
            'institutions' => $result
        ]
    );

} catch (Throwable $e) {

    error_log(
        '[Foundev Institutions API] ' .
        get_class($e) . ': ' . $e->getMessage()
    );

    institutions_response(
        500,
        false,
        'Unable to load approved institutions.'
    );
}
