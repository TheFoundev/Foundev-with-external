
<?php

/**
 * Foundev - Institute Administrator Signup API
 * File: backend/api/institutes/signup.php
 *
 * GET ?token=... : Verify invitation
 * POST           : Create administrator account
 */

ini_set('display_errors', '0');
ini_set('display_startup_errors', '0');
ini_set('log_errors', '1');
error_reporting(E_ALL);

header('Content-Type: application/json; charset=UTF-8');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');

function signup_response($status, array $data)
{
    http_response_code($status);

    echo json_encode(
        $data,
        JSON_UNESCAPED_UNICODE |
        JSON_UNESCAPED_SLASHES |
        JSON_INVALID_UTF8_SUBSTITUTE
    );

    exit;
}

function signup_log($event, array $details = [])
{
    error_log(
        '[Foundev Institute Signup] ' . $event . ' ' .
        json_encode($details, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE)
    );
}

function signup_valid_token($token)
{
    return is_string($token) &&
        preg_match('/\A[a-f0-9]{64}\z/i', $token) === 1;
}

function signup_get_invitation(PDO $pdo, $token, $lock = false)
{
    if (!signup_valid_token($token)) {
        return null;
    }

    $sql = "SELECT
                i.id AS invitation_id,
                i.application_id,
                LOWER(TRIM(i.email)) AS email,
                a.official_name,
                a.display_name
            FROM institute_admin_invitations i
            INNER JOIN institute_applications a
                ON a.id = i.application_id
            WHERE i.token_hash = :token_hash
              AND i.used_at IS NULL
              AND i.expires_at > UTC_TIMESTAMP()
              AND a.status = 'approved'
              AND a.email_verified_at IS NOT NULL
              AND LOWER(TRIM(a.official_email)) = LOWER(TRIM(i.email))
            LIMIT 1";

    if ($lock) {
        $sql .= ' FOR UPDATE';
    }

    $stmt = $pdo->prepare($sql);
    $stmt->execute([
        'token_hash' => hash('sha256', $token)
    ]);

    $row = $stmt->fetch(PDO::FETCH_ASSOC);

    return $row ?: null;
}

/*
|--------------------------------------------------------------------------
| Database connection
|--------------------------------------------------------------------------
*/

try {
    $dbFile = dirname(__DIR__, 2) . '/config/db.php';

    if (!is_file($dbFile)) {
        throw new RuntimeException('Database configuration file not found.');
    }

    require_once $dbFile;

    if (!isset($pdo) || !($pdo instanceof PDO)) {
        throw new RuntimeException('PDO connection is unavailable.');
    }

    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
    $pdo->setAttribute(PDO::ATTR_EMULATE_PREPARES, false);

} catch (Throwable $e) {
    signup_log('Database initialization failed', [
        'exception' => get_class($e),
        'error' => $e->getMessage()
    ]);

    signup_response(500, [
        'success' => false,
        'message' => 'Unable to connect to the service. Please try again later.'
    ]);
}

$method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');

/*
|--------------------------------------------------------------------------
| GET: Verify invitation
|--------------------------------------------------------------------------
*/

if ($method === 'GET') {
    $token = trim((string) ($_GET['token'] ?? ''));

    try {
        $invitation = signup_get_invitation($pdo, $token);

        if (!$invitation) {
            signup_response(400, [
                'success' => false,
                'message' => 'This invitation is invalid, expired, already used, or no longer eligible.'
            ]);
        }

        signup_response(200, [
            'success' => true,
            'message' => 'Invitation verified.',
            'institution' => $invitation['display_name'] ?: $invitation['official_name'],
            'email' => $invitation['email']
        ]);

    } catch (Throwable $e) {
        signup_log('Invitation verification failed', [
            'exception' => get_class($e),
            'error' => $e->getMessage()
        ]);

        signup_response(500, [
            'success' => false,
            'message' => 'Unable to verify the invitation right now.'
        ]);
    }
}

/*
|--------------------------------------------------------------------------
| POST: Create administrator
|--------------------------------------------------------------------------
*/

if ($method !== 'POST') {
    header('Allow: GET, POST');

    signup_response(405, [
        'success' => false,
        'message' => 'Method not allowed.'
    ]);
}

$contentType = $_SERVER['CONTENT_TYPE'] ?? '';

if (stripos($contentType, 'application/json') === false) {
    signup_response(415, [
        'success' => false,
        'message' => 'Unsupported request format.'
    ]);
}

$raw = file_get_contents('php://input');

try {
    $input = json_decode($raw ?: '', true, 512, JSON_THROW_ON_ERROR);
} catch (JsonException $e) {
    signup_response(400, [
        'success' => false,
        'message' => 'Invalid request format.'
    ]);
}

if (!is_array($input)) {
    signup_response(400, [
        'success' => false,
        'message' => 'Please complete the required fields.'
    ]);
}

$tokenValue = $input['token'] ?? null;
$nameValue = $input['full_name'] ?? null;
$password = $input['password'] ?? null;
$confirmPassword = $input['confirm_password'] ?? null;

