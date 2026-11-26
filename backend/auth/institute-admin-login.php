
<?php

/**
 * Foundev Institute Administrator Login API
 * Path: backend/auth/institute-admin-login.php
 */

ini_set('display_errors', '0');
ini_set('log_errors', '1');
error_reporting(E_ALL);

header('Content-Type: application/json; charset=UTF-8');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('X-Content-Type-Options: nosniff');

function foundev_institute_login_response(
    $status,
    $success,
    $message,
    array $extra = []
) {
    http_response_code($status);

    echo json_encode(
        array_merge([
            'success' => $success,
            'message' => $message
        ], $extra),
        JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE
    );

    exit;
}

function foundev_institute_login_log($event, array $details = [])
{
    error_log(
        '[Foundev Institute Login v3] ' . $event . ' ' .
        json_encode(
            $details,
            JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE
        )
    );
}

/*
|--------------------------------------------------------------------------
| Validate request
|--------------------------------------------------------------------------
*/

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    header('Allow: POST');

    foundev_institute_login_response(
        405,
        false,
        'Method not allowed.'
    );
}

$contentType = $_SERVER['CONTENT_TYPE'] ?? '';

if (stripos($contentType, 'application/json') === false) {
    foundev_institute_login_response(
        415,
        false,
        'The login request must use JSON.'
    );
}

/*
|--------------------------------------------------------------------------
| Read JSON request body
|--------------------------------------------------------------------------
*/

$rawInput = file_get_contents('php://input');

if ($rawInput === false || trim($rawInput) === '') {
    foundev_institute_login_response(
        400,
        false,
        'The login request body is empty.'
    );
}

try {
    $input = json_decode(
        $rawInput,
        true,
        512,
        JSON_THROW_ON_ERROR
    );
} catch (JsonException $e) {
    foundev_institute_login_log('JSON parsing failed', [
        'error' => $e->getMessage(),
        'body_bytes' => strlen($rawInput)
    ]);

    foundev_institute_login_response(
        400,
        false,
        'The login request contains invalid JSON.'
    );
}

if (!is_array($input)) {
    foundev_institute_login_response(
        400,
        false,
        'Invalid login request.'
    );
}

$emailValue = $input['email'] ?? null;
$password = $input['password'] ?? null;
$loginPassword = $password;
if (!is_string($emailValue) || !is_string($password)) {
    foundev_institute_login_response(
        400,
        false,
        'Enter your official email and password.'
    );
}

$email = strtolower(trim($emailValue));

if (
    $email === '' ||
    strlen($email) > 254 ||
    !filter_var($email, FILTER_VALIDATE_EMAIL)
) {
    foundev_institute_login_response(
        422,
        false,
        'Enter a valid email address.'
    );
}

if ($password === '' || strlen($password) > 1024) {
    foundev_institute_login_response(
        401,
        false,
        'Invalid email or password.'
    );
}

foundev_institute_login_log('Request received', [
    'marker' => 'LOGIN_API_V3',
    'body_bytes' => strlen($rawInput),
    'email_present' => true,
    'password_bytes' => strlen($loginPassword)
]);

/*
|--------------------------------------------------------------------------
| Connect to database
|--------------------------------------------------------------------------
*/

try {
    $dbFile = dirname(__DIR__) . '/config/db.php';

    if (!is_file($dbFile)) {
        throw new RuntimeException('Database configuration not found.');
    }

    require_once $dbFile;

    if (!isset($pdo) || !($pdo instanceof PDO)) {
        throw new RuntimeException('PDO connection is unavailable.');
    }

    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
    $pdo->setAttribute(PDO::ATTR_EMULATE_PREPARES, false);

} catch (Throwable $e) {
    foundev_institute_login_log('Database initialization failed', [
        'exception' => get_class($e),
        'error' => $e->getMessage()
    ]);

    foundev_institute_login_response(
        500,
        false,
        'A server error occurred. Please try again later.'
    );
}

/*
|--------------------------------------------------------------------------
| Find administrator and institution
|--------------------------------------------------------------------------
*/

try {
    $stmt = $pdo->prepare(
        "SELECT
            ia.id,
            ia.application_id,
            ia.full_name,
            ia.email,
            ia.password_hash,
            ia.account_status,
            app.status AS application_status,
            app.official_email,
            app.email_verified_at
         FROM institute_admins AS ia
         INNER JOIN institute_applications AS app
            ON app.id = ia.application_id
         WHERE LOWER(TRIM(ia.email)) = :email
         LIMIT 1"
    );

    $stmt->execute(['email' => $email]);
    $admin = $stmt->fetch();

} catch (Throwable $e) {
    foundev_institute_login_log('Administrator lookup failed', [
        'exception' => get_class($e),
        'error' => $e->getMessage()
    ]);

    foundev_institute_login_response(
        500,
        false,
        'A server error occurred. Please try again later.'
    );
}

if (!is_array($admin)) {
    foundev_institute_login_response(
        401,
        false,
        'Invalid email or password.'
    );
}

/*
|--------------------------------------------------------------------------
| Fetch the latest hash and verify the password
|--------------------------------------------------------------------------
*/

