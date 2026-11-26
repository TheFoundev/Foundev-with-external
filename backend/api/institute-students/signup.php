
<?php
/**
 * FOUNDEV — Institute Student Signup API
 *
 * File: backend/api/institute-students/signup.php
 *
 * Actions:
 *   start       - Validate details, generate OTP and send email
 *   verify_otp  - Verify OTP and create student account
 *   resend_otp  - Send a replacement OTP
 *
 * Institution types:
 *   engineering_college
 *   training_institute
 */



ini_set('display_errors', '0');
ini_set('log_errors', '1');
error_reporting(E_ALL);

header('Content-Type: application/json; charset=UTF-8');
header('Cache-Control: no-store, no-cache, must-revalidate');
header('X-Content-Type-Options: nosniff');

require_once __DIR__ . '/../../config/db.php';
require_once __DIR__ . '/../../config/resend.php';


/* ---------------------------------------------------------
   1. JSON RESPONSE
--------------------------------------------------------- */

function student_response(
    bool $success,
    string $message,
    array $data = [],
    int $status = 200
): never {
    http_response_code($status);

    echo json_encode(
        array_merge([
            'success' => $success,
            'message' => $message
        ], $data),
        JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE
    );

    exit;
}


/* ---------------------------------------------------------
   2. REQUEST HELPERS
--------------------------------------------------------- */

function student_get_request_data(): array
{
    $contentType = $_SERVER['CONTENT_TYPE'] ?? '';

    if (stripos($contentType, 'application/json') !== false) {
        $raw = file_get_contents('php://input');
        $decoded = json_decode($raw ?: '', true);

        return is_array($decoded) ? $decoded : [];
    }

    return $_POST;
}


function student_normalize_email($email): string
{
    return strtolower(trim((string) $email));
}


function student_generate_code(): string
{
    return 'FDST' . strtoupper(bin2hex(random_bytes(6)));
}


function student_normalize_text(string $value): string
{
    return mb_strtolower(trim($value), 'UTF-8');
}


/* ---------------------------------------------------------
   3. USERNAME GENERATION
--------------------------------------------------------- */

function student_slug(string $value): string
{
    $value = trim($value);

    if (function_exists('iconv')) {
        $converted = iconv(
            'UTF-8',
            'ASCII//TRANSLIT//IGNORE',
            $value
        );

        if ($converted !== false) {
            $value = $converted;
        }
    }

    $value = strtolower($value);
    $value = preg_replace('/[^a-z0-9]+/', '.', $value);
    $value = trim($value, '.');

    return $value !== '' ? $value : 'student';
}


