<?php

/**
 * Foundev — Google OAuth Callback
 *
 * Uses Google's OAuth 2.0 and tokeninfo endpoints directly. No Composer
 * vendorp directory is required for local XAMPP installs.
 */

ini_set('display_errors', '0');
error_reporting(E_ALL);

function googleFail(string $reason): never
{
    error_log('[Foundev Google Callback] ' . $reason);

    googleRedirect('/pages/login.html?google_error=1');
    exit;
}

function googleRedirect(string $url): never
{
    $scriptPath = $_SERVER['SCRIPT_NAME'] ?? '/backend/auth/callback.php';
    $basePath = rtrim(str_replace('\\', '/', dirname($scriptPath, 3)), '/');
    header('Location: ' . $basePath . $url);
    exit;
}

function googleApiRequest(string $url, array $postFields = []): array
{
    if (!function_exists('curl_init')) {
        throw new RuntimeException('cURL is required for Google sign-in.');
    }

    $ch = curl_init($url);

    if ($ch === false) {
        throw new RuntimeException('Could not initialize Google request.');
    }

    $options = [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_TIMEOUT        => 15,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
        CURLOPT_HTTPHEADER     => ['Accept: application/json'],
    ];

    if ($postFields !== []) {
        $options[CURLOPT_POST] = true;
        $options[CURLOPT_POSTFIELDS] = http_build_query(
            $postFields,
            '',
            '&',
            PHP_QUERY_RFC3986
        );
    }

    curl_setopt_array($ch, $options);

    $response = curl_exec($ch);
    $curlError = curl_error($ch);
    $statusCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);

    curl_close($ch);

    if ($response === false) {
        throw new RuntimeException(
            'Google request failed: ' . substr($curlError, 0, 200)
        );
    }

    $decoded = json_decode($response, true);

    if (!is_array($decoded)) {
        throw new RuntimeException('Google returned an unexpected response.');
    }

    if ($statusCode < 200 || $statusCode >= 300) {
        throw new RuntimeException(
            'Google rejected the request (HTTP ' . $statusCode . ').'
        );
    }

    return $decoded;
}

// Configure the session cookie before starting the session.
$isHttps = !empty($_SERVER['HTTPS'])
    && strtolower((string) $_SERVER['HTTPS']) !== 'off';

session_set_cookie_params([
    'lifetime' => 0,
    'path'     => '/',
    'secure'   => $isHttps,
    'httponly' => true,
    'samesite' => 'Lax',
]);

if (session_status() !== PHP_SESSION_ACTIVE) {
    session_start();
}

// Validate OAuth state to protect against forged callbacks.
$expectedState = $_SESSION['google_oauth_state'] ?? null;
$receivedState = $_GET['state'] ?? null;
$startedAt = $_SESSION['google_oauth_started_at'] ?? null;

unset(
    $_SESSION['google_oauth_state'],
    $_SESSION['google_oauth_started_at']
);

if (
    !is_string($expectedState)
    || !is_string($receivedState)
    || $expectedState === ''
    || $receivedState === ''
    || !hash_equals($expectedState, $receivedState)
    || !is_int($startedAt)
    || $startedAt < time() - 600
    || $startedAt > time() + 60
) {
    googleFail('Invalid or expired OAuth state.');
}

if (isset($_GET['error'])) {
    googleFail('Google authorization was cancelled or denied.');
}

$code = $_GET['code'] ?? '';

if (!is_string($code) || $code === '') {
    googleFail('Missing authorization code.');
}

$configFile = dirname(__DIR__) . '/config/google-oauth.php';
$dbFile = dirname(__DIR__) . '/config/db.php';

if (!is_file($configFile) || !is_file($dbFile)) {
    googleFail('Required configuration file is missing.');
}

$config = require $configFile;

if (
    empty($config['client_id'])
    || empty($config['client_secret'])
    || empty($config['redirect_uri'])
) {
    googleFail('Google OAuth configuration is incomplete.');
}

