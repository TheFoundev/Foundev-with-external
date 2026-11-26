<?php

declare(strict_types=1);

$config = [
    'client_id' => 'Ov23liMktkH7P6a67tYX',
    'client_secret' => '3ee13136ad7027cd80033cada3e5a72797502a90',
    'redirect_uri' => 'http://localhost/backend/auth/github-callback.php',
];

$localFile = __DIR__ . '/github-oauth.local.php';

if (is_file($localFile)) {
    $localConfig = require $localFile;

    if (is_array($localConfig)) {
        $config = array_merge($config, $localConfig);
    }
}

return $config;
