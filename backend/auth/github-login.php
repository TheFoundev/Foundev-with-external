<?php

declare(strict_types=1);

/**
 * Foundev — Start GitHub OAuth
 */

ini_set('display_errors', '0');
error_reporting(E_ALL);

$configFile = dirname(__DIR__) . '/config/github-oauth.php';

if (!is_file($configFile)) {
    error_log('[Foundev GitHub Login] OAuth config file missing.');
    http_response_code(500);
    exit('GitHub sign-in is not configured.');
}

$config = require $configFile;

if (
    !is_array($config) ||
    empty($config['client_id']) ||
    empty($config['client_secret']) ||
    empty($config['redirect_uri']) ||
    str_contains($config['client_id'], 'PASTE_YOUR_') ||
    str_contains($config['client_secret'], 'PASTE_YOUR_')
) {
    http_response_code(500);
    exit('Please configure your GitHub OAuth credentials.');
}

$isHttps = !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off';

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

try {
    // Generate state to protect against forged OAuth callbacks.
    $state = bin2hex(random_bytes(32));

    $_SESSION['github_oauth_state'] = $state;
    $_SESSION['github_oauth_started_at'] = time();

    $params = http_build_query([
        'client_id' => $config['client_id'],
        'redirect_uri' => $config['redirect_uri'],
        'scope' => 'read:user user:email',
        'state' => $state,
        'allow_signup' => 'true',
    ]);

    header('Location: https://github.com/login/oauth/authorize?' . $params);
    exit;

} catch (Throwable $e) {
    error_log('[Foundev GitHub Login] ' . $e->getMessage());
    http_response_code(500);
    exit('Unable to start GitHub sign-in. Please try again.');
}