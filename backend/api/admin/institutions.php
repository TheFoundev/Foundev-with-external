
<?php
/*
|--------------------------------------------------------------------------
| Foundev — Super Admin Institutions Directory API
| File: backend/api/admin/institutions.php
|--------------------------------------------------------------------------
*/

ini_set('display_errors', '0');
ini_set('display_startup_errors', '0');
ini_set('log_errors', '1');
error_reporting(E_ALL);

require_once __DIR__ . '/../../config/admin-auth.php';

header('Content-Type: application/json; charset=UTF-8');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');

global $pdo;

function institutions_response(int $status, array $payload): void
{
    http_response_code($status);
    echo json_encode(
        $payload,
        JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE
    );
    exit;
}

try {
    if (!isset($pdo) || !($pdo instanceof PDO)) {
        institutions_response(500, [
            'success' => false,
            'message' => 'Database connection unavailable.'
        ]);
    }

    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
        header('Allow: GET');
        institutions_response(405, [
            'success' => false,
            'message' => 'Method not allowed.'
        ]);
    }

    $admin = admin_current($pdo);

    if ($admin === null) {
        institutions_response(401, [
            'success' => false,
            'authenticated' => false,
            'message' => 'Your admin session has expired.'
        ]);
    }

    $search = trim((string) ($_GET['search'] ?? ''));

    $sql = "
        SELECT
            id,
            application_number,
            institution_type,
            official_name,
            display_name,
            country,
            state_region,
            city,
            status,
            submitted_at,
            created_at,
            updated_at
        FROM institute_applications
        WHERE status = 'approved'
    ";

    $params = [];

    if ($search !== '') {
        $sql .= "
            AND (
                application_number LIKE :application_number
                OR official_name LIKE :official_name
                OR display_name LIKE :display_name
                OR institution_type LIKE :institution_type
                OR city LIKE :city
                OR state_region LIKE :state_region
                OR country LIKE :country
            )
        ";

        $term = '%' . $search . '%';

        $params = [
            'application_number' => $term,
            'official_name' => $term,
            'display_name' => $term,
            'institution_type' => $term,
            'city' => $term,
            'state_region' => $term,
            'country' => $term
        ];
    }

    $sql .= "
        ORDER BY COALESCE(submitted_at, created_at) DESC, id DESC
        LIMIT 200
    ";

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);

    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $institutions = array_map(
        static function (array $row): array {
            return [
                'id' => (int) $row['id'],
                'application_number' => $row['application_number'],
                'name' => $row['display_name'] ?: $row['official_name'],
                'official_name' => $row['official_name'],
                'type' => $row['institution_type'],
                'city' => $row['city'],
                'state_region' => $row['state_region'],
                'country' => $row['country'],
                'status' => $row['status'],
                'created_at' => $row['submitted_at'] ?: $row['created_at'],
                'updated_at' => $row['updated_at']
            ];
        },
        $rows
    );

    institutions_response(200, [
        'success' => true,
        'source' => 'approved_applications',
        'directory_type' => 'approved_application_records',
        'count' => count($institutions),
        'admin' => [
            'full_name' => (string) ($admin['full_name'] ?? 'Administrator')
        ],
        'institutions' => $institutions
    ]);

} catch (Throwable $e) {
    error_log(
        '[Foundev Institutions API] ' .
        substr($e->getMessage(), 0, 500)
    );

    institutions_response(500, [
        'success' => false,
        'message' => 'Unable to load the institutions directory.'
    ]);
}
