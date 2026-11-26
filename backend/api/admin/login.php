<?php

/*
|--------------------------------------------------------------------------
| Foundev — Super Admin Login
| File: backend/api/admin/login.php
|--------------------------------------------------------------------------
|
| POST-only JSON endpoint. Accepts { email, password } and establishes an
| isolated admin session. No credentials are hardcoded here and no account is
| created by this endpoint.
|
*/

ini_set('display_errors', '0');
ini_set('display_startup_errors', '0');
ini_set('log_errors', '1');
error_reporting(E_ALL);

require_once __DIR__ . '/../../config/admin-auth.php';

global $pdo;

/*
|--------------------------------------------------------------------------
| Only POST is allowed
|--------------------------------------------------------------------------
*/

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    header('Allow: POST');

    admin_json_response(405, [
        'success' => false,
        'message' => 'Method not allowed.',
    ]);
}

/*
|--------------------------------------------------------------------------
| Database connection guard
|--------------------------------------------------------------------------
*/

if (!isset($pdo) || !($pdo instanceof PDO)) {
    error_log('[Foundev Admin Login] PDO connection unavailable.');

    admin_json_response(500, [
        'success' => false,
        'message' => 'A server error occurred. Please try again later.',
    ]);
}

/*
|--------------------------------------------------------------------------
| Request structure
|--------------------------------------------------------------------------
*/

$contentType = (string) ($_SERVER['CONTENT_TYPE'] ?? '');

if (stripos($contentType, 'application/json') === false) {
    admin_json_response(415, [
        'success' => false,
        'message' => 'Unsupported request format.',
    ]);
}

$rawInput = file_get_contents('php://input');

if ($rawInput === false || trim($rawInput) === '') {
    admin_json_response(400, [
        'success' => false,
        'message' => 'Please enter your email and password.',
    ]);
}

try {
    $input = json_decode($rawInput, true, 512, JSON_THROW_ON_ERROR);
} catch (Throwable $e) {
    admin_json_response(400, [
        'success' => false,
        'message' => 'Invalid request body.',
    ]);
}

if (!is_array($input)) {
    admin_json_response(400, [
        'success' => false,
        'message' => 'Invalid request body.',
    ]);
}

$email = strtolower(trim((string) ($input['email'] ?? '')));
$password = (string) ($input['password'] ?? '');

/*
|--------------------------------------------------------------------------
| Input validation
|--------------------------------------------------------------------------
*/

if ($email === '' || $password === '') {
    admin_json_response(400, [
        'success' => false,
        'message' => 'Please enter your email and password.',
    ]);
}

if (strlen($email) > 254 || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
    admin_json_response(422, [
        'success' => false,
        'message' => 'Enter a valid email address.',
    ]);
}

if (strlen($password) > 1024) {
    admin_json_response(401, [
        'success' => false,
        'message' => 'Invalid email or password.',
    ]);
}

$ipAddress = admin_client_ip();

/*
|--------------------------------------------------------------------------
| Login throttling
|--------------------------------------------------------------------------
| Count recent failed attempts for this email or IP. When the limit is
| reached, reject early with 429. Records live in `admin_login_attempts`.
*/

define('ADMIN_LOGIN_WINDOW_SECONDS', 900);
define('ADMIN_LOGIN_MAX_FAILURES', 5);

function admin_record_attempt(PDO $pdo, string $email, string $ip, bool $successful): void
{
    try {
        $stmt = $pdo->prepare(
            'INSERT INTO admin_login_attempts (email, ip_address, was_successful)
             VALUES (:email, :ip, :successful)'
        );

        $stmt->execute([
            'email'      => $email,
            'ip'         => $ip,
            'successful' => $successful ? 1 : 0,
        ]);

    } catch (Throwable $e) {
        error_log(
            '[Foundev Admin Login] Could not record login attempt: '
            . substr($e->getMessage(), 0, 300)
        );
    }
}

