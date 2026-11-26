
<?php

/**
 * Foundev — Login API
 * File: backend/auth/login.php
 *
 * Frontend: pages/login.html
 * JavaScript: js/auth.js
 * Database: foundev_db
 * Connection: backend/config/db.php
 * Table: users
 *
 * Required PDO variable: $pdo
 */


ini_set('display_errors', '0');
ini_set('display_startup_errors', '0');
ini_set('log_errors', '1');
error_reporting(E_ALL);

header('Content-Type: application/json; charset=UTF-8');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: same-origin');

/*
|--------------------------------------------------------------------------
| JSON response helper
|--------------------------------------------------------------------------
*/

function foundev_login_response(
    int $status,
    bool $success,
    string $message,
    array $extra = []
): never {
    http_response_code($status);

    echo json_encode(
        array_merge(
            [
                'success' => $success,
                'message' => $message,
            ],
            $extra
        ),
        JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE
    );

    exit;
}

/*
|--------------------------------------------------------------------------
| Request method
|--------------------------------------------------------------------------
*/

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    header('Allow: POST');

    foundev_login_response(
        405,
        false,
        'Method not allowed.'
    );
}

/*
|--------------------------------------------------------------------------
| Database connection
|--------------------------------------------------------------------------
*/

try {
    $dbFile = dirname(__DIR__) . '/config/db.php';

    if (!is_file($dbFile)) {
        error_log(
            '[Foundev Login] Database configuration not found: ' . $dbFile
        );

        foundev_login_response(
            500,
            false,
            'A server error occurred. Please try again later.'
        );
    }

    require_once $dbFile;

    if (!isset($pdo) || !($pdo instanceof PDO)) {
        throw new RuntimeException(
            'Database configuration did not provide a PDO connection.'
        );
    }

    $pdo->setAttribute(
        PDO::ATTR_ERRMODE,
        PDO::ERRMODE_EXCEPTION
    );

    $pdo->setAttribute(
        PDO::ATTR_DEFAULT_FETCH_MODE,
        PDO::FETCH_ASSOC
    );

    $pdo->setAttribute(
        PDO::ATTR_EMULATE_PREPARES,
        false
    );

} catch (Throwable $e) {
    error_log(
        '[Foundev Login] Database initialization failed: '
        . $e->getMessage()
    );

    foundev_login_response(
        500,
        false,
        'A server error occurred. Please try again later.'
    );
}

/*
|--------------------------------------------------------------------------
| Read JSON request
|--------------------------------------------------------------------------
*/

$contentType = $_SERVER['CONTENT_TYPE'] ?? '';

if (stripos($contentType, 'application/json') === false) {
    foundev_login_response(
        415,
        false,
        'Unsupported request format.'
    );
}

$rawInput = file_get_contents('php://input');

if ($rawInput === false || trim($rawInput) === '') {
    foundev_login_response(
        400,
        false,
        'Please enter your email and password.'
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
    foundev_login_response(
        400,
        false,
        'Invalid request format.'
    );
}

if (!is_array($input)) {
    foundev_login_response(
        400,
        false,
        'Invalid request format.'
    );
}

/*
|--------------------------------------------------------------------------
| Validate credentials
|--------------------------------------------------------------------------
*/

$emailValue = $input['email'] ?? '';
$password = $input['password'] ?? '';

if (!is_string($emailValue) || !is_string($password)) {
    foundev_login_response(
        400,
        false,
        'Please enter your email and password.'
    );
}

$email = strtolower(trim($emailValue));

if ($email === '' || $password === '') {
    foundev_login_response(
        400,
        false,
        'Please enter your email and password.'
    );
}

if (
    strlen($email) > 254 ||
    !filter_var($email, FILTER_VALIDATE_EMAIL)
) {
    foundev_login_response(
        422,
        false,
        'Enter a valid email address.'
    );
}

if (strlen($password) > 1024) {
    foundev_login_response(
        401,
        false,
        'Invalid email or password.'
    );
}

/*
|--------------------------------------------------------------------------
| Find user
|--------------------------------------------------------------------------
*/

try {
    $stmt = $pdo->prepare(
        'SELECT
            id,
            full_name,
            email,
            password_hash,
            account_status,
            email_verified_at,
            has_completed_onboarding
         FROM users
         WHERE email = :email
         LIMIT 1'
    );

    $stmt->execute([
        'email' => $email,
    ]);

    $user = $stmt->fetch();

} catch (PDOException $e) {
    error_log(
        '[Foundev Login] User lookup failed: ' . $e->getMessage()
    );

    foundev_login_response(
        500,
        false,
        'A server error occurred. Please try again later.'
    );
}

/*
|--------------------------------------------------------------------------
| Verify password
|--------------------------------------------------------------------------
*/

if (
    !$user ||
    !is_string($user['password_hash'] ?? null) ||
    !password_verify($password, $user['password_hash'])
) {
    foundev_login_response(
        401,
        false,
        'Invalid email or password.'
    );
}

/*
|--------------------------------------------------------------------------
| Verify account status
|--------------------------------------------------------------------------
*/

$accountStatus = strtolower(
    trim((string) ($user['account_status'] ?? ''))
);

if ($accountStatus !== 'active') {
    if ($accountStatus === 'pending') {
        foundev_login_response(
            403,
            false,
            'Please verify your email before logging in.'
        );
    }

    foundev_login_response(
        403,
        false,
        'This account is unavailable. Please contact support.'
    );
}

/*
|--------------------------------------------------------------------------
| Verify email
|--------------------------------------------------------------------------
*/

if (empty($user['email_verified_at'])) {
    foundev_login_response(
        403,
        false,
        'Please verify your email before logging in.'
    );
}

/*
|--------------------------------------------------------------------------
| Start authenticated session
|--------------------------------------------------------------------------
*/

try {
    if (session_status() !== PHP_SESSION_ACTIVE) {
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
            'samesite' => 'Lax',
        ]);

        if (!session_start()) {
            throw new RuntimeException(
                'Unable to start PHP session.'
            );
        }
    }

    if (!session_regenerate_id(true)) {
        throw new RuntimeException(
            'Unable to regenerate session ID.'
        );
    }

    $_SESSION['user_id'] = (int) $user['id'];
    $_SESSION['user_name'] = (string) $user['full_name'];
    $_SESSION['user_email'] = (string) $user['email'];
    $_SESSION['authenticated'] = true;
    $_SESSION['authenticated_at'] = time();

} catch (Throwable $e) {
    error_log(
        '[Foundev Login] Session initialization failed: '
        . $e->getMessage()
    );

    foundev_login_response(
        500,
        false,
        'Unable to sign you in right now. Please try again.'
    );
}

/*
|--------------------------------------------------------------------------
| Send authenticated students to their workspace
|--------------------------------------------------------------------------
*/

$redirect = '../external-users/student/dashboard.html';

/*
|--------------------------------------------------------------------------
| Successful login
|--------------------------------------------------------------------------
*/

foundev_login_response(
    200,
    true,
    'Login successful.',
    [
        'redirect' => $redirect,
    ]
);
