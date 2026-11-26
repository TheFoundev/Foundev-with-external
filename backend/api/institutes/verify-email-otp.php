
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

function instituteVerifyResponse(int $status, array $body): void
{
    http_response_code($status);
    echo json_encode($body);
    exit;
}

$input = json_decode(file_get_contents('php://input'), true);

if (!is_array($input)) {
    instituteVerifyResponse(400, [
        'success' => false,
        'message' => 'Invalid request body.'
    ]);
}

$email = strtolower(trim((string) ($input['email'] ?? '')));
$otp = trim((string) ($input['otp'] ?? ''));

if (
    !filter_var($email, FILTER_VALIDATE_EMAIL)
    || strlen($email) > 254
    || !preg_match('/^\d{6}$/', $otp)
) {
    instituteVerifyResponse(422, [
        'success' => false,
        'message' => 'Enter a valid email address and six-digit code.'
    ]);
}

try {
    $pdo->beginTransaction();

    $stmt = $pdo->prepare(
        'SELECT id, otp_hash, expires_at, attempts, verified_at
         FROM institute_email_verifications
         WHERE email = :email
         LIMIT 1
         FOR UPDATE'
    );

    $stmt->execute(['email' => $email]);
    $record = $stmt->fetch();

    if (!$record) {
        $pdo->rollBack();

        instituteVerifyResponse(400, [
            'success' => false,
            'message' => 'Request a verification code first.'
        ]);
    }

    if (!empty($record['verified_at'])) {
        $pdo->commit();

        instituteVerifyResponse(200, [
            'success' => true,
            'verified' => true,
            'email' => $email,
            'message' => 'This email has already been verified.'
        ]);
    }

    if (strtotime($record['expires_at']) <= time()) {
        $pdo->commit();

        instituteVerifyResponse(400, [
            'success' => false,
            'message' => 'This code has expired. Request a new code.'
        ]);
    }

    if ((int) $record['attempts'] >= 5) {
        $pdo->commit();

        instituteVerifyResponse(429, [
            'success' => false,
            'message' => 'Too many incorrect attempts. Request a new code.'
        ]);
    }

    if (!password_verify($otp, $record['otp_hash'])) {
        $stmt = $pdo->prepare(
            'UPDATE institute_email_verifications
             SET attempts = attempts + 1
             WHERE id = :id'
        );

        $stmt->execute(['id' => $record['id']]);
        $pdo->commit();

        instituteVerifyResponse(400, [
            'success' => false,
            'message' => 'Incorrect code. Check it and try again.'
        ]);
    }

    $stmt = $pdo->prepare(
        'UPDATE institute_email_verifications
         SET verified_at = NOW()
         WHERE id = :id'
    );

    $stmt->execute(['id' => $record['id']]);
    $pdo->commit();

    instituteVerifyResponse(200, [
        'success' => true,
        'verified' => true,
        'email' => $email,
        'message' => 'Official email verified successfully.'
    ]);

} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }

    error_log(
        '[Foundev] Institute OTP verification failed: ' .
        substr($e->getMessage(), 0, 300)
    );

    instituteVerifyResponse(500, [
        'success' => false,
        'message' => 'A server error occurred. Please try again later.'
    ]);
}