try {
    $cutoff = date('Y-m-d H:i:s', time() - ADMIN_LOGIN_WINDOW_SECONDS);

    $throttle = $pdo->prepare(
        'SELECT COUNT(*) AS failures
         FROM admin_login_attempts
         WHERE was_successful = 0
           AND attempted_at >= :cutoff
           AND (email = :email OR ip_address = :ip)'
    );

    $throttle->execute([
        'cutoff' => $cutoff,
        'email'  => $email,
        'ip'     => $ipAddress,
    ]);

    $failures = (int) $throttle->fetchColumn();

} catch (Throwable $e) {
    error_log(
        '[Foundev Admin Login] Throttle check failed: '
        . substr($e->getMessage(), 0, 300)
    );

    admin_json_response(500, [
        'success' => false,
        'message' => 'A server error occurred. Please try again later.',
    ]);
}

if ($failures >= ADMIN_LOGIN_MAX_FAILURES) {
    error_log('[Foundev Admin Login] Throttled login attempt.');

    admin_json_response(429, [
        'success' => false,
        'message' => 'Too many attempts. Please wait and try again later.',
    ]);
}

/*
|--------------------------------------------------------------------------
| Look up the administrator
|--------------------------------------------------------------------------
*/

try {
    $stmt = $pdo->prepare(
        'SELECT id, full_name, email, password_hash, account_status
         FROM super_admins
         WHERE email = :email
         LIMIT 1'
    );

    $stmt->execute(['email' => $email]);
    $admin = $stmt->fetch();

} catch (Throwable $e) {
    error_log(
        '[Foundev Admin Login] Administrator lookup failed: '
        . substr($e->getMessage(), 0, 300)
    );

    admin_json_response(500, [
        'success' => false,
        'message' => 'A server error occurred. Please try again later.',
    ]);
}

/*
|--------------------------------------------------------------------------
| Verify credentials
|--------------------------------------------------------------------------
| Invalid credentials and disabled accounts return the same generic response
| so the endpoint does not reveal which part failed.
*/

$passwordValid = false;

if ($admin && is_string($admin['password_hash'] ?? null)) {
    $passwordValid = password_verify($password, $admin['password_hash']);
}

$accountActive = $admin
    && strtolower(trim((string) ($admin['account_status'] ?? ''))) === 'active';

if (!$admin || !$passwordValid || !$accountActive) {
    admin_record_attempt($pdo, $email, $ipAddress, false);

    admin_json_response(401, [
        'success' => false,
        'message' => 'Invalid email or password.',
    ]);
}

/*
|--------------------------------------------------------------------------
| Establish the authenticated session
|--------------------------------------------------------------------------
*/

try {
    if (!admin_start_session()) {
        throw new RuntimeException('Admin session could not be started.');
    }

    if (!session_regenerate_id(true)) {
        throw new RuntimeException('Could not regenerate admin session id.');
    }

    $_SESSION['admin_id'] = (int) $admin['id'];
    $_SESSION['admin_authenticated'] = true;
    $_SESSION['admin_authenticated_at'] = time();

} catch (Throwable $e) {
    error_log(
        '[Foundev Admin Login] Session initialization failed: '
        . substr($e->getMessage(), 0, 300)
    );

    admin_json_response(500, [
        'success' => false,
        'message' => 'Unable to sign you in right now. Please try again.',
    ]);
}

/*
|--------------------------------------------------------------------------
| Record the successful login
|--------------------------------------------------------------------------
*/

try {
    $update = $pdo->prepare(
        'UPDATE super_admins
         SET last_login_at = NOW()
         WHERE id = :id'
    );

    $update->execute(['id' => (int) $admin['id']]);

    $clear = $pdo->prepare(
        'DELETE FROM admin_login_attempts
         WHERE was_successful = 0
           AND (email = :email OR ip_address = :ip)'
    );

    $clear->execute([
        'email' => $email,
        'ip'    => $ipAddress,
    ]);

} catch (Throwable $e) {
    error_log(
        '[Foundev Admin Login] Post-login bookkeeping failed: '
        . substr($e->getMessage(), 0, 300)
    );
}

admin_record_attempt($pdo, $email, $ipAddress, true);

/*
|--------------------------------------------------------------------------
| Safe success response
|--------------------------------------------------------------------------
*/

admin_json_response(200, [
    'success' => true,
    'message' => 'Login successful.',
    'admin'   => [
        'id'        => (int) $admin['id'],
        'full_name' => (string) $admin['full_name'],
        'email'     => (string) $admin['email'],
    ],
]);
