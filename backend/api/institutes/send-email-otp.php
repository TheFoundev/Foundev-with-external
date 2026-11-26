
<?php

header('Content-Type: application/json; charset=UTF-8');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Allow: POST');
    http_response_code(405);
    echo json_encode([
        'success' => false,
        'message' => 'Only POST requests are allowed.'
    ]);
    exit;
}

require_once __DIR__ . '/../../config/db.php';
require_once __DIR__ . '/../../config/resend.php';

function instituteOtpResponse(int $status, array $body): void
{
    http_response_code($status);
    echo json_encode($body);
    exit;
}

$input = json_decode(file_get_contents('php://input'), true);

if (!is_array($input)) {
    instituteOtpResponse(400, [
        'success' => false,
        'message' => 'Invalid request body.'
    ]);
}

$email = strtolower(trim((string) ($input['email'] ?? '')));

if (
    $email === ''
    || strlen($email) > 254
    || !filter_var($email, FILTER_VALIDATE_EMAIL)
) {
    instituteOtpResponse(422, [
        'success' => false,
        'message' => 'Enter a valid official email address.'
    ]);
}

try {
    $stmt = $pdo->prepare(
        'SELECT id, last_sent_at
         FROM institute_email_verifications
         WHERE email = :email
         LIMIT 1'
    );
    $stmt->execute(['email' => $email]);
    $existing = $stmt->fetch();

    // Limit repeated sends to one per 60 seconds for each email.
    if ($existing) {
        $lastSent = strtotime($existing['last_sent_at']);

        if ($lastSent !== false && (time() - $lastSent) < 60) {
            instituteOtpResponse(429, [
                'success' => false,
                'message' => 'Please wait 60 seconds before requesting another code.'
            ]);
        }
    }

    $otp = (string) random_int(100000, 999999);
    $otpHash = password_hash($otp, PASSWORD_DEFAULT);

    if ($otpHash === false) {
        throw new RuntimeException('Could not hash verification code.');
    }

    $now = date('Y-m-d H:i:s');
    $expiresAt = date('Y-m-d H:i:s', time() + 600);

    if ($existing) {
        $stmt = $pdo->prepare(
            'UPDATE institute_email_verifications
             SET otp_hash = :otp_hash,
                 expires_at = :expires_at,
                 last_sent_at = :last_sent_at,
                 attempts = 0,
                 verified_at = NULL
             WHERE id = :id'
        );

        $stmt->execute([
            'otp_hash' => $otpHash,
            'expires_at' => $expiresAt,
            'last_sent_at' => $now,
            'id' => $existing['id']
        ]);
    } else {
        $stmt = $pdo->prepare(
            'INSERT INTO institute_email_verifications
                (email, otp_hash, expires_at, last_sent_at, attempts)
             VALUES
                (:email, :otp_hash, :expires_at, :last_sent_at, 0)'
        );

        $stmt->execute([
            'email' => $email,
            'otp_hash' => $otpHash,
            'expires_at' => $expiresAt,
            'last_sent_at' => $now
        ]);
    }

    $safeEmail = htmlspecialchars(
        $email,
        ENT_QUOTES | ENT_SUBSTITUTE,
        'UTF-8'
    );

    $html = '
        <div style="font-family:Arial,sans-serif;max-width:560px;margin:auto;padding:28px;color:#1F150C">
            <h2 style="margin-bottom:8px">Verify your official email</h2>
            <p>Use this code to continue your Foundev institute partnership application.</p>
            <div style="margin:24px 0;padding:20px;background:#F7F4EE;border-radius:12px;text-align:center">
                <span style="font-size:32px;font-weight:700;letter-spacing:8px">'
                    . $otp .
                '</span>
            </div>
            <p>This code expires in 10 minutes.</p>
            <p style="color:#766D60;font-size:13px">If you did not request this code, you can ignore this email.</p>
            <p style="color:#766D60;font-size:12px">Requested for: '
                . $safeEmail .
            '</p>
        </div>
    ';

    if (!foundev_send_email(
        $email,
        'Verify your official email — Foundev',
        $html
    )) {
        instituteOtpResponse(502, [
            'success' => false,
            'message' => 'We could not send the verification email. Please try again later.'
        ]);
    }

    instituteOtpResponse(200, [
        'success' => true,
        'message' => 'Verification code sent. Check your inbox and spam folder.',
        'expires_in' => 600,
        'resend_after' => 60
    ]);

} catch (Throwable $e) {
    error_log(
        '[Foundev] Institute OTP send failed: ' .
        substr($e->getMessage(), 0, 300)
    );

    instituteOtpResponse(500, [
        'success' => false,
        'message' => 'A server error occurred. Please try again later.'
    ]);
}