try {
    require_once $dbFile;

    if (!isset($pdo) || !$pdo instanceof PDO) {
        throw new RuntimeException('Database connection unavailable.');
    }

    // Exchange Google's authorization code for tokens.
    $token = googleApiRequest(
        'https://oauth2.googleapis.com/token',
        [
            'code'          => $code,
            'client_id'     => $config['client_id'],
            'client_secret' => $config['client_secret'],
            'redirect_uri'  => $config['redirect_uri'],
            'grant_type'    => 'authorization_code',
        ]
    );

    if (isset($token['error']) || empty($token['id_token'])) {
        throw new RuntimeException('Google token exchange failed.');
    }

    // tokeninfo validates the ID token signature and returns its claims.
    $claims = googleApiRequest(
        'https://oauth2.googleapis.com/tokeninfo?id_token='
        . rawurlencode((string) $token['id_token'])
    );

    $audience = (string) ($claims['aud'] ?? '');
    $issuer = (string) ($claims['iss'] ?? '');
    $expiresAt = (int) ($claims['exp'] ?? 0);

    if (
        $audience !== $config['client_id']
        || !in_array(
            $issuer,
            ['https://accounts.google.com', 'accounts.google.com'],
            true
        )
        || $expiresAt <= time()
    ) {
        throw new RuntimeException('Google ID token verification failed.');
    }

    $googleId = $claims['sub'] ?? '';
    $email = strtolower(trim((string) ($claims['email'] ?? '')));
    $emailVerified = $claims['email_verified'] ?? false;
    $name = trim((string) ($claims['name'] ?? ''));

    if (
        !is_string($googleId)
        || $googleId === ''
        || !filter_var($email, FILTER_VALIDATE_EMAIL)
        || !in_array($emailVerified, [true, 1, 'true', '1'], true)
    ) {
        throw new RuntimeException(
            'Google identity or verified email is invalid.'
        );
    }

    if ($name === '') {
        $name = strstr($email, '@', true) ?: 'Foundev User';
    }

    $pdo->beginTransaction();

    // Look for an account already linked to this Google identity.
    $stmt = $pdo->prepare(
        'SELECT
            id,
            full_name,
            email,
            account_status,
            google_id,
            has_completed_onboarding
         FROM users
         WHERE google_id = ?
         LIMIT 1
         FOR UPDATE'
    );

    $stmt->execute([$googleId]);
    $user = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$user) {
        // Check whether this verified email already has a Foundev account.
        $stmt = $pdo->prepare(
            'SELECT
                id,
                full_name,
                email,
                account_status,
                google_id,
                has_completed_onboarding
             FROM users
             WHERE email = ?
             LIMIT 1
             FOR UPDATE'
        );

        $stmt->execute([$email]);
        $user = $stmt->fetch(PDO::FETCH_ASSOC);

        if ($user) {
            if (
                !empty($user['google_id'])
                && !hash_equals((string) $user['google_id'], $googleId)
            ) {
                throw new RuntimeException(
                    'This email is linked to another Google account.'
                );
            }

            if (
                in_array(
                    $user['account_status'],
                    ['suspended', 'disabled'],
                    true
                )
            ) {
                throw new RuntimeException('This account is disabled.');
            }

            // Link Google to the existing account.
            $stmt = $pdo->prepare(
                "UPDATE users
                 SET google_id = ?,
                     account_status = 'active',
                     email_verified_at =
                         COALESCE(email_verified_at, UTC_TIMESTAMP()),
                     updated_at = UTC_TIMESTAMP()
                 WHERE id = ?"
            );

            $stmt->execute([$googleId, $user['id']]);

            $user['google_id'] = $googleId;
            $user['account_status'] = 'active';
        } else {
            // Create a new Google account.
            $randomPassword = bin2hex(random_bytes(32));

            $passwordHash = password_hash(
                $randomPassword,
                PASSWORD_DEFAULT
            );

            if ($passwordHash === false) {
                throw new RuntimeException(
                    'Unable to initialize account.'
                );
            }

            $stmt = $pdo->prepare(
                "INSERT INTO users
                    (
                        full_name,
                        email,
                        password_hash,
                        google_id,
                        account_status,
                        email_verified_at,
                        has_completed_onboarding,
                        created_at,
                        updated_at
                    )
                 VALUES
                    (?, ?, ?, ?, 'active',
                     UTC_TIMESTAMP(), 0,
                     UTC_TIMESTAMP(), UTC_TIMESTAMP())"
            );

            $stmt->execute([
                $name,
                $email,
                $passwordHash,
                $googleId,
            ]);

            $user = [
                'id' => (int) $pdo->lastInsertId(),
                'full_name' => $name,
                'email' => $email,
                'account_status' => 'active',
                'google_id' => $googleId,
                'has_completed_onboarding' => 0,
            ];
        }
    }

    if (
        in_array(
            $user['account_status'],
            ['suspended', 'disabled'],
            true
        )
    ) {
        throw new RuntimeException('This account is disabled.');
    }

    if ($user['account_status'] !== 'active') {
        throw new RuntimeException('This account is not active.');
    }

    $pdo->commit();

    // Establish the authenticated Foundev session.
    session_regenerate_id(true);

    $_SESSION['user_id'] = (int) $user['id'];
    $_SESSION['user_name'] = (string) $user['full_name'];
    $_SESSION['user_email'] = (string) $user['email'];
    $_SESSION['authenticated'] = true;
    $_SESSION['authenticated_at'] = time();

    googleRedirect('/external-users/student/dashboard.html');

} catch (Throwable $e) {
    if (
        isset($pdo)
        && $pdo instanceof PDO
        && $pdo->inTransaction()
    ) {
        $pdo->rollBack();
    }

    googleFail($e->getMessage());
}