try {
    $hashStmt = $pdo->prepare(
        'SELECT password_hash
         FROM institute_admins
         WHERE id = :id
           AND LOWER(TRIM(email)) = :email
         LIMIT 1'
    );

    $hashStmt->execute([
        'id' => (int) $admin['id'],
        'email' => $email
    ]);

    $freshHash = $hashStmt->fetchColumn();

    if (!is_string($freshHash) || $freshHash === '') {
        foundev_institute_login_log('Fresh hash not found', [
            'admin_id' => (int) $admin['id'],
            'database' => $pdo->query('SELECT DATABASE()')->fetchColumn()
        ]);

        foundev_institute_login_response(
            401,
            false,
            'Invalid email or password.'
        );
    }

    $initialHash = $admin['password_hash'] ?? null;
    $passwordVerified = password_verify($loginPassword, $freshHash);

    foundev_institute_login_log('Fresh hash verification', [
        'admin_id' => (int) $admin['id'],
        'database' => $pdo->query('SELECT DATABASE()')->fetchColumn(),
        'hash_length' => strlen($freshHash),
        'hash_algorithm' => password_get_info($freshHash)['algoName'],
        'password_bytes' => strlen($loginPassword),
        'password_verified' => $passwordVerified,
        'fresh_hash_matches_initial_hash' =>
            is_string($initialHash) &&
            hash_equals($initialHash, $freshHash)
    ]);

    if (!$passwordVerified) {
        foundev_institute_login_response(
            401,
            false,
            'Invalid email or password.'
        );
    }

} catch (Throwable $e) {
    foundev_institute_login_log('Password verification error', [
        'admin_id' => (int) $admin['id'],
        'exception' => get_class($e),
        'error' => $e->getMessage()
    ]);

    foundev_institute_login_response(
        500,
        false,
        'Unable to verify your credentials right now.'
    );
}

/*
|--------------------------------------------------------------------------
| Check account eligibility
|--------------------------------------------------------------------------
*/

if (
    strtolower(trim((string) ($admin['account_status'] ?? ''))) !== 'active'
) {
    foundev_institute_login_response(
        403,
        false,
        'This administrator account is unavailable. Please contact support.'
    );
}

if (
    strtolower(trim((string) ($admin['application_status'] ?? ''))) !== 'approved'
) {
    foundev_institute_login_response(
        403,
        false,
        'Your institution is not approved for administrator access.'
    );
}

$adminEmail = strtolower(trim((string) ($admin['email'] ?? '')));
$officialEmail = strtolower(trim((string) ($admin['official_email'] ?? '')));

if (
    empty($admin['email_verified_at']) ||
    $officialEmail === '' ||
    $adminEmail !== $officialEmail
) {
    foundev_institute_login_response(
        403,
        false,
        'The institution official email has not been verified.'
    );
}

/*
|--------------------------------------------------------------------------
| Start session
|--------------------------------------------------------------------------
*/

try {
    if (session_status() !== PHP_SESSION_ACTIVE) {
        session_name('foundev_institute_admin_sid');

        $isHttps = (
            isset($_SERVER['HTTPS']) &&
            $_SERVER['HTTPS'] !== '' &&
            strtolower($_SERVER['HTTPS']) !== 'off'
        );

        session_set_cookie_params([
            'lifetime' => 0,
            'path' => '/',
            'secure' => $isHttps,
            'httponly' => true,
            'samesite' => 'Lax'
        ]);

        if (!session_start()) {
            throw new RuntimeException('Unable to start the session.');
        }
    } elseif (session_name() !== 'foundev_institute_admin_sid') {
        throw new RuntimeException('Unexpected session name.');
    }

    if (!session_regenerate_id(true)) {
        throw new RuntimeException('Unable to regenerate session ID.');
    }

    $_SESSION['institute_admin_id'] = (int) $admin['id'];
    $_SESSION['institute_application_id'] = (int) $admin['application_id'];
    $_SESSION['institute_admin_name'] = (string) $admin['full_name'];
    $_SESSION['institute_admin_email'] = (string) $admin['email'];
    $_SESSION['account_type'] = 'institute_admin';
    $_SESSION['authenticated'] = true;
    $_SESSION['authenticated_at'] = time();

} catch (Throwable $e) {
    foundev_institute_login_log('Session initialization failed', [
        'admin_id' => (int) $admin['id'],
        'exception' => get_class($e),
        'error' => $e->getMessage()
    ]);

    foundev_institute_login_response(
        500,
        false,
        'Unable to sign you in right now. Please try again.'
    );
}

/*
|--------------------------------------------------------------------------
| Update last login
|--------------------------------------------------------------------------
*/

try {
    $update = $pdo->prepare(
        'UPDATE institute_admins
         SET last_login_at = UTC_TIMESTAMP()
         WHERE id = :id'
    );

    $update->execute(['id' => (int) $admin['id']]);

} catch (Throwable $e) {
    foundev_institute_login_log('Last login timestamp update failed', [
        'admin_id' => (int) $admin['id'],
        'exception' => get_class($e),
        'error' => $e->getMessage()
    ]);
}

/*
|--------------------------------------------------------------------------
| Successful response
|--------------------------------------------------------------------------
*/

foundev_institute_login_response(
    200,
    true,
    'Institute administrator login successful.',
    [
        'account_type' => 'institute_admin',
        'redirect' => '/institute-users/admin/dashboard.html'
    ]
);
