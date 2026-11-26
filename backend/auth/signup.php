<?php

header('Content-Type: application/json; charset=utf-8');

function signup_response(
    bool $success,
    string $message,
    int $status = 200
): never {
    http_response_code($status);

    echo json_encode([
        'success' => $success,
        'message' => $message,
    ]);

    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Allow: POST');
    signup_response(false, 'Method not allowed.', 405);
}

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../config/resend.php';

$data = json_decode(
    file_get_contents('php://input'),
    true
);

if (!is_array($data)) {
    signup_response(false, 'Invalid request.', 400);
}

$name = trim((string) ($data['full_name'] ?? ''));
$email = strtolower(trim((string) ($data['email'] ?? '')));
$password = (string) ($data['password'] ?? '');

if (
    $name === ''
    || mb_strlen($name) > 100
    || !filter_var($email, FILTER_VALIDATE_EMAIL)
    || strlen($email) > 254
    || strlen($password) < 8
    || strlen($password) > 72
) {
    signup_response(
        false,
        'Enter a valid name and email, and a password between 8 and 72 bytes.',
        422
    );
}

/*
 * Use a short transaction for database work only.
 * Never keep a transaction open while waiting for Resend.
 */

$otp = (string) random_int(100000, 999999);
$otpHash = password_hash($otp, PASSWORD_DEFAULT);
$passwordHash = password_hash($password, PASSWORD_DEFAULT);

try {
    $pdo->beginTransaction();

    $stmt = $pdo->prepare(
        'SELECT id, account_status
         FROM users
         WHERE email = :email
         LIMIT 1
         FOR UPDATE'
    );

    $stmt->execute(['email' => $email]);
    $user = $stmt->fetch();

    if ($user && $user['account_status'] !== 'pending') {
        $pdo->rollBack();

        signup_response(
            false,
            'Unable to create an account with these details. Try signing in instead.',
            409
        );
    }

    if ($user) {
        $userId = (int) $user['id'];

        // Preserve the existing pending account credentials.
        // A repeated signup must not silently replace its password.
    } else {
        $stmt = $pdo->prepare(
            "INSERT INTO users
                (full_name, email, password_hash, account_status)
             VALUES
                (:name, :email, :password_hash, 'pending')"
        );

        $stmt->execute([
            'name' => $name,
            'email' => $email,
            'password_hash' => $passwordHash,
        ]);

        $userId = (int) $pdo->lastInsertId();
    }

    $stmt = $pdo->prepare(
        'INSERT INTO email_verifications
            (user_id, otp_hash, expires_at, last_sent_at, attempts)
         VALUES
            (:user_id, :otp_hash, DATE_ADD(UTC_TIMESTAMP(), INTERVAL 10 MINUTE),
             UTC_TIMESTAMP(), 0)
         ON DUPLICATE KEY UPDATE
            otp_hash = VALUES(otp_hash),
            expires_at = VALUES(expires_at),
            last_sent_at = VALUES(last_sent_at),
            attempts = 0'
    );

    $stmt->execute([
        'user_id' => $userId,
        'otp_hash' => $otpHash,
    ]);

    $pdo->commit();

} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }

    error_log('[Foundev] Signup database operation failed.');

    signup_response(
        false,
        'We could not process your signup. Please try again.',
        500
    );
}

/*
 * Send email after committing the database transaction.
 * The OTP is never stored in plaintext in MySQL.
 */

$safeName = htmlspecialchars(
    $name,
    ENT_QUOTES | ENT_SUBSTITUTE,
    'UTF-8'
);

$html = '
<div style="font-family:Arial,sans-serif;max-width:480px;margin:auto">
    <h2>Verify your Foundev email</h2>
    <p>Hello ' . $safeName . ',</p>
    <p>Use this verification code to continue:</p>
    <p style="font-size:30px;font-weight:bold;letter-spacing:8px">'
        . $otp .
    '</p>
    <p>This code expires in 10 minutes. If you did not request it,
    you can ignore this email.</p>
</div>';

if (!foundev_send_email(
    $email,
    'Your Foundev verification code',
    $html
)) {
    signup_response(
        false,
        'Your signup could not be completed right now. Please try again shortly.',
        503
    );
}

signup_response(
    true,
    'Verification code sent. Check your email.',
    200
);
