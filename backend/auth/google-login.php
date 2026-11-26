<?php

/**
 * Foundev — Google Login Initiation
 *
 * Uses Google's OAuth 2.0 endpoints directly. This keeps Google sign-in
 * working on local XAMPP installs that do not have Composer's vendor/
 * directory installed.
 */

ini_set('display_errors', '0');
error_reporting(E_ALL);

$configFile = dirname(__DIR__) . '/config/google-oauth.php';

if (!is_file($configFile)) {
    error_log('[Foundev Google Login] OAuth config file not found.');
    http_response_code(500);
    exit('Google sign-in is not configured.');
}

$config = require $configFile;

if (
    empty($config['client_id'])
    || empty($config['client_secret'])
    || empty($config['redirect_uri'])
    || str_contains($config['client_id'], 'PASTE_YOUR_')
    || str_contains($config['client_secret'], 'PASTE_YOUR_')
) {
    http_response_code(500);
    exit('Please configure your Google OAuth credentials.');
}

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

try {
    // Unique state value protects the callback against CSRF.
    $state = bin2hex(random_bytes(32));

    $_SESSION['google_oauth_state'] = $state;
    $_SESSION['google_oauth_started_at'] = time();

    $authUrl = 'https://accounts.google.com/o/oauth2/v2/auth?' . http_build_query(
        [
            'client_id'     => $config['client_id'],
            'redirect_uri'  => $config['redirect_uri'],
            'response_type' => 'code',
            'scope'         => 'openid email profile',
            'access_type'   => 'online',
            'prompt'        => 'select_account',
            'state'         => $state,
        ],
        '',
        '&',
        PHP_QUERY_RFC3986
    );

    header('Location: ' . $authUrl);
    exit;

} catch (Throwable $e) {
    error_log(
        '[Foundev Google Login] Failed to start OAuth: '
        . $e->getMessage()
    );

    http_response_code(500);
    exit('Unable to start Google sign-in. Please try again.');
}
