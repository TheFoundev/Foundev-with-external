
<?php

$localFile = __DIR__ . '/cashfree.local.php';
$local = [];

if (is_file($localFile)) {
    $loaded = require $localFile;

    if (is_array($loaded)) {
        $local = $loaded;
    }
}

$appId = $local['app_id'] ?? getenv('CASHFREE_APP_ID');
$secret = $local['secret_key'] ?? getenv('CASHFREE_SECRET_KEY');
$environment = $local['environment'] ?? getenv('CASHFREE_ENV') ?: 'sandbox';
$returnUrl = $local['return_url'] ?? getenv('FOUNDEV_PAYMENT_RETURN_URL') ?: '';
$webhookUrl = $local['webhook_url'] ?? getenv('FOUNDEV_CASHFREE_WEBHOOK_URL') ?: '';

$config = [
    'app_id' => trim((string) ($appId ?: '')),
    'secret_key' => trim((string) ($secret ?: '')),
    'environment' => strtolower(trim((string) $environment)),
    'return_url' => trim((string) $returnUrl),
    'webhook_url' => trim((string) $webhookUrl),
];

if (
    $config['app_id'] === '' ||
    $config['secret_key'] === '' ||
    !in_array($config['environment'], ['sandbox', 'production'], true)
) {
    throw new RuntimeException('Cashfree credentials are missing or invalid.');
}

$config['base_url'] = $config['environment'] === 'production'
    ? 'https://api.cashfree.com/pg'
    : 'https://sandbox.cashfree.com/pg';

return $config;
