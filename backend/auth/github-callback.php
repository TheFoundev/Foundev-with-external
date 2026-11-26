
<?php

/**
 * Foundev — GitHub OAuth Callback
 */


ini_set('display_errors', '0');
error_reporting(E_ALL);

function githubFail(string $reason): never
{
    error_log('[Foundev GitHub Callback] ' . $reason);

    githubRedirect('/pages/login.html?github_error=1');
    exit;
}

function githubRedirect(string $url): never
{
    $scriptPath = $_SERVER['SCRIPT_NAME'] ?? '/backend/auth/callback.php';
    $basePath = rtrim(str_replace('\\', '/', dirname($scriptPath, 3)), '/');
    header('Location: ' . $basePath . $url);
    exit;
}

function githubRequest(
    string $url,
    string $accessToken,
    string $method = 'GET',
    ?array $body = null
): array {
    $ch = curl_init($url);

    if ($ch === false) {
        throw new RuntimeException('Unable to initialize HTTP request.');
    }

    $headers = [
        'Accept: application/vnd.github+json',
        'Authorization: Bearer ' . $accessToken,
        'X-GitHub-Api-Version: 2022-11-28',
        'User-Agent: Foundev',
    ];

    if ($body !== null) {
        $headers[] = 'Content-Type: application/json';
    }

    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_TIMEOUT => 20,
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_CUSTOMREQUEST => $method,
    ]);

    if ($body !== null) {
        curl_setopt(
            $ch,
            CURLOPT_POSTFIELDS,
            json_encode($body, JSON_THROW_ON_ERROR)
        );
    }

    $response = curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $curlError = curl_error($ch);

    curl_close($ch);

    if ($response === false) {
        throw new RuntimeException(
            'GitHub request failed: ' . $curlError
        );
    }

    $data = json_decode($response, true);

    if ($status < 200 || $status >= 300 || !is_array($data)) {
        throw new RuntimeException(
            'GitHub API returned an unsuccessful response (HTTP '
            . $status . ').'
        );
    }

    return $data;
}

// Configure the session cookie before starting the session.
$isHttps = !empty($_SERVER['HTTPS'])
    && $_SERVER['HTTPS'] !== 'off';

session_set_cookie_params([
    'lifetime' => 0,
    'path' => '/',
    'secure' => $isHttps,
    'httponly' => true,
    'samesite' => 'Lax',
]);

if (session_status() !== PHP_SESSION_ACTIVE) {
    session_start();
}

// Validate OAuth state before processing the callback.
$expectedState = $_SESSION['github_oauth_state'] ?? null;
$receivedState = $_GET['state'] ?? null;
$startedAt = $_SESSION['github_oauth_started_at'] ?? null;

unset(
    $_SESSION['github_oauth_state'],
    $_SESSION['github_oauth_started_at']
);

if (
    !is_string($expectedState) ||
    !is_string($receivedState) ||
    $expectedState === '' ||
    $receivedState === '' ||
    !hash_equals($expectedState, $receivedState) ||
    !is_int($startedAt) ||
    $startedAt < time() - 600 ||
    $startedAt > time() + 60
) {
    githubFail('Invalid or expired OAuth state.');
}

if (isset($_GET['error'])) {
    githubFail('GitHub authorization was cancelled or denied.');
}

$code = $_GET['code'] ?? '';

if (!is_string($code) || $code === '') {
    githubFail('Missing authorization code.');
}

$configFile = dirname(__DIR__) . '/config/github-oauth.php';
$dbFile = dirname(__DIR__) . '/config/db.php';

if (!is_file($configFile) || !is_file($dbFile)) {
    githubFail('Required configuration file is missing.');
}

$config = require $configFile;

if (
    !is_array($config) ||
    empty($config['client_id']) ||
    empty($config['client_secret']) ||
    empty($config['redirect_uri'])
) {
    githubFail('GitHub OAuth configuration is incomplete.');
}

