
<?php
/*
|--------------------------------------------------------------------------
| Foundev — Super Admin Students API
| File: backend/api/admin/students.php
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

function students_api_response(int $status, array $payload): void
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
        students_api_response(500, [
            'success' => false,
            'message' => 'Database connection unavailable.'
        ]);
    }

    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
        header('Allow: GET');
        students_api_response(405, [
            'success' => false,
            'message' => 'Method not allowed.'
        ]);
    }

    $admin = admin_current($pdo);

    if ($admin === null) {
        students_api_response(401, [
            'success' => false,
            'authenticated' => false,
            'message' => 'Your admin session has expired.'
        ]);
    }

    $search = trim((string) ($_GET['search'] ?? ''));
    $limit = 100;

    $sql = "
        SELECT
            id,
            full_name,
            email,
            account_status,
            email_verified_at,
            has_completed_onboarding,
            created_at,
            updated_at
        FROM users
    ";

    $params = [];

    if ($search !== '') {
        $sql .= "
            WHERE full_name LIKE :name
               OR email LIKE :email
        ";

        $term = '%' . $search . '%';
        $params = [
            'name' => $term,
            'email' => $term
        ];
    }

    $sql .= " ORDER BY created_at DESC, id DESC LIMIT :limit";

    $stmt = $pdo->prepare($sql);

    foreach ($params as $key => $value) {
        $stmt->bindValue(':' . $key, $value, PDO::PARAM_STR);
    }

    $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
    $stmt->execute();

    $users = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $records = array_map(
        static function (array $user): array {
            return [
                'id' => (int) $user['id'],
                'full_name' => $user['full_name'],
                'email' => $user['email'],
                'account_status' => $user['account_status'],
                'email_verified' => !empty($user['email_verified_at']),
                'email_verified_at' => $user['email_verified_at'],
                'has_completed_onboarding' =>
                    (bool) $user['has_completed_onboarding'],
                'created_at' => $user['created_at'],
                'updated_at' => $user['updated_at']
            ];
        },
        $users
    );

    $countsStmt = $pdo->query("
        SELECT
            COUNT(*) AS total,
            COALESCE(SUM(account_status = 'active'), 0) AS active,
            COALESCE(SUM(account_status = 'pending'), 0) AS pending,
            COALESCE(SUM(account_status = 'suspended'), 0) AS suspended,
            COALESCE(SUM(account_status = 'disabled'), 0) AS disabled
        FROM users
    ");

    $counts = $countsStmt->fetch(PDO::FETCH_ASSOC) ?: [];

    foreach (['total', 'active', 'pending', 'suspended', 'disabled'] as $key) {
        $counts[$key] = (int) ($counts[$key] ?? 0);
    }

    students_api_response(200, [
        'success' => true,
        'admin' => [
            'full_name' => (string) ($admin['full_name'] ?? 'Administrator')
        ],
        'summary' => $counts,
        'count' => count($records),
        'limit' => $limit,
        'search' => $search,
        'users' => $records
    ]);

} catch (Throwable $e) {
    error_log(
        '[Foundev Students API] ' .
        substr($e->getMessage(), 0, 500)
    );

    students_api_response(500, [
        'success' => false,
        'message' => 'Unable to load registered users.'
    ]);
}
