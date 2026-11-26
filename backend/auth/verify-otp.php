<?php

/**
 * Foundev - Email OTP Verification
 */

declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');

/**
 * Send a JSON response and stop execution.
 */
function verify_json_response(
    int $statusCode,
    bool $success,
    string $message,
    ?string $redirect = null
): void {
    http_response_code($statusCode);

    $response = [
        'success' => $success,
        'message' => $message,
    ];

    if ($redirect !== null) {
        $response['redirect'] = $redirect;
    }

    echo json_encode($response);
    exit;
}

/**
 * Only POST requests are allowed.
 */
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Allow: POST');

    verify_json_response(
        405,
        false,
        'Method not allowed.'
    );
}

/**
 * Read and validate the incoming JSON.
 */
$input = json_decode(
    file_get_contents('php://input'),
    true
);

if (!is_array($input)) {
    verify_json_response(
        400,
        false,
        'Invalid request.'
    );
}

$email = strtolower(trim((string) ($input['email'] ?? '')));
$otp = trim((string) ($input['otp'] ?? ''));

if (
    !filter_var($email, FILTER_VALIDATE_EMAIL)
    || !preg_match('/^[0-9]{6}$/', $otp)
) {
    verify_json_response(
        422,
        false,
        'Enter a valid email address and six-digit verification code.'
    );
}

/**
 * Database connection.
 */
require_once __DIR__ . '/../config/db.php';

try {
    $pdo->beginTransaction();

    /**
     * Lock the account and OTP record while verifying the code.
     */
    $stmt = $pdo->prepare(
        'SELECT
            u.id,
            u.full_name,
            u.email,
            u.account_status,
            u.email_verified_at,
            ev.otp_hash,
            ev.expires_at,
            ev.attempts,
            (ev.expires_at <= UTC_TIMESTAMP()) AS is_expired
        FROM users AS u
        INNER JOIN email_verifications AS ev
            ON ev.user_id = u.id
        WHERE u.email = :email
        LIMIT 1
        FOR UPDATE'
    );

    $stmt->execute([
        'email' => $email,
    ]);

    $record = $stmt->fetch(PDO::FETCH_ASSOC);

    /**
     * No matching account or verification record.
     */
    if (!$record) {
        $pdo->rollBack();

        verify_json_response(
            400,
            false,
            'Verification could not be completed. Request a new code if needed.'
        );
    }

    /**
     * Account already activated.
     */
    if ($record['account_status'] === 'active') {
        $pdo->commit();

        verify_json_response(
            200,
            true,
            'Your email is already verified. You can log in.',
            'login.html'
        );
    }

    /**
     * Only pending accounts can be activated.
     */
    if ($record['account_status'] !== 'pending') {
        $pdo->rollBack();

        verify_json_response(
            403,
            false,
            'This account cannot be verified.'
        );
    }

    /**
     * Reject expired OTPs.
     */
    if ((int) $record['is_expired'] === 1) {
        $delete = $pdo->prepare(
            'DELETE FROM email_verifications
             WHERE user_id = :user_id'
        );

        $delete->execute([
            'user_id' => $record['id'],
        ]);

        $pdo->commit();

        verify_json_response(
            400,
            false,
            'Your verification code has expired. Request a new code.'
        );
    }

    /**
     * Limit incorrect attempts.
     */
    if ((int) $record['attempts'] >= 5) {
        $pdo->commit();

        verify_json_response(
            429,
            false,
            'Too many incorrect attempts. Request a new code.'
        );
    }

    /**
     * Verify the submitted OTP against its stored hash.
     */
    if (!password_verify($otp, $record['otp_hash'])) {
        $update = $pdo->prepare(
            'UPDATE email_verifications
             SET attempts = attempts + 1
             WHERE user_id = :user_id'
        );

        $update->execute([
            'user_id' => $record['id'],
        ]);

        $pdo->commit();

        verify_json_response(
            400,
            false,
            'The verification code is incorrect.'
        );
    }

    /**
     * Activate the account only after successful OTP verification.
     */
    $activate = $pdo->prepare(
        "UPDATE users
         SET account_status = 'active',
             email_verified_at = UTC_TIMESTAMP()
         WHERE id = :user_id
           AND account_status = 'pending'"
    );

    $activate->execute([
        'user_id' => $record['id'],
    ]);

    if ($activate->rowCount() !== 1) {
        throw new RuntimeException(
            'Account activation failed.'
        );
    }

    /**
     * Remove the used OTP.
     */
    $delete = $pdo->prepare(
        'DELETE FROM email_verifications
         WHERE user_id = :user_id'
    );

    $delete->execute([
        'user_id' => $record['id'],
    ]);

    /**
     * Commit the database changes before authenticating the user.
     */
    $pdo->commit();

    /**
     * Start an authenticated session.
     */
    if (session_status() !== PHP_SESSION_ACTIVE) {
        session_start();
    }

    session_regenerate_id(true);

    $_SESSION['user_id'] = (int) $record['id'];
    $_SESSION['user_name'] = (string) $record['full_name'];
    $_SESSION['user_email'] = (string) $record['email'];
    $_SESSION['authenticated'] = true;
    $_SESSION['authenticated_at'] = time();

    /**
     * Redirect newly verified users to the Foundev onboarding page.
     */
    verify_json_response(
        200,
        true,
        'Email verified successfully. Welcome to Foundev.',
        '/pages/choose-path.html'
    );

} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }

    error_log(
        '[Foundev] OTP verification failed: ' . $e->getMessage()
    );

    verify_json_response(
        500,
        false,
        'Verification could not be completed right now. Please try again.'
    );
}