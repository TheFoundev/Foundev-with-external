
<?php
header('Content-Type: application/json; charset=UTF-8');

ini_set('display_errors', '0');
error_reporting(E_ALL);

require_once __DIR__ . '/../../config/db.php';

function respond(int $status, array $data): void
{
    http_response_code($status);
    echo json_encode($data);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Allow: POST');
    respond(405, [
        'success' => false,
        'message' => 'Only POST requests are allowed.'
    ]);
}

$contentLength = (int) ($_SERVER['CONTENT_LENGTH'] ?? 0);

if ($contentLength > 30000) {
    respond(413, [
        'success' => false,
        'message' => 'The submitted form is too large.'
    ]);
}

$rawInput = file_get_contents('php://input');
$data = json_decode($rawInput, true);

if (!is_array($data) || json_last_error() !== JSON_ERROR_NONE) {
    respond(400, [
        'success' => false,
        'message' => 'Invalid JSON request.'
    ]);
}

function field(array $data, string $key, int $maxLength, bool $required = true): ?string
{
    $value = $data[$key] ?? null;

    if (!is_string($value) && !is_numeric($value)) {
        if (!$required && ($value === null || $value === '')) {
            return null;
        }

        respond(422, [
            'success' => false,
            'message' => 'Please provide valid form details.'
        ]);
    }

    $value = trim((string) $value);

    if ($value === '' && !$required) {
        return null;
    }

    if ($required && $value === '') {
        respond(422, [
            'success' => false,
            'message' => 'Please complete all required fields.'
        ]);
    }

    if (strlen($value) > $maxLength) {
        respond(422, [
            'success' => false,
            'message' => 'One or more fields exceed the permitted length.'
        ]);
    }

    return $value;
}

try {
    $institutionType = field($data, 'institution_type', 60);
    $officialName = field($data, 'official_name', 200);
    $displayName = field($data, 'display_name', 150, false);
    $registrationNumber = field($data, 'registration_number', 120);
    $website = field($data, 'website', 255, false);
    $country = field($data, 'country', 100);
    $state = field($data, 'state_region', 100);
    $city = field($data, 'city', 100);
    $postalCode = field($data, 'postal_code', 20, false);
    $address = field($data, 'address', 5000);
    $representativeName = field($data, 'representative_name', 150);
    $designation = field($data, 'representative_designation', 100);
    $email = strtolower(field($data, 'official_email', 254));
    $phone = field($data, 'official_phone', 30);
    $studentCount = field($data, 'estimated_student_count', 40, false);
    $mentorCount = field($data, 'estimated_mentor_count', 40, false);
    $departmentSummary = field($data, 'department_summary', 5000, false);

    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        respond(422, [
            'success' => false,
            'message' => 'Enter a valid official email address.'
        ]);
    }

    if ($website !== null) {
        if (!filter_var($website, FILTER_VALIDATE_URL)) {
            respond(422, [
                'success' => false,
                'message' => 'Enter a valid website URL, including https://.'
            ]);
        }

        $scheme = strtolower((string) parse_url($website, PHP_URL_SCHEME));

        if (!in_array($scheme, ['http', 'https'], true)) {
            respond(422, [
                'success' => false,
                'message' => 'The website must use HTTP or HTTPS.'
            ]);
        }
    }

    if (!preg_match('/^[0-9+().\-\s]{7,30}$/', $phone)) {
        respond(422, [
            'success' => false,
            'message' => 'Enter a valid contact phone number.'
        ]);
    }

    if (($data['consent'] ?? false) !== true) {
        respond(422, [
            'success' => false,
            'message' => 'Please confirm that you are authorised to submit this application.'
        ]);
    }

    $pdo->beginTransaction();

    // Lock the exact email verification record while checking it.
    $verificationQuery = $pdo->prepare(
        'SELECT verified_at
         FROM institute_email_verifications
         WHERE email = :email
         LIMIT 1
         FOR UPDATE'
    );

    $verificationQuery->execute(['email' => $email]);
    $verification = $verificationQuery->fetch();

    if (!$verification || empty($verification['verified_at'])) {
        $pdo->rollBack();

        respond(403, [
            'success' => false,
            'message' => 'Please verify the official email before submitting.'
        ]);
    }

    $applicationNumber = '';

    // Generate a unique reference and retry in the unlikely event of a collision.
    for ($attempt = 0; $attempt < 5; $attempt++) {
        $candidate = 'FDI-' . date('Ymd') . '-' .
            strtoupper(bin2hex(random_bytes(3)));

        $check = $pdo->prepare(
            'SELECT id FROM institute_applications
             WHERE application_number = :number LIMIT 1'
        );

        $check->execute(['number' => $candidate]);

        if (!$check->fetch()) {
            $applicationNumber = $candidate;
            break;
        }
    }

    if ($applicationNumber === '') {
        throw new RuntimeException('Could not generate an application reference.');
    }

    $insert = $pdo->prepare(
        'INSERT INTO institute_applications (
            application_number,
            applicant_user_id,
            institution_type,
            official_name,
            display_name,
            website,
            registration_number,
            country,
            state_region,
            city,
            postal_code,
            address,
            representative_name,
            representative_designation,
            official_email,
            official_phone,
            estimated_student_count,
            estimated_mentor_count,
            department_summary,
            email_verified_at,
            status,
            submitted_at
        ) VALUES (
            :application_number,
            NULL,
            :institution_type,
            :official_name,
            :display_name,
            :website,
            :registration_number,
            :country,
            :state_region,
            :city,
            :postal_code,
            :address,
            :representative_name,
            :representative_designation,
            :official_email,
            :official_phone,
            :estimated_student_count,
            :estimated_mentor_count,
            :department_summary,
            :email_verified_at,
            :status,
            NOW()
        )'
    );

    $insert->execute([
        'application_number' => $applicationNumber,
        'institution_type' => $institutionType,
        'official_name' => $officialName,
        'display_name' => $displayName,
        'website' => $website,
        'registration_number' => $registrationNumber,
        'country' => $country,
        'state_region' => $state,
        'city' => $city,
        'postal_code' => $postalCode,
        'address' => $address,
        'representative_name' => $representativeName,
        'representative_designation' => $designation,
        'official_email' => $email,
        'official_phone' => $phone,
        'estimated_student_count' => $studentCount,
        'estimated_mentor_count' => $mentorCount,
        'department_summary' => $departmentSummary,
        'email_verified_at' => $verification['verified_at'],
        'status' => 'submitted'
    ]);

    $pdo->commit();

    respond(201, [
        'success' => true,
        'message' => 'Your institute partnership application has been submitted successfully.',
        'application_number' => $applicationNumber
    ]);

} catch (Throwable $e) {
    if (isset($pdo) && $pdo->inTransaction()) {
        $pdo->rollBack();
    }

    error_log('[Foundev] Institute application submission failed: ' . $e->getMessage());

    respond(500, [
        'success' => false,
        'message' => 'We could not submit your application right now. Please try again.'
    ]);
}
