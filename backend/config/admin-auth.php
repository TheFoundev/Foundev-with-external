<?php

/*
|--------------------------------------------------------------------------
| Foundev — Super Admin Authentication Helpers
|--------------------------------------------------------------------------
|
| Shared helpers for the Super Admin authentication API. This file:
|   * loads the existing PDO connection from backend/config/db.php;
|   * starts an isolated admin session safely;
|   * exposes reusable authentication checks for admin endpoints.
|
| This file does NOT create any administrator account and contains no
| credentials. The first administrator must be inserted manually after
| importing database/migrations/001_create_super_admin_auth.sql.
|
*/

require_once __DIR__ . '/db.php';

if (!defined('FOUNDEV_ADMIN_SESSION_NAME')) {
    define('FOUNDEV_ADMIN_SESSION_NAME', 'foundev_admin_sid');
}

/*
|--------------------------------------------------------------------------
| Transport detection
|--------------------------------------------------------------------------
*/

function admin_is_https(): bool
{
    if (!empty($_SERVER['HTTPS']) && strtolower((string) $_SERVER['HTTPS']) !== 'off') {
        return true;
    }

    if (
        !empty($_SERVER['HTTP_X_FORWARDED_PROTO'])
        && strtolower((string) $_SERVER['HTTP_X_FORWARDED_PROTO']) === 'https'
    ) {
        return true;
    }

    if (isset($_SERVER['SERVER_PORT']) && (int) $_SERVER['SERVER_PORT'] === 443) {
        return true;
    }

    return false;
}

/*
|--------------------------------------------------------------------------
| Session configuration
|--------------------------------------------------------------------------
| Admin sessions use a dedicated session name so they never share state with
| student sessions (`PHPSESSID`). This keeps admin logout from affecting a
| student who happens to be logged in in the same browser.
*/

function admin_session_cookie_options(): array
{
    return [
        'lifetime' => 0,
        'path'     => '/',
        'domain'   => '',
        'secure'   => admin_is_https(),
        'httponly' => true,
        'samesite' => 'Lax',
    ];
}

function admin_start_session(): bool
{
    if (session_status() === PHP_SESSION_ACTIVE) {
        return true;
    }

    if (session_status() === PHP_SESSION_DISABLED) {
        return false;
    }

    ini_set('session.use_strict_mode', '1');
    ini_set('session.use_only_cookies', '1');
    ini_set('session.cookie_httponly', '1');

    session_name(FOUNDEV_ADMIN_SESSION_NAME);

    if (PHP_VERSION_ID >= 70300) {
        session_set_cookie_params(admin_session_cookie_options());
    } else {
        $options = admin_session_cookie_options();

        session_set_cookie_params(
            $options['lifetime'],
            $options['path'],
            $options['domain'],
            $options['secure'],
            $options['httponly']
        );
    }

    return session_start();
}

/*
|--------------------------------------------------------------------------
| JSON response helper
|--------------------------------------------------------------------------
*/

function admin_json_response(int $status, array $body, array $headers = []): void
{
    if (!headers_sent()) {
        http_response_code($status);

        header('Content-Type: application/json; charset=UTF-8');
        header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
        header('Pragma: no-cache');
        header('X-Content-Type-Options: nosniff');
        header('Referrer-Policy: same-origin');

        foreach ($headers as $name => $value) {
            header($name . ': ' . $value);
        }
    }

    echo json_encode(
        $body,
        JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE
    );

    exit;
}

/*
|--------------------------------------------------------------------------
| Client IP (used only for throttling, never trusted as identity)
|--------------------------------------------------------------------------
*/

function admin_client_ip(): string
{
    $ip = (string) ($_SERVER['REMOTE_ADDR'] ?? '');

    if (strlen($ip) > 45) {
        $ip = substr($ip, 0, 45);
    }

    return $ip;
}

/*
|--------------------------------------------------------------------------
| Administrator lookup
|--------------------------------------------------------------------------
| Returns the minimal safe administrator record only when the account exists
| and is active. Never returns the password hash.
*/

function admin_find_active(PDO $pdo, int $adminId): ?array
{
    if ($adminId <= 0) {
        return null;
    }

    try {
        $stmt = $pdo->prepare(
            'SELECT id, full_name, email, account_status
             FROM super_admins
             WHERE id = :id
             LIMIT 1'
        );

        $stmt->execute(['id' => $adminId]);
        $admin = $stmt->fetch();

    } catch (Throwable $e) {
        error_log(
            '[Foundev Admin Auth] Administrator lookup failed: '
            . substr($e->getMessage(), 0, 300)
        );

        return null;
    }

    if (!$admin) {
        return null;
    }

    if (strtolower(trim((string) ($admin['account_status'] ?? ''))) !== 'active') {
        return null;
    }

    return $admin;
}

/*
|--------------------------------------------------------------------------
| Current session authentication check
|--------------------------------------------------------------------------
| Starts the admin session if needed and returns the active administrator, or
| null when there is no valid, active authenticated session.
*/

function admin_current(PDO $pdo): ?array
{
    if (!admin_start_session()) {
        return null;
    }

    $adminId = (int) ($_SESSION['admin_id'] ?? 0);

    if ($adminId <= 0 || empty($_SESSION['admin_authenticated'])) {
        return null;
    }

    return admin_find_active($pdo, $adminId);
}

/*
|--------------------------------------------------------------------------
| Guard for admin endpoints
|--------------------------------------------------------------------------
| Emits a safe 401 JSON response and exits when not authenticated. Otherwise
| returns the administrator record for reuse by the calling endpoint.
*/

function admin_require_auth(PDO $pdo): array
{
    $admin = admin_current($pdo);

    if ($admin === null) {
        admin_json_response(401, [
            'success'       => false,
            'authenticated' => false,
            'message'       => 'Authentication required.',
        ]);
    }

    return $admin;
}

/*
|--------------------------------------------------------------------------
| Destroy the admin session
|--------------------------------------------------------------------------
| Clears session data, expires the admin cookie using the same attributes it
| was created with, and destroys only the admin session.
*/

function admin_clear_session(): void
{
    if (session_status() !== PHP_SESSION_ACTIVE) {
        admin_start_session();
    }

    $_SESSION = [];

    if (session_status() === PHP_SESSION_ACTIVE && ini_get('session.use_cookies')) {
        $params = session_get_cookie_params();

        setcookie(
            session_name(),
            '',
            [
                'expires'  => time() - 42000,
                'path'     => $params['path'],
                'domain'   => $params['domain'],
                'secure'   => (bool) $params['secure'],
                'httponly' => (bool) $params['httponly'],
                'samesite' => 'Lax',
            ]
        );
    }

    if (session_status() === PHP_SESSION_ACTIVE) {
        session_destroy();
    }
}