try {
    // Exchange the one-time authorization code for an access token.
    $ch = curl_init('https://github.com/login/oauth/access_token');

    if ($ch === false) {
        throw new RuntimeException('Unable to initialize token request.');
    }

    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_TIMEOUT => 20,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_HTTPHEADER => [
            'Accept: application/json',
            'Content-Type: application/json',
            'User-Agent: Foundev',
        ],
        CURLOPT_POSTFIELDS => json_encode([
            'client_id' => $config['client_id'],
            'client_secret' => $config['client_secret'],
            'code' => $code,
            'redirect_uri' => $config['redirect_uri'],
        ], JSON_THROW_ON_ERROR),
    ]);

    $tokenResponse = curl_exec($ch);
    $tokenStatus = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $tokenCurlError = curl_error($ch);

    curl_close($ch);

    if ($tokenResponse === false) {
        throw new RuntimeException(
            'GitHub token request failed: ' . $tokenCurlError
        );
    }

    $tokenData = json_decode($tokenResponse, true);

    if (
        $tokenStatus < 200 ||
        $tokenStatus >= 300 ||
        !is_array($tokenData) ||
        empty($tokenData['access_token']) ||
        isset($tokenData['error'])
    ) {
        throw new RuntimeException(
            'Unable to obtain GitHub access token.'
        );
    }

    $accessToken = (string) $tokenData['access_token'];

    // Retrieve the authenticated GitHub account.
    $githubUser = githubRequest(
        'https://api.github.com/user',
        $accessToken
    );

    $githubId = isset($githubUser['id'])
        ? (string) $githubUser['id']
        : '';

    $name = trim((string) ($githubUser['name'] ?? ''));

    if ($name === '') {
        $name = trim((string) ($githubUser['login'] ?? ''));
    }

    if ($githubId === '' || $name === '') {
        throw new RuntimeException(
            'GitHub account details are incomplete.'
        );
    }

    // Find the user's verified primary email.
    $emails = githubRequest(
        'https://api.github.com/user/emails',
        $accessToken
    );

    $email = '';

    foreach ($emails as $entry) {
        if (
            is_array($entry) &&
            ($entry['primary'] ?? false) === true &&
            ($entry['verified'] ?? false) === true &&
            !empty($entry['email']) &&
            filter_var($entry['email'], FILTER_VALIDATE_EMAIL)
        ) {
            $email = strtolower(trim((string) $entry['email']));
            break;
        }
    }

    if ($email === '') {
        throw new RuntimeException(
            'No verified primary email was available from GitHub. '
            . 'Verify an email in GitHub settings and try again.'
        );
    }

    require_once $dbFile;

    if (!isset($pdo) || !$pdo instanceof PDO) {
        throw new RuntimeException('Database connection unavailable.');
    }

    $pdo->beginTransaction();

    // Find an account already linked to this GitHub identity.
    $stmt = $pdo->prepare(
        'SELECT
            id,
            full_name,
            email,
            account_status,
            github_id,
            has_completed_onboarding
         FROM users
         WHERE github_id = ?
         LIMIT 1
         FOR UPDATE'
    );

    $stmt->execute([$githubId]);
    $user = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$user) {
        // Check for an existing Foundev account with this verified email.
        $stmt = $pdo->prepare(
            'SELECT
                id,
                full_name,
                email,
                account_status,
                github_id,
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
                !empty($user['github_id']) &&
                !hash_equals((string) $user['github_id'], $githubId)
            ) {
                throw new RuntimeException(
                    'This email is linked to another GitHub account.'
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

            // Link GitHub to the existing account.
            $stmt = $pdo->prepare(
                "UPDATE users
                 SET github_id = ?,
                     account_status = 'active',
                     email_verified_at =
                         COALESCE(email_verified_at, UTC_TIMESTAMP()),
                     updated_at = UTC_TIMESTAMP()
                 WHERE id = ?"
            );

            $stmt->execute([$githubId, $user['id']]);

            $user['github_id'] = $githubId;
            $user['account_status'] = 'active';
        } else {
            // Create a new GitHub account with a random password.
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
                        github_id,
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
                $githubId,
            ]);

            $user = [
                'id' => (int) $pdo->lastInsertId(),
                'full_name' => $name,
                'email' => $email,
                'account_status' => 'active',
                'github_id' => $githubId,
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

    githubRedirect('/external-users/student/dashboard.html');

} catch (Throwable $e) {
    if (
        isset($pdo) &&
        $pdo instanceof PDO &&
        $pdo->inTransaction()
    ) {
        $pdo->rollBack();
    }

    githubFail($e->getMessage());
}