function student_generate_username(
    PDO $pdo,
    string $studentName,
    string $institutionName
): string {

    $base = student_slug($studentName)
        . '.'
        . student_slug($institutionName);

    // Leave room for a numeric suffix within VARCHAR(50).
    $base = substr($base, 0, 40);
    $base = rtrim($base, '.');

    if ($base === '') {
        $base = 'student';
    }

    $stmt = $pdo->prepare("
        SELECT id
        FROM institute_students
        WHERE username = :username
        LIMIT 1
    ");

    for ($attempt = 1; $attempt <= 100000; $attempt++) {
        $suffix = $attempt === 1 ? '' : (string) $attempt;

        $username = substr(
            $base,
            0,
            50 - strlen($suffix)
        ) . $suffix;

        $stmt->execute([
            ':username' => $username
        ]);

        if (!$stmt->fetchColumn()) {
            return $username;
        }
    }

    throw new RuntimeException(
        'Unable to generate a unique student username.'
    );
}


/* ---------------------------------------------------------
   4. INSTITUTION LOOKUP
--------------------------------------------------------- */

function student_get_institution(
    PDO $pdo,
    int $institutionId
): array|false {

    $stmt = $pdo->prepare("
        SELECT
            id,
            institution_type,
            official_name,
            display_name
        FROM institute_applications
        WHERE id = :id
          AND status = 'approved'
        LIMIT 1
    ");

    $stmt->execute([
        ':id' => $institutionId
    ]);

    return $stmt->fetch(PDO::FETCH_ASSOC) ?: false;
}


/* ---------------------------------------------------------
   5. DUPLICATE CHECKS
--------------------------------------------------------- */

function student_email_exists(
    PDO $pdo,
    string $email
): bool {

    $stmt = $pdo->prepare("
        SELECT id
        FROM institute_students
        WHERE email = :email
        LIMIT 1
    ");

    $stmt->execute([
        ':email' => $email
    ]);

    return (bool) $stmt->fetchColumn();
}


function student_college_identity_exists(
    PDO $pdo,
    int $institutionId,
    string $rollNumber,
    int $academicYear
): bool {

    $stmt = $pdo->prepare("
        SELECT id
        FROM institute_students
        WHERE institution_id = :institution_id
          AND academic_year = :academic_year
          AND LOWER(TRIM(roll_number)) = LOWER(TRIM(:roll_number))
        LIMIT 1
    ");

    $stmt->execute([
        ':institution_id' => $institutionId,
        ':academic_year' => $academicYear,
        ':roll_number' => $rollNumber
    ]);

    return (bool) $stmt->fetchColumn();
}


/*
 * Training students share a course and batch.
 * Therefore, course + batch cannot be a unique student identity.
 * Their email is used as the individual account identifier.
 */


/* ---------------------------------------------------------
   6. SEND OTP EMAIL
--------------------------------------------------------- */

function student_send_otp_email(
    string $email,
    string $name,
    string $otp
): bool {

    $safeName = htmlspecialchars(
        $name,
        ENT_QUOTES | ENT_SUBSTITUTE,
        'UTF-8'
    );

    $html = '
    <!DOCTYPE html>
    <html lang="en">
    <head>
        <meta charset="UTF-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
    </head>
    <body style="margin:0;padding:24px;background:#F7F4EF;font-family:Arial,Helvetica,sans-serif;color:#29231F;">

        <div style="max-width:520px;margin:20px auto;background:#ffffff;border:1px solid #e9e1d8;border-radius:16px;padding:32px;">

            <h1 style="font-size:25px;">Foundev</h1>

            <h2 style="font-size:21px;">Verify your student email</h2>

            <p>Hello ' . $safeName . ',</p>

            <p>Use the verification code below to continue creating your Foundev student account.</p>

            <div style="margin:28px 0;padding:20px;background:#F7F4EF;border-radius:12px;text-align:center;">
                <span style="font-size:32px;font-weight:bold;letter-spacing:8px;">'
                    . $otp .
                '</span>
            </div>

            <p>This code expires in <strong>5 minutes</strong>.</p>

            <p>If you did not request this code, you can ignore this email.</p>

            <p style="font-size:12px;color:#777;margin-top:28px;">
                Foundev Student Workspace
            </p>

        </div>

    </body>
    </html>';

    try {
        return foundev_send_email(
            $email,
            'Your Foundev student verification code',
            $html
        );
    } catch (Throwable $e) {
        error_log(
            '[Foundev Signup Email] ' . $e->getMessage()
        );

        return false;
    }
}


/* ---------------------------------------------------------
   7. PENDING REGISTRATION LOOKUP
--------------------------------------------------------- */

function student_get_pending_by_email(
    PDO $pdo,
    string $email
): array|false {

    $stmt = $pdo->prepare("
        SELECT *
        FROM institute_student_registrations
        WHERE email = :email
        LIMIT 1
    ");

    $stmt->execute([
        ':email' => $email
    ]);

    return $stmt->fetch(PDO::FETCH_ASSOC) ?: false;
}


function student_get_pending_by_token(
    PDO $pdo,
    string $token
): array|false {

    if (!preg_match('/^[a-f0-9]{64}$/', $token)) {
        return false;
    }

    $stmt = $pdo->prepare("
        SELECT *
        FROM institute_student_registrations
        WHERE registration_token = :token
        LIMIT 1
    ");

    $stmt->execute([
        ':token' => hash('sha256', $token)
    ]);

    return $stmt->fetch(PDO::FETCH_ASSOC) ?: false;
}


/* ---------------------------------------------------------
   8. START REGISTRATION
--------------------------------------------------------- */

function student_start_registration(
    PDO $pdo,
    array $data
): never {

    $name = trim((string) ($data['student_name'] ?? ''));
    $email = student_normalize_email($data['email'] ?? '');

    $institutionId = filter_var(
        $data['institution_id'] ?? null,
        FILTER_VALIDATE_INT
    );

    $institutionId = $institutionId === false
        ? 0
        : (int) $institutionId;

    $institution = $institutionId > 0
        ? student_get_institution($pdo, $institutionId)
        : false;

    $rollNumberInput = trim(
        (string) ($data['roll_number'] ?? '')
    );

    $course = trim(
        (string) ($data['course'] ?? '')
    );

    $academicYearInput = trim(
        (string) ($data['academic_year'] ?? '')
    );

    $batchNumberInput = trim(
        (string) ($data['batch_number'] ?? '')
    );

    $password = (string) ($data['password'] ?? '');
    $confirmPassword = (string) ($data['confirm_password'] ?? '');

    $acceptTerms = $data['accept_terms'] ?? false;

    $termsAccepted = in_array(
        $acceptTerms,
        [true, 1, '1', 'true', 'on'],
        true
    );

    if (
        $name === '' ||
        mb_strlen($name, 'UTF-8') < 2 ||
        mb_strlen($name, 'UTF-8') > 120 ||
        !filter_var($email, FILTER_VALIDATE_EMAIL) ||
        strlen($email) > 254 ||
        $institutionId < 1 ||
        !$institution ||
        $course === '' ||
        mb_strlen($course, 'UTF-8') > 120
    ) {
        student_response(
            false,
            'Please provide valid student and institution details.',
            [],
            422
        );
    }

    if (
        strlen($password) < 8 ||
        strlen($password) > 72 ||
        $password !== $confirmPassword
    ) {
        student_response(
            false,
            'Passwords must match and contain between 8 and 72 bytes.',
            [],
            422
        );
    }

    if (!$termsAccepted) {
        student_response(
            false,
            'Please accept the terms to continue.',
            [],
            422
        );
    }

    $institutionType = strtolower(
        trim((string) $institution['institution_type'])
    );

    if (!in_array(
        $institutionType,
        ['engineering_college', 'training_institute'],
        true
    )) {
        student_response(
            false,
            'This institution type is not supported.',
            [],
            422
        );
    }

    $rollNumber = null;
    $academicYear = null;
    $batchNumber = null;

    if ($institutionType === 'engineering_college') {

        $rollNumber = $rollNumberInput;

        $year = filter_var(
            $academicYearInput,
            FILTER_VALIDATE_INT
        );

        if (
            $rollNumber === '' ||
            mb_strlen($rollNumber, 'UTF-8') > 60 ||
            $year === false ||
            !in_array((int) $year, [1, 2, 3, 4, 5], true)
        ) {
            student_response(
                false,
                'Enter a valid roll number and academic year.',
                [],
                422
            );
        }

        $academicYear = (int) $year;

    } else {

        $batchNumber = $batchNumberInput;

        if (
            $batchNumber === '' ||
            mb_strlen($batchNumber, 'UTF-8') > 60
        ) {
            student_response(
                false,
                'Enter a valid training batch number.',
                [],
                422
            );
        }
    }


    // Existing registered email.
    if (student_email_exists($pdo, $email)) {
        student_response(
            false,
            'An account already exists for this email address.',
            [],
            409
        );
    }


    // College-specific duplicate identity.
    if (
        $institutionType === 'engineering_college' &&
        student_college_identity_exists(
            $pdo,
            $institutionId,
            $rollNumber,
            $academicYear
        )
    ) {
        student_response(
            false,
            'A student with this academic year and roll number is already registered at this institution.',
            [],
            409
        );
    }


    // Check pending registration and resend cooldown.
    $existingPending = student_get_pending_by_email(
        $pdo,
        $email
    );

    if (
        $existingPending &&
        !empty($existingPending['otp_last_sent_at'])
    ) {
        $lastSent = strtotime(
            $existingPending['otp_last_sent_at']
        );

        if ($lastSent !== false && (time() - $lastSent) < 60) {
            student_response(
                false,
                'Please wait before requesting another verification email.',
                [
                    'retry_after' => max(
                        1,
                        60 - (time() - $lastSent)
                    )
                ],
                429
            );
        }
    }


    // Generate OTP, token and password hash.
    $otp = (string) random_int(100000, 999999);

    $otpHash = password_hash($otp, PASSWORD_DEFAULT);
    $passwordHash = password_hash($password, PASSWORD_DEFAULT);

    if ($otpHash === false || $passwordHash === false) {
        throw new RuntimeException(
            'Could not generate secure registration data.'
        );
    }

    $rawToken = bin2hex(random_bytes(32));
    $tokenHash = hash('sha256', $rawToken);

    $now = date('Y-m-d H:i:s');
    $expiresAt = date('Y-m-d H:i:s', time() + 300);


    // Save the pending registration.
    if ($existingPending) {

        $stmt = $pdo->prepare("
            UPDATE institute_student_registrations
            SET
                registration_token = :token,
                institution_id = :institution_id,
                full_name = :full_name,
                email = :email,
                roll_number = :roll_number,
                course = :course,
                batch_number = :batch_number,
                academic_year = :academic_year,
                password_hash = :password_hash,
                otp_hash = :otp_hash,
                otp_expires_at = :otp_expires_at,
                otp_last_sent_at = :otp_last_sent_at,
                otp_attempts = 0,
                terms_accepted_at = :terms_accepted_at
            WHERE id = :id
        ");

        $stmt->execute([
            ':token' => $tokenHash,
            ':institution_id' => $institutionId,
            ':full_name' => $name,
            ':email' => $email,
            ':roll_number' => $rollNumber,
            ':course' => $course,
            ':batch_number' => $batchNumber,
            ':academic_year' => $academicYear,
            ':password_hash' => $passwordHash,
            ':otp_hash' => $otpHash,
            ':otp_expires_at' => $expiresAt,
            ':otp_last_sent_at' => $now,
            ':terms_accepted_at' => $now,
            ':id' => $existingPending['id']
        ]);

    } else {

        $stmt = $pdo->prepare("
            INSERT INTO institute_student_registrations (
                registration_token,
                institution_id,
                full_name,
                email,
                roll_number,
                course,
                batch_number,
                academic_year,
                password_hash,
                otp_hash,
                otp_expires_at,
                otp_last_sent_at,
                otp_attempts,
                terms_accepted_at
            ) VALUES (
                :token,
                :institution_id,
                :full_name,
                :email,
                :roll_number,
                :course,
                :batch_number,
                :academic_year,
                :password_hash,
                :otp_hash,
                :otp_expires_at,
                :otp_last_sent_at,
                0,
                :terms_accepted_at
            )
        ");

        $stmt->execute([
            ':token' => $tokenHash,
            ':institution_id' => $institutionId,
            ':full_name' => $name,
            ':email' => $email,
            ':roll_number' => $rollNumber,
            ':course' => $course,
            ':batch_number' => $batchNumber,
            ':academic_year' => $academicYear,
            ':password_hash' => $passwordHash,
            ':otp_hash' => $otpHash,
            ':otp_expires_at' => $expiresAt,
            ':otp_last_sent_at' => $now,
            ':terms_accepted_at' => $now
        ]);
    }


    // Send OTP.
    if (!student_send_otp_email($email, $name, $otp)) {

        // Delete only the pending registration created by this request.
        $stmt = $pdo->prepare("
            DELETE FROM institute_student_registrations
            WHERE registration_token = :token
        ");

        $stmt->execute([
            ':token' => $tokenHash
        ]);

        student_response(
            false,
            'We could not send the verification email. Check the server email logs and try again.',
            [],
            502
        );
    }


    student_response(
        true,
        'Verification code sent to your email.',
        [
            'registration_token' => $rawToken,
            'expires_in' => 300,
            'resend_after' => 60
        ]
    );
}


/* ---------------------------------------------------------
   9. VERIFY OTP AND CREATE ACCOUNT
--------------------------------------------------------- */

function student_verify_registration(
    PDO $pdo,
    array $data
): never {

    $token = trim(
        (string) ($data['registration_token'] ?? '')
    );

    $otp = trim(
        (string) ($data['otp'] ?? '')
    );

    if (
        !preg_match('/^[a-f0-9]{64}$/', $token) ||
        !preg_match('/^[0-9]{6}$/', $otp)
    ) {
        student_response(
            false,
            'Enter a valid registration token and six-digit code.',
            [],
            422
        );
    }

    $pdo->beginTransaction();

    try {

        $stmt = $pdo->prepare("
            SELECT *
            FROM institute_student_registrations
            WHERE registration_token = :token
            LIMIT 1
            FOR UPDATE
        ");

        $stmt->execute([
            ':token' => hash('sha256', $token)
        ]);

        $registration = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$registration) {
            $pdo->rollBack();

            student_response(
                false,
                'This registration has expired or is no longer available.',
                [],
                404
            );
        }

        if ((int) $registration['otp_attempts'] >= 5) {
            $pdo->rollBack();

            student_response(
                false,
                'Too many incorrect attempts. Request a new verification code.',
                [],
                429
            );
        }

        if (
            empty($registration['otp_expires_at']) ||
            strtotime($registration['otp_expires_at']) < time()
        ) {
            $pdo->rollBack();

            student_response(
                false,
                'Your verification code has expired. Please request a new one.',
                [],
                410
            );
        }


        // Verify OTP.
        if (!password_verify($otp, $registration['otp_hash'])) {

            $stmt = $pdo->prepare("
                UPDATE institute_student_registrations
                SET otp_attempts = otp_attempts + 1
                WHERE id = :id
            ");

            $stmt->execute([
                ':id' => $registration['id']
            ]);

            $pdo->commit();

            student_response(
                false,
                'Incorrect verification code.',
                [
                    'attempts_remaining' => max(
                        0,
                        4 - (int) $registration['otp_attempts']
                    )
                ],
                422
            );
        }


        // Recheck approved institution.
        $institution = student_get_institution(
            $pdo,
            (int) $registration['institution_id']
        );

        if (!$institution) {
            $pdo->rollBack();

            student_response(
                false,
                'This institution is no longer approved.',
                [],
                422
            );
        }

        $institutionType = strtolower(
            trim((string) $institution['institution_type'])
        );

        if (!in_array(
            $institutionType,
            ['engineering_college', 'training_institute'],
            true
        )) {
            $pdo->rollBack();

            student_response(
                false,
                'This institution type is not supported.',
                [],
                422
            );
        }


        // Recheck email.
        if (student_email_exists($pdo, $registration['email'])) {
            $pdo->rollBack();

            student_response(
                false,
                'An account already exists for this email address.',
                [],
                409
            );
        }


        // Recheck college roll number.
        if (
            $institutionType === 'engineering_college' &&
            student_college_identity_exists(
                $pdo,
                (int) $registration['institution_id'],
                (string) $registration['roll_number'],
                (int) $registration['academic_year']
            )
        ) {
            $pdo->rollBack();

            student_response(
                false,
                'A student with these academic details is already registered.',
                [],
                409
            );
        }


        // Generate permanent username.
        $institutionName = trim(
            (string) (
                $institution['display_name']
                ?: $institution['official_name']
            )
        );

        $username = student_generate_username(
            $pdo,
            (string) $registration['full_name'],
            $institutionName
        );

        $studentCode = student_generate_code();

        $now = date('Y-m-d H:i:s');


        // Create student account.
        $stmt = $pdo->prepare("
            INSERT INTO institute_students (
                student_code,
                username,
                institution_id,
                full_name,
                email,
                roll_number,
                course,
                batch_number,
                academic_year,
                password_hash,
                email_verified_at,
                account_status,
                terms_accepted_at,
                created_at,
                updated_at
            ) VALUES (
                :student_code,
                :username,
                :institution_id,
                :full_name,
                :email,
                :roll_number,
                :course,
                :batch_number,
                :academic_year,
                :password_hash,
                :email_verified_at,
                'active',
                :terms_accepted_at,
                :created_at,
                :updated_at
            )
        ");

        $stmt->execute([
            ':student_code' => $studentCode,
            ':username' => $username,
            ':institution_id' => $registration['institution_id'],
            ':full_name' => $registration['full_name'],
            ':email' => $registration['email'],
            ':roll_number' => $registration['roll_number'],
            ':course' => $registration['course'],
            ':batch_number' => $registration['batch_number'],
            ':academic_year' => $registration['academic_year'],
            ':password_hash' => $registration['password_hash'],
            ':email_verified_at' => $now,
            ':terms_accepted_at' => $registration['terms_accepted_at'],
            ':created_at' => $now,
            ':updated_at' => $now
        ]);

        $studentId = (int) $pdo->lastInsertId();


        // Delete completed pending registration.
        $stmt = $pdo->prepare("
            DELETE FROM institute_student_registrations
            WHERE id = :id
        ");

        $stmt->execute([
            ':id' => $registration['id']
        ]);

        $pdo->commit();


        student_response(
            true,
            'Email verified. Your student account has been created.',
            [
                'username' => $username,
                'student' => [
                    'id' => $studentId,
                    'student_code' => $studentCode,
                    'username' => $username,
                    'full_name' => $registration['full_name'],
                    'email' => $registration['email'],
                    'institution_id' => (int) $registration['institution_id'],
                    'institution_type' => $institutionType
                ]
            ],
            201
        );

    } catch (Throwable $e) {

        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }

        throw $e;
    }
}


/* ---------------------------------------------------------
   10. RESEND OTP
--------------------------------------------------------- */

function student_resend_otp(
    PDO $pdo,
    array $data
): never {

    $token = trim(
        (string) ($data['registration_token'] ?? '')
    );

    if (!preg_match('/^[a-f0-9]{64}$/', $token)) {
        student_response(
            false,
            'Invalid registration token.',
            [],
            422
        );
    }

    $registration = student_get_pending_by_token(
        $pdo,
        $token
    );

    if (!$registration) {
        student_response(
            false,
            'This registration has expired or is no longer available.',
            [],
            404
        );
    }

    if (!empty($registration['otp_last_sent_at'])) {
        $lastSent = strtotime(
            $registration['otp_last_sent_at']
        );

        if ($lastSent !== false && (time() - $lastSent) < 60) {
            student_response(
                false,
                'Please wait before requesting another verification code.',
                [
                    'retry_after' => max(
                        1,
                        60 - (time() - $lastSent)
                    )
                ],
                429
            );
        }
    }


    $otp = (string) random_int(100000, 999999);
    $otpHash = password_hash($otp, PASSWORD_DEFAULT);

    if ($otpHash === false) {
        throw new RuntimeException(
            'Could not generate verification data.'
        );
    }


    // Send first. Do not replace the stored OTP if email delivery fails.
    if (!student_send_otp_email(
        (string) $registration['email'],
        (string) $registration['full_name'],
        $otp
    )) {
        student_response(
            false,
            'We could not send the verification email. Please try again later.',
            [],
            502
        );
    }


    $now = date('Y-m-d H:i:s');
    $expiresAt = date('Y-m-d H:i:s', time() + 300);

    $stmt = $pdo->prepare("
        UPDATE institute_student_registrations
        SET
            otp_hash = :otp_hash,
            otp_expires_at = :expires_at,
            otp_last_sent_at = :last_sent,
            otp_attempts = 0
        WHERE id = :id
          AND registration_token = :token
    ");

    $stmt->execute([
        ':otp_hash' => $otpHash,
        ':expires_at' => $expiresAt,
        ':last_sent' => $now,
        ':id' => $registration['id'],
        ':token' => hash('sha256', $token)
    ]);

    student_response(
        true,
        'A new verification code has been sent.',
        [
            'expires_in' => 300,
            'resend_after' => 60
        ]
    );
}


/* ---------------------------------------------------------
   11. MAIN REQUEST HANDLER
--------------------------------------------------------- */

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    header('Allow: POST');

    student_response(
        false,
        'Only POST requests are allowed.',
        [],
        405
    );
}

try {

    if (!isset($pdo) || !($pdo instanceof PDO)) {
        throw new RuntimeException(
            'Database connection is unavailable.'
        );
    }

    $pdo->setAttribute(
        PDO::ATTR_ERRMODE,
        PDO::ERRMODE_EXCEPTION
    );

    $data = student_get_request_data();

    $action = trim(
        (string) ($data['action'] ?? 'start')
    );

    switch ($action) {

        case 'start':
            student_start_registration($pdo, $data);
            break;

        case 'verify_otp':
            student_verify_registration($pdo, $data);
            break;

        case 'resend_otp':
            student_resend_otp($pdo, $data);
            break;

        default:
            student_response(
                false,
                'Invalid action. Use start, verify_otp, or resend_otp.',
                [],
                400
            );
    }

} catch (PDOException $e) {

    if (isset($pdo) && $pdo instanceof PDO && $pdo->inTransaction()) {
        $pdo->rollBack();
    }

    error_log(
        '[Foundev Student Signup Database Error] ' .
        $e->getMessage()
    );

    if ((string) $e->getCode() === '23000') {
        student_response(
            false,
            'These student details or username are already registered.',
            [],
            409
        );
    }

    student_response(
        false,
        'A database error occurred. Please try again later.',
        [],
        500
    );

} catch (Throwable $e) {

    if (isset($pdo) && $pdo instanceof PDO && $pdo->inTransaction()) {
        $pdo->rollBack();
    }

    error_log(
        '[Foundev Student Signup Error] ' .
        get_class($e) . ': ' . $e->getMessage()
    );

    student_response(
        false,
        'An unexpected error occurred. Please try again later.',
        [],
        500
    );
}
