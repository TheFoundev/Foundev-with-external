
<?php

/**
 * Foundev — Institution Admin Invitation API
 * File: backend/api/institutes/send-invitation.php
 *
 * Method: POST
 * Requires an authenticated Super Admin session.
 *
 * JSON request:
 * {
 *   "application_id": 123,
 *   "email": "admin@institution.edu"
 * }
 */

ini_set('display_errors', '0');
ini_set('log_errors', '1');
error_reporting(E_ALL);

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate');
header('X-Content-Type-Options: nosniff');

function institute_invitation_response(
    int $status,
    array $data
): void {
    http_response_code($status);
    echo json_encode(
        $data,
        JSON_UNESCAPED_SLASHES |
        JSON_UNESCAPED_UNICODE |
        JSON_INVALID_UTF8_SUBSTITUTE
    );
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    header('Allow: POST');

    institute_invitation_response(405, [
        'success' => false,
        'message' => 'Method not allowed. Use POST.'
    ]);
}

require_once __DIR__ . '/../../config/db.php';
require_once __DIR__ . '/../../config/admin-auth.php';
require_once __DIR__ . '/../../config/resend.php';

function institute_invitation_signup_url(string $token): string
{
    $baseUrl = rtrim(
        trim((string) (getenv('FOUNDEV_BASE_URL') ?: 'http://localhost')),
        '/'
    );

    if (!filter_var($baseUrl, FILTER_VALIDATE_URL)) {
        throw new RuntimeException('Invalid Foundev base URL.');
    }

    $parts = parse_url($baseUrl);

    if (
        !is_array($parts) ||
        !isset($parts['scheme'], $parts['host']) ||
        !in_array(
            strtolower($parts['scheme']),
            ['http', 'https'],
            true
        ) ||
        isset($parts['user']) ||
        isset($parts['pass']) ||
        isset($parts['query']) ||
        isset($parts['fragment'])
    ) {
        throw new RuntimeException('Invalid Foundev base URL.');
    }

    $scheme = strtolower($parts['scheme']);
    $host = strtolower($parts['host']);

    $isLocal = in_array(
        $host,
        ['localhost', '127.0.0.1', '::1'],
        true
    );

    if ($scheme !== 'https' && !$isLocal) {
        throw new RuntimeException(
            'HTTPS is required for production signup links.'
        );
    }

    return $baseUrl . '/institute-signup.html?token=' .
        rawurlencode($token);
}

function institute_invitation_escape(string $value): string
{
    return htmlspecialchars(
        $value,
        ENT_QUOTES | ENT_SUBSTITUTE,
        'UTF-8'
    );
}

