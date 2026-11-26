
<?php
/*
|--------------------------------------------------------------------------
| Foundev — Super Admin Institute Applications API
| File: backend/api/admin/applications.php
|--------------------------------------------------------------------------
*/

ini_set('display_errors', '0');
ini_set('display_startup_errors', '0');
ini_set('log_errors', '1');
error_reporting(E_ALL);

require_once __DIR__ . '/../../config/admin-auth.php';
require_once __DIR__ . '/../../config/resend.php';

header('Content-Type: application/json; charset=UTF-8');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('X-Content-Type-Options: nosniff');

global $pdo;

function app_api_response(int $status, array $data): void
{
    http_response_code($status);
    echo json_encode(
        $data,
        JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE
    );
    exit;
}

function app_read_json(): array
{
    $data = json_decode(file_get_contents('php://input') ?: '', true);
    return is_array($data) ? $data : [];
}

/**
 * Build the public signup URL from configured application settings.
 *
 * Configure FOUNDEV_BASE_URL in your server environment, for example:
 * http://localhost/Foundev
 *
 * In production, use your real HTTPS domain.
 */
function app_signup_url(string $token): string
{
    $baseUrl = rtrim(
        (string) (getenv('FOUNDEV_BASE_URL') ?: 'http://localhost'),
        '/'
    );

    if ($baseUrl === '') {
        throw new RuntimeException(
            'FOUNDEV_BASE_URL is not configured.'
        );
    }

    if (!filter_var($baseUrl, FILTER_VALIDATE_URL)) {
        throw new RuntimeException('Invalid application base URL.');
    }

    $scheme = strtolower((string) parse_url($baseUrl, PHP_URL_SCHEME));

    if (!in_array($scheme, ['http', 'https'], true)) {
        throw new RuntimeException('Invalid application URL scheme.');
    }

    if (
        $scheme !== 'https'
        && !in_array(
            strtolower((string) parse_url($baseUrl, PHP_URL_HOST)),
            ['localhost', '127.0.0.1', '::1'],
            true
        )
    ) {
        throw new RuntimeException(
            'HTTPS is required for non-local application URLs.'
        );
    }

    return $baseUrl . '/institute-signup.html?token=' .
        rawurlencode($token);
}

/**
 * Create and email an invitation.
 *
 * The database transaction commits before email is sent. If email fails,
 * the invitation remains stored but cannot be used until delivered.
 * A later resend endpoint can safely replace expired/unused invitations.
 */
function app_send_institute_invitation(PDO $pdo, array $application): bool
{
    $applicationId = (int) $application['id'];
    $email = strtolower(trim((string) $application['official_email']));

    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        throw new RuntimeException('The official email is invalid.');
    }

    if (empty($application['email_verified_at'])) {
        throw new RuntimeException(
            'Verify the institution email before sending an invitation.'
        );
    }

$token = bin2hex(random_bytes(32));
$tokenHash = hash('sha256', $token);

// Validate and build the signup URL before changing invitation records.
$signupUrl = app_signup_url($token);

$expiresAt = (new DateTimeImmutable(
    '+24 hours',
    new DateTimeZone('UTC')
))->format('Y-m-d H:i:s');

    $pdo->beginTransaction();

    try {
        // Do not create a second outstanding invitation for the same
        // application. Invalidate older unused invitations first.
        $invalidate = $pdo->prepare(
            "UPDATE institute_admin_invitations
             SET used_at = UTC_TIMESTAMP()
             WHERE application_id = :application_id
               AND used_at IS NULL"
        );

        $invalidate->execute([
            'application_id' => $applicationId
        ]);

        $insert = $pdo->prepare(
            "INSERT INTO institute_admin_invitations
                (application_id, email, token_hash, expires_at)
             VALUES
                (:application_id, :email, :token_hash, :expires_at)"
        );

        $insert->execute([
            'application_id' => $applicationId,
            'email' => $email,
            'token_hash' => $tokenHash,
            'expires_at' => $expiresAt
        ]);

        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }

    $institutionName = htmlspecialchars(
        (string) ($application['display_name']
            ?: $application['official_name']),
        ENT_QUOTES | ENT_SUBSTITUTE,
        'UTF-8'
    );

    $safeUrl = htmlspecialchars(
        $signupUrl,
        ENT_QUOTES | ENT_SUBSTITUTE,
        'UTF-8'
    );

    $html = '
    <!DOCTYPE html>
    <html lang="en">
    <head>
        <meta charset="UTF-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <title>Complete your Foundev administrator registration</title>
    </head>
    <body style="margin:0;padding:32px 16px;background:#f7f4ee;
                 font-family:Arial,sans-serif;color:#202020;">
        <div style="max-width:560px;margin:auto;background:#ffffff;
                    padding:32px;border-radius:16px;">
            <h1 style="font-size:25px;">Welcome to Foundev</h1>
            <p>Your institution <strong>' . $institutionName . '</strong>
               has been approved.</p>
            <p>Complete your Institute Administrator registration using
               the secure link below. This invitation expires in 24 hours
               and can be used only once.</p>
            <p style="margin:28px 0;">
                <a href="' . $safeUrl . '"
                   style="display:inline-block;padding:14px 22px;
                          background:#171717;color:#ffffff;
                          text-decoration:none;border-radius:8px;">
                    Create administrator account
                </a>
            </p>
            <p style="font-size:13px;color:#666;">
                If the button does not work, open this URL in your browser:<br>
                <a href="' . $safeUrl . '">' . $safeUrl . '</a>
            </p>
            <p style="font-size:13px;color:#666;">
                If you did not expect this invitation, you can ignore this email.
            </p>
        </div>
    </body>
    </html>';

    return foundev_send_email(
        $email,
        'Your Foundev Institute Administrator invitation',
        $html
    );
}

