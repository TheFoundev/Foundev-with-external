
<?php

/**
 * Foundev — Institute Student Login API
 * File: backend/api/institute-students/login.php
 *
 * Method: POST
 * Content-Type: application/json
 */

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate');
header('X-Content-Type-Options: nosniff');

/**
 * Return a JSON response and stop execution.
 */
function loginResponse(
    int $status,
    bool $success,
    string $message,
    array $extra = []
): never {
    http_response_code($status);

    echo json_encode(
        array_merge([
            'success' => $success,
            'message' => $message,
        ], $extra),
        JSON_UNESCAPED_SLASHES
    );

    exit;
}

/* ---------------------------------------------------------
   1. Validate request
   --------------------------------------------------------- */

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Allow: POST');

    loginResponse(405, false, 'Method not allowed.');
}

$contentType = $_SERVER['CONTENT_TYPE'] ?? '';

if (stripos($contentType, 'application/json') === false) {
    loginResponse(
        415,
        false,
        'Content-Type must be application/json.'
    );
}

$rawBody = file_get_contents('php://input');

try {
    $payload = json_decode(
        $rawBody ?: '',
        true,
        512,
        JSON_THROW_ON_ERROR
    );
} catch (JsonException $e) {
    loginResponse(400, false, 'Invalid JSON request.');
}

if (!is_array($payload)) {
    loginResponse(400, false, 'Invalid request data.');
}

/*
 * Keep email and password in separate variables.
 * Do not trim or modify the password: spaces may be intentional.
 */
$studentEmail = strtolower(
    trim((string) ($payload['email'] ?? ''))
);

$studentPassword = $payload['password'] ?? '';

if (!is_string($studentPassword)) {
    loginResponse(
        422,
        false,
        'Please enter a valid password.'
    );
}

if (
    $studentEmail === '' ||
    strlen($studentEmail) > 254 ||
    !filter_var($studentEmail, FILTER_VALIDATE_EMAIL)
) {
    loginResponse(
        422,
        false,
        'Please enter a valid email address.'
    );
}

if (
    $studentPassword === '' ||
    strlen($studentPassword) > 1024
) {
    loginResponse(
        422,
        false,
        'Please enter your password.'
    );
}

/* ---------------------------------------------------------
   2. Start secure session
   --------------------------------------------------------- */

$isHttps = isset($_SERVER['HTTPS'])
    && $_SERVER['HTTPS'] !== ''
    && strtolower($_SERVER['HTTPS']) !== 'off';

if (session_status() !== PHP_SESSION_ACTIVE) {
    ini_set('session.use_strict_mode', '1');
    ini_set('session.use_only_cookies', '1');

    session_name('foundev_student_sid');

    session_set_cookie_params([
        'lifetime' => 0,
        'path' => '/',
        'secure' => $isHttps,
        'httponly' => true,
        'samesite' => 'Lax',
    ]);

    if (!session_start()) {
        loginResponse(
            500,
            false,
            'Unable to start a secure session.'
        );
    }
}

/* ---------------------------------------------------------
   3. Connect to database
   --------------------------------------------------------- */

try {
    $dbFile = dirname(__DIR__, 2) . '/config/db.php';

    if (!is_file($dbFile)) {
        throw new RuntimeException(
            'Database configuration file was not found.'
        );
    }

    require_once $dbFile;

    if (!isset($pdo) || !($pdo instanceof PDO)) {
        throw new RuntimeException(
            'PDO database connection is unavailable.'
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
        '[Foundev Student Login] Database error: '
        . $e->getMessage()
    );

    loginResponse(
        500,
        false,
        'A server error occurred. Please try again later.'
    );
}

/* ---------------------------------------------------------
   4. Find student by email
   --------------------------------------------------------- */

try {
    $sql = "
        SELECT
            id,
            full_name,
            email,
            password_hash,
            account_status,
            email_verified_at
        FROM institute_students
        WHERE LOWER(TRIM(email)) = :email
        LIMIT 1
    ";

    $stmt = $pdo->prepare($sql);

    $stmt->execute([
        'email' => $studentEmail,
    ]);

    $student = $stmt->fetch();

} catch (Throwable $e) {
    error_log(
        '[Foundev Student Login] Student lookup error: '
        . $e->getMessage()
    );

    loginResponse(
        500,
        false,
        'A server error occurred. Please try again later.'
    );
}

/* ---------------------------------------------------------
   5. Verify password
   --------------------------------------------------------- */

/*
 * The database column password_hash must contain a hash created
 * using PHP password_hash(), not the original plain-text password.
 */

$storedPasswordHash = $student['password_hash'] ?? null;

if (
    !$student ||
    !is_string($storedPasswordHash) ||
    $storedPasswordHash === '' ||
    !password_verify(
        $studentPassword,
        $storedPasswordHash
    )
) {
    loginResponse(
        401,
        false,
        'Invalid email or password.'
    );
}

/* ---------------------------------------------------------
   6. Check account status
   --------------------------------------------------------- */

$accountStatus = strtolower(
    trim((string) ($student['account_status'] ?? ''))
);

if ($accountStatus !== 'active') {
    loginResponse(
        403,
        false,
        'Your student account is not active. Please contact your institution or Foundev support.'
    );
}

/* ---------------------------------------------------------
   7. Check email verification
   --------------------------------------------------------- */

if (empty($student['email_verified_at'])) {
    loginResponse(
        403,
        false,
        'Please verify your email before logging in.'
    );
}

/* ---------------------------------------------------------
   8. Create authenticated session
   --------------------------------------------------------- */

try {
    if (!session_regenerate_id(true)) {
        throw new RuntimeException(
            'Session ID regeneration failed.'
        );
    }

    $_SESSION['student_id'] = (int) $student['id'];
    $_SESSION['student_name'] = (string) $student['full_name'];
    $_SESSION['student_email'] = (string) $student['email'];
    $_SESSION['student_authenticated'] = true;
    $_SESSION['student_login_time'] = time();

    session_write_close();

} catch (Throwable $e) {
    error_log(
        '[Foundev Student Login] Session error: '
        . $e->getMessage()
    );

    loginResponse(
        500,
        false,
        'Unable to complete login. Please try again.'
    );
}

/* ---------------------------------------------------------
   9. Return success
   --------------------------------------------------------- */

loginResponse(
    200,
    true,
    'Login successful. Welcome back!',
    [
        'redirect' => '/institute-users/student/dashboard.html',
        'student' => [
            'id' => (int) $student['id'],
            'name' => (string) $student['full_name'],
            'email' => (string) $student['email'],
        ],
    ]
);