if (
    !is_string($tokenValue) ||
    !is_string($nameValue) ||
    !is_string($password) ||
    !is_string($confirmPassword)
) {
    signup_response(422, [
        'success' => false,
        'message' => 'Enter valid signup details.'
    ]);
}

$token = trim($tokenValue);
$fullName = trim($nameValue);

if (!signup_valid_token($token)) {
    signup_response(400, [
        'success' => false,
        'message' => 'The invitation token is invalid.'
    ]);
}

if (
    $fullName === '' ||
    strlen($fullName) > 150 ||
    preg_match('/[\x00-\x1F\x7F]/', $fullName)
) {
    signup_response(422, [
        'success' => false,
        'message' => 'Enter a valid full name of up to 150 characters.'
    ]);
}

if (strlen($password) < 12 || strlen($password) > 72) {
    signup_response(422, [
        'success' => false,
        'message' => 'Password must contain 12–72 bytes.'
    ]);
}

if (!hash_equals($password, $confirmPassword)) {
    signup_response(422, [
        'success' => false,
        'message' => 'Passwords do not match.'
    ]);
}

$passwordHash = password_hash($password, PASSWORD_DEFAULT);

if (!is_string($passwordHash) || $passwordHash === '') {
    signup_response(500, [
        'success' => false,
        'message' => 'Unable to create the account right now.'
    ]);
}

/*
|--------------------------------------------------------------------------
| Atomic account creation and invitation consumption
|--------------------------------------------------------------------------
*/

try {
    $pdo->beginTransaction();

    $invitation = signup_get_invitation($pdo, $token, true);

    if (!$invitation) {
        $pdo->rollBack();

        signup_response(400, [
            'success' => false,
            'message' => 'This invitation is invalid, expired, already used, or no longer eligible.'
        ]);
    }

    $check = $pdo->prepare(
        'SELECT id
         FROM institute_admins
         WHERE application_id = :application_id
            OR LOWER(TRIM(email)) = :email
         LIMIT 1'
    );

    $check->execute([
        'application_id' => (int) $invitation['application_id'],
        'email' => $invitation['email']
    ]);

    if ($check->fetch()) {
        $pdo->rollBack();

        signup_response(409, [
            'success' => false,
            'message' => 'An administrator account already exists for this institution or email.'
        ]);
    }

    $insert = $pdo->prepare(
        "INSERT INTO institute_admins
            (application_id, full_name, email, password_hash)
         VALUES
            (:application_id, :full_name, :email, :password_hash)"
    );

    $insert->execute([
        'application_id' => (int) $invitation['application_id'],
        'full_name' => $fullName,
        'email' => $invitation['email'],
        'password_hash' => $passwordHash
    ]);

    $adminId = (int) $pdo->lastInsertId();

    $consume = $pdo->prepare(
        'UPDATE institute_admin_invitations
         SET used_at = UTC_TIMESTAMP()
         WHERE id = :id AND used_at IS NULL'
    );

    $consume->execute([
        'id' => (int) $invitation['invitation_id']
    ]);

    if ($consume->rowCount() !== 1) {
        throw new RuntimeException('Invitation could not be marked as used.');
    }

    /*
     * Read back the saved hash and verify the original password.
     */
    $verify = $pdo->prepare(
        'SELECT password_hash
         FROM institute_admins
         WHERE id = :id
         LIMIT 1'
    );

    $verify->execute(['id' => $adminId]);
    $storedHash = $verify->fetchColumn();

    $hashVerified = (
        is_string($storedHash) &&
        password_verify($password, $storedHash)
    );

    signup_log('Stored password verification', [
        'admin_id' => $adminId,
        'application_id' => (int) $invitation['application_id'],
        'database' => $pdo->query('SELECT DATABASE()')->fetchColumn(),
        'hash_present' => is_string($storedHash) && $storedHash !== '',
        'hash_length' => is_string($storedHash) ? strlen($storedHash) : null,
        'password_verified' => $hashVerified
    ]);

    if (!$hashVerified) {
        throw new RuntimeException('Stored password hash verification failed.');
    }

    $pdo->commit();

    signup_log('Account created successfully', [
        'admin_id' => $adminId,
        'application_id' => (int) $invitation['application_id'],
        'database' => $pdo->query('SELECT DATABASE()')->fetchColumn()
    ]);

    signup_response(201, [
        'success' => true,
        'message' => 'Institute administrator account created. You can now sign in.',
        'redirect' => '/pages/institute-admin-login.html'
    ]);

} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }

    signup_log('Account creation failed', [
        'exception' => get_class($e),
        'error' => $e->getMessage()
    ]);

    if ($e instanceof PDOException && $e->getCode() === '23000') {
        signup_response(409, [
            'success' => false,
            'message' => 'An administrator account already exists for this institution or email.'
        ]);
    }

    signup_response(500, [
        'success' => false,
        'message' => 'Unable to complete signup. Please check the server error log.'
    ]);
}
