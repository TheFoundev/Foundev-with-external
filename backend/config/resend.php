<?php

/**
 * Foundev — Resend Email Service
 * Supports local XAMPP and production environment variables.
 */

if (!function_exists('foundev_send_email')) {
    function foundev_send_email(
        string $to,
        string $subject,
        string $html
    ): bool {

        // Production: read credentials from environment variables.
        $apiKey = trim((string) getenv('RESEND_API_KEY'));
        $from = trim((string) getenv('RESEND_FROM'));
        $caFile = trim((string) (getenv('RESEND_CA_FILE') ?: ''));

        // Local development fallback: load local secrets.
        if ($apiKey === '' || $from === '') {
            $secretsFile = __DIR__ . '/secrets.local.php';

            if (is_file($secretsFile) && is_readable($secretsFile)) {
                try {
                    $config = require $secretsFile;

                    if (is_array($config)) {
                        $apiKey = $apiKey ?: trim(
                            (string) ($config['resend_api_key'] ?? '')
                        );

                        $from = $from ?: trim(
                            (string) ($config['resend_from'] ?? '')
                        );

                        $caFile = $caFile ?: trim(
                            (string) ($config['resend_ca_file'] ?? '')
                        );
                    }
                } catch (Throwable $e) {
                    error_log('[Foundev] Could not load local email configuration.');
                    return false;
                }
            }
        }

        if (!filter_var($to, FILTER_VALIDATE_EMAIL)) {
            error_log('[Foundev] Invalid recipient email address.');
            return false;
        }

        $senderEmail = $from;

        if (preg_match('/<\s*([^<>]+?)\s*>$/', $from, $matches) === 1) {
            $senderEmail = trim($matches[1]);
        }

        if (
            $apiKey === ''
            || !filter_var($senderEmail, FILTER_VALIDATE_EMAIL)
        ) {
            error_log('[Foundev] Invalid Resend credentials or sender.');
            return false;
        }

        if (!function_exists('curl_init')) {
            error_log('[Foundev] PHP cURL extension is not enabled.');
            return false;
        }

        if (
            $caFile !== ''
            && (!is_file($caFile) || !is_readable($caFile))
        ) {
            error_log('[Foundev] Configured CA certificate bundle is unavailable.');
            return false;
        }

        $payload = json_encode([
            'from'    => $from,
            'to'      => [$to],
            'subject' => $subject,
            'html'    => $html,
        ]);

        if ($payload === false) {
            error_log('[Foundev] Could not encode email payload.');
            return false;
        }

        $ch = curl_init('https://api.resend.com/emails');

        if ($ch === false) {
            error_log('[Foundev] Could not initialize cURL.');
            return false;
        }

        $options = [
            CURLOPT_POST           => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT        => 15,
            CURLOPT_HTTPHEADER     => [
                'Authorization: Bearer ' . $apiKey,
                'Content-Type: application/json',
                'Accept: application/json',
            ],
            CURLOPT_POSTFIELDS     => $payload,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
        ];

        if ($caFile !== '') {
            $options[CURLOPT_CAINFO] = $caFile;
        }

        curl_setopt_array($ch, $options);

        $response = curl_exec($ch);
        $curlError = curl_error($ch);
        $statusCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);

        curl_close($ch);

        if ($response === false) {
            error_log(
                '[Foundev] Resend transport error: ' .
                substr($curlError, 0, 300)
            );
            return false;
        }

        $decoded = json_decode($response, true);

        if ($statusCode < 200 || $statusCode >= 300) {
            $errorName = is_array($decoded)
                ? (string) ($decoded['name'] ?? 'unknown')
                : 'unknown';

            $errorMessage = is_array($decoded)
                ? (string) ($decoded['message'] ?? 'No error details')
                : 'Unrecognized API response';

            error_log(
                '[Foundev] Resend API error. HTTP ' . $statusCode .
                '; Type: ' . substr($errorName, 0, 100) .
                '; Message: ' . substr($errorMessage, 0, 300)
            );

            return false;
        }

        if (
            !is_array($decoded)
            || !isset($decoded['id'])
            || !is_string($decoded['id'])
            || $decoded['id'] === ''
        ) {
            error_log('[Foundev] Resend returned an unexpected success response.');
            return false;
        }

        error_log('[Foundev] Resend accepted the email request.');

        return true;
    }
}