try {
    /*
     * 1. Verify Super Admin authentication.
     */
    if (!isset($pdo) || !($pdo instanceof PDO)) {
        institute_invitation_response(500, [
            'success' => false,
            'message' => 'Database connection unavailable.'
        ]);
    }

    if (admin_current($pdo) === null) {
        institute_invitation_response(401, [
            'success' => false,
            'message' => 'Super Admin authentication is required.'
        ]);
    }

    /*
     * 2. Read request data.
     */
    $input = json_decode(
        file_get_contents('php://input') ?: '',
        true
    );

    if (!is_array($input)) {
        institute_invitation_response(400, [
            'success' => false,
            'message' => 'Invalid JSON request.'
        ]);
    }

    $applicationId = filter_var(
        $input['application_id'] ?? null,
        FILTER_VALIDATE_INT,
        ['options' => ['min_range' => 1]]
    );

    if ($applicationId === false || $applicationId === null) {
        institute_invitation_response(422, [
            'success' => false,
            'message' => 'A valid application ID is required.'
        ]);
    }

    $requestedEmail = strtolower(trim(
        (string) ($input['email'] ?? '')
    ));

    if (
        !filter_var($requestedEmail, FILTER_VALIDATE_EMAIL) ||
        strlen($requestedEmail) > 254
    ) {
        institute_invitation_response(422, [
            'success' => false,
            'message' => 'Enter a valid recipient email address.'
        ]);
    }

    /*
     * 3. Retrieve the application.
     */
    $stmt = $pdo->prepare(
        'SELECT
            id,
            official_name,
            display_name,
            official_email,
            email_verified_at,
            status
         FROM institute_applications
         WHERE id = :id
         LIMIT 1'
    );

    $stmt->execute(['id' => $applicationId]);
    $application = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$application) {
        institute_invitation_response(404, [
            'success' => false,
            'message' => 'Institution application not found.'
        ]);
    }

    /*
     * 4. Require approved status and verified official email.
     */
    if ($application['status'] !== 'approved') {
        institute_invitation_response(409, [
            'success' => false,
            'message' => 'Approve the institution before sending an invitation.'
        ]);
    }

    if (empty($application['email_verified_at'])) {
        institute_invitation_response(409, [
            'success' => false,
            'message' => 'The institution official email is not verified.'
        ]);
    }

    $officialEmail = strtolower(trim(
        (string) $application['official_email']
    ));

    /*
     * The recipient must match the verified official email.
     * Editing the form cannot bypass this server-side check.
     */
    if (
        !filter_var($officialEmail, FILTER_VALIDATE_EMAIL) ||
        $requestedEmail !== $officialEmail
    ) {
        institute_invitation_response(422, [
            'success' => false,
            'message' =>
                'The recipient must match the institution verified official email.'
        ]);
    }

    /*
     * 5. Prevent invitations for an existing admin account.
     */
    $stmt = $pdo->prepare(
        'SELECT id
         FROM institute_admins
         WHERE application_id = :application_id
         LIMIT 1'
    );

    $stmt->execute([
        'application_id' => $applicationId
    ]);

    if ($stmt->fetch(PDO::FETCH_ASSOC)) {
        institute_invitation_response(409, [
            'success' => false,
            'message' => 'An institution admin account already exists.'
        ]);
    }

    /*
     * 6. Create a secure token and signup URL.
     */
    $token = bin2hex(random_bytes(32));
    $tokenHash = hash('sha256', $token);
    $signupUrl = institute_invitation_signup_url($token);

    $institutionName = trim(
        (string) (
            $application['display_name'] ?:
            $application['official_name']
        )
    );

    if ($institutionName === '') {
        $institutionName = 'your institution';
    }

    $expiresAt = (new DateTimeImmutable(
        'now',
        new DateTimeZone('UTC')
    ))->modify('+24 hours')->format('Y-m-d H:i:s');

    /*
     * 7. Save the invitation.
     *
     * Only the token hash is stored. Previous unused invitations
     * for this application are invalidated.
     */
    $pdo->beginTransaction();

    try {
        $stmt = $pdo->prepare(
            'UPDATE institute_admin_invitations
             SET used_at = UTC_TIMESTAMP()
             WHERE application_id = :application_id
               AND used_at IS NULL'
        );

        $stmt->execute([
            'application_id' => $applicationId
        ]);

        $stmt = $pdo->prepare(
            'INSERT INTO institute_admin_invitations
                (application_id, email, token_hash, expires_at)
             VALUES
                (:application_id, :email, :token_hash, :expires_at)'
        );

        $stmt->execute([
            'application_id' => $applicationId,
            'email' => $officialEmail,
            'token_hash' => $tokenHash,
            'expires_at' => $expiresAt
        ]);

        $invitationId = (int) $pdo->lastInsertId();

        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }

        throw $e;
    }

    /*
     * 8. Prepare the email.
     */
    $safeName = institute_invitation_escape($institutionName);
    $safeUrl = institute_invitation_escape($signupUrl);

    $subject = 'Your Foundev Institution Admin invitation';

    $html = '
    <!doctype html>
    <html lang="en">
    <head>
        <meta charset="UTF-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <title>Foundev Institution Admin Invitation</title>
    </head>
    <body style="margin:0;padding:24px;background:#f7f4ef;
                 color:#171717;font-family:Arial,Helvetica,sans-serif;">
        <div style="max-width:560px;margin:0 auto;padding:32px;
                    background:#ffffff;border:1px solid #e7e2da;
                    border-radius:16px;">
            <h1>Welcome to Foundev</h1>

            <p>
                The institution <strong>' . $safeName . '</strong>
                has been approved.
            </p>

            <p>
                Create your Institution Admin account using your
                verified official email address.
            </p>

            <p style="margin:28px 0;">
                <a href="' . $safeUrl . '"
                   style="display:inline-block;padding:14px 22px;
                          background:#171717;color:#ffffff;
                          text-decoration:none;border-radius:8px;">
                    Create Institution Admin Account
                </a>
            </p>

            <p>This invitation expires in 24 hours and can be used once.</p>

            <p>
                If the button does not work, open this link:
                <a href="' . $safeUrl . '">' . $safeUrl . '</a>
            </p>

            <p>If you were not expecting this email, you can ignore it.</p>

            <hr style="border:0;border-top:1px solid #e7e2da;margin:28px 0;">

            <p style="font-size:12px;color:#666;">
                Foundev — Learn. Build. Launch.
            </p>
        </div>
    </body>
    </html>';

    /*
     * 9. Send using the existing Resend helper.
     */
    $emailAccepted = foundev_send_email(
        $officialEmail,
        $subject,
        $html
    );

    if (!$emailAccepted) {
        /*
         * Invalidate this invitation if the email helper reports failure.
         */
        try {
            $stmt = $pdo->prepare(
                'UPDATE institute_admin_invitations
                 SET used_at = UTC_TIMESTAMP()
                 WHERE id = :id
                   AND token_hash = :token_hash
                   AND used_at IS NULL'
            );

            $stmt->execute([
                'id' => $invitationId,
                'token_hash' => $tokenHash
            ]);
        } catch (Throwable $cleanupError) {
            error_log(
                '[Foundev Invitation] Failed to invalidate unsent invitation.'
            );
        }

        institute_invitation_response(502, [
            'success' => false,
            'message' =>
                'The email service did not accept the invitation. Check the email configuration and try again.'
        ]);
    }

    /*
     * 10. Return success without exposing the raw token.
     */
    institute_invitation_response(200, [
        'success' => true,
        'message' =>
            'The invitation email was accepted by the email service.',
        'application_id' => (int) $applicationId,
        'invitation_expires_at_utc' => $expiresAt
    ]);

} catch (Throwable $e) {
    if (
        isset($pdo) &&
        $pdo instanceof PDO &&
        $pdo->inTransaction()
    ) {
        $pdo->rollBack();
    }

    error_log(
        '[Foundev Invitation API] ' .
        substr($e->getMessage(), 0, 400)
    );

    institute_invitation_response(500, [
        'success' => false,
        'message' => 'Unable to process the invitation. Check the PHP error log.'
    ]);
}