try {
    if (!isset($pdo) || !($pdo instanceof PDO)) {
        app_api_response(500, [
            'success' => false,
            'message' => 'Database connection unavailable.'
        ]);
    }

    if (admin_current($pdo) === null) {
        app_api_response(401, [
            'success' => false,
            'authenticated' => false,
            'message' => 'Your admin session has expired.'
        ]);
    }

    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

    /*
    |--------------------------------------------------------------------------
    | REVIEW APPLICATION
    |--------------------------------------------------------------------------
    */
    if ($method === 'POST') {
        $input = app_read_json();

        $id = filter_var(
            $input['id'] ?? null,
            FILTER_VALIDATE_INT,
            ['options' => ['min_range' => 1]]
        );

        $status = (string) ($input['status'] ?? '');
        $notes = trim((string) ($input['review_notes'] ?? ''));

        $allowedStatuses = [
            'under_review',
            'changes_requested',
            'approved',
            'rejected'
        ];

        if (!$id || !in_array($status, $allowedStatuses, true)) {
            app_api_response(422, [
                'success' => false,
                'message' => 'Invalid application or review status.'
            ]);
        }

        if (strlen($notes) > 10000) {
            app_api_response(422, [
                'success' => false,
                'message' => 'Review notes must be 10,000 characters or fewer.'
            ]);
        }

        $check = $pdo->prepare(
            "SELECT id, official_name, display_name, official_email,
                    email_verified_at, status
             FROM institute_applications
             WHERE id = :id
             LIMIT 1"
        );

        $check->execute(['id' => $id]);
        $application = $check->fetch(PDO::FETCH_ASSOC);

        if (!$application || $application['status'] === 'draft') {
            app_api_response(404, [
                'success' => false,
                'message' => 'Submitted application not found.'
            ]);
        }

        
if ($status === 'approved') {
    if (empty($application['email_verified_at'])) {
        app_api_response(422, [
            'success' => false,
            'message' =>
                'Verify the official institution email before approval.'
        ]);
    }

    $update = $pdo->prepare(
        "UPDATE institute_applications
         SET status = 'approved',
             review_notes = :review_notes
         WHERE id = :id
           AND status <> 'draft'"
    );

    $update->execute([
        'review_notes' => $notes !== '' ? $notes : null,
        'id' => $id
    ]);

    app_api_response(200, [
        'success' => true,
        'approved' => true,
        'invitation_required' => true,
        'invitation_sent' => false,
        'message' =>
            'Institution approved. Send the administrator invitation using the dedicated invitation API.',
        'application' => [
            'id' => (int) $id,
            'status' => 'approved',
            'review_notes' => $notes
        ]
    ]);
}


        $update = $pdo->prepare(
            "UPDATE institute_applications
             SET status = :status,
                 review_notes = :review_notes
             WHERE id = :id
               AND status <> 'draft'"
        );

        $update->execute([
            'status' => $status,
            'review_notes' => $notes !== '' ? $notes : null,
            'id' => $id
        ]);

        app_api_response(200, [
            'success' => true,
            'message' => 'Application updated successfully.',
            'application' => [
                'id' => (int) $id,
                'status' => $status,
                'review_notes' => $notes
            ]
        ]);
    }

    if ($method !== 'GET') {
        header('Allow: GET, POST');
        app_api_response(405, [
            'success' => false,
            'message' => 'Method not allowed.'
        ]);
    }

    /*
    |--------------------------------------------------------------------------
    | APPLICATION DETAIL
    |--------------------------------------------------------------------------
    */
    if (($_GET['action'] ?? '') === 'detail') {
        $id = filter_var(
            $_GET['id'] ?? null,
            FILTER_VALIDATE_INT,
            ['options' => ['min_range' => 1]]
        );

        if (!$id) {
            app_api_response(422, [
                'success' => false,
                'message' => 'A valid application ID is required.'
            ]);
        }

        $stmt = $pdo->prepare(
            "SELECT id, application_number, institution_type,
                    official_name, display_name, website,
                    registration_number, country, state_region,
                    city, postal_code, address,
                    representative_name, representative_designation,
                    official_email, official_phone,
                    estimated_student_count, estimated_mentor_count,
                    department_summary, email_verified_at,
                    status, review_notes, submitted_at,
                    created_at, updated_at
             FROM institute_applications
             WHERE id = :id AND status <> 'draft'
             LIMIT 1"
        );

        $stmt->execute(['id' => $id]);
        $application = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$application) {
            app_api_response(404, [
                'success' => false,
                'message' => 'Application not found.'
            ]);
        }

        app_api_response(200, [
            'success' => true,
            'application' => $application
        ]);
    }

    /*
    |--------------------------------------------------------------------------
    | FILTERS AND PAGINATION
    |--------------------------------------------------------------------------
    */
    $page = max(1, (int) ($_GET['page'] ?? 1));
    $perPage = max(5, min(50, (int) ($_GET['per_page'] ?? 10)));
    $search = trim((string) ($_GET['search'] ?? ''));
    $status = trim((string) ($_GET['status'] ?? ''));
    $type = trim((string) ($_GET['type'] ?? ''));

    $allowedFilters = [
        'submitted',
        'under_review',
        'changes_requested',
        'approved',
        'rejected'
    ];

    $conditions = ["status <> 'draft'"];
    $params = [];

    if ($search !== '') {
        $conditions[] = "(
            application_number LIKE :search_number
            OR official_name LIKE :search_official
            OR display_name LIKE :search_display
            OR representative_name LIKE :search_rep
            OR official_email LIKE :search_email
            OR city LIKE :search_city
            OR state_region LIKE :search_state
        )";

        $term = '%' . $search . '%';

        $params = [
            'search_number' => $term,
            'search_official' => $term,
            'search_display' => $term,
            'search_rep' => $term,
            'search_email' => $term,
            'search_city' => $term,
            'search_state' => $term
        ];
    }

    if ($status !== '') {
        if (!in_array($status, $allowedFilters, true)) {
            app_api_response(422, [
                'success' => false,
                'message' => 'Invalid status filter.'
            ]);
        }

        $conditions[] = 'status = :filter_status';
        $params['filter_status'] = $status;
    }

    if ($type !== '') {
        $allowedTypes = [
            'college',
            'university',
            'school',
            'training_institute',
            'other'
        ];

        if (!in_array($type, $allowedTypes, true)) {
            app_api_response(422, [
                'success' => false,
                'message' => 'Invalid institution type filter.'
            ]);
        }

        $conditions[] = 'institution_type = :filter_type';
        $params['filter_type'] = $type;
    }

    $where = implode(' AND ', $conditions);

    $summaryStmt = $pdo->query(
        "SELECT COUNT(*) AS total,
                SUM(status = 'submitted') AS pending,
                SUM(status = 'under_review') AS under_review,
                SUM(status = 'approved') AS approved
         FROM institute_applications
         WHERE status <> 'draft'"
    );

    $summary = $summaryStmt->fetch(PDO::FETCH_ASSOC) ?: [];

    foreach (['total', 'pending', 'under_review', 'approved'] as $key) {
        $summary[$key] = (int) ($summary[$key] ?? 0);
    }

    $countStmt = $pdo->prepare(
        "SELECT COUNT(*) FROM institute_applications WHERE $where"
    );
    $countStmt->execute($params);
    $totalFiltered = (int) $countStmt->fetchColumn();

    $totalPages = max(1, (int) ceil($totalFiltered / $perPage));
    $page = min($page, $totalPages);
    $offset = ($page - 1) * $perPage;

    $listStmt = $pdo->prepare(
        "SELECT id, application_number, institution_type,
                official_name, display_name,
                representative_name, representative_designation,
                official_email, country, state_region, city,
                status, submitted_at, created_at, updated_at
         FROM institute_applications
         WHERE $where
         ORDER BY COALESCE(submitted_at, created_at) DESC, id DESC
         LIMIT :limit OFFSET :offset"
    );

    foreach ($params as $key => $value) {
        $listStmt->bindValue(':' . $key, $value, PDO::PARAM_STR);
    }

    $listStmt->bindValue(':limit', $perPage, PDO::PARAM_INT);
    $listStmt->bindValue(':offset', $offset, PDO::PARAM_INT);
    $listStmt->execute();

    app_api_response(200, [
        'success' => true,
        'summary' => $summary,
        'applications' => $listStmt->fetchAll(PDO::FETCH_ASSOC),
        'pagination' => [
            'page' => $page,
            'per_page' => $perPage,
            'total' => $totalFiltered,
            'total_pages' => $totalPages
        ]
    ]);

} catch (Throwable $e) {
    error_log(
        '[Foundev Applications API] ' .
        substr($e->getMessage(), 0, 500)
    );

    app_api_response(500, [
        'success' => false,
        'message' => 'Unable to process institute applications.'
    ]);
}
