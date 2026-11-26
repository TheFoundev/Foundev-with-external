
<?php

ini_set('display_errors', '0');
ini_set('log_errors', '1');
error_reporting(E_ALL);

header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');
header('X-Content-Type-Options: nosniff');

$isLocal = in_array(
    strtolower((string) ($_SERVER['HTTP_HOST'] ?? '')),
    ['localhost', 'localhost:80', '127.0.0.1', '127.0.0.1:80'],
    true
);

if (!$isLocal) {
    http_response_code(403);
    exit('This temporary tool is available only on local XAMPP.');
}

$message = '';
$success = false;

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    $email = strtolower(trim((string) ($_POST['email'] ?? '')));
    $password = (string) ($_POST['password'] ?? '');
    $confirmPassword = (string) ($_POST['confirm_password'] ?? '');

    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $message = 'Enter a valid administrator email address.';
    } elseif (strlen($password) < 12 || strlen($password) > 72) {
        $message = 'Password must be between 12 and 72 characters.';
    } elseif (!hash_equals($password, $confirmPassword)) {
        $message = 'The passwords do not match.';
    } else {
        try {
            $dbFile = dirname(__DIR__) . '/config/db.php';

            if (!is_file($dbFile)) {
                throw new RuntimeException('Database configuration not found.');
            }

            require_once $dbFile;

            if (!isset($pdo) || !($pdo instanceof PDO)) {
                throw new RuntimeException('PDO connection unavailable.');
            }

            $check = $pdo->prepare(
                'SELECT id FROM institute_admins
                 WHERE LOWER(TRIM(email)) = :email
                 LIMIT 2'
            );
            $check->execute(['email' => $email]);
            $admins = $check->fetchAll(PDO::FETCH_ASSOC);

            if (count($admins) !== 1) {
                $message = count($admins) === 0
                    ? 'No institute administrator was found for that email.'
                    : 'Multiple accounts match this email. Contact support.';
            } else {
                $hash = password_hash($password, PASSWORD_DEFAULT);

                $update = $pdo->prepare(
                    'UPDATE institute_admins
                     SET password_hash = :hash
                     WHERE id = :id'
                );

                $update->execute([
                    'hash' => $hash,
                    'id' => (int) $admins[0]['id'],
                ]);

                $verify = $pdo->prepare(
                    'SELECT password_hash
                     FROM institute_admins
                     WHERE id = :id'
                );
                $verify->execute(['id' => (int) $admins[0]['id']]);
                $storedHash = $verify->fetchColumn();

                if (
                    is_string($storedHash) &&
                    password_verify($password, $storedHash)
                ) {
                    $success = true;
                    $message = 'Password reset successfully. You can now sign in.';
                } else {
                    $message = 'Password update could not be verified. Check the PHP error log.';
                }
            }
        } catch (Throwable $e) {
            error_log('[Foundev Temporary Password Reset] ' . $e->getMessage());
            http_response_code(500);
            $message = 'A server error occurred. Check the XAMPP PHP error log.';
        }
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Temporary Institute Password Reset</title>
    <style>
        body {
            margin: 0;
            padding: 32px 16px;
            background: #f7f4ee;
            color: #211a14;
            font-family: Arial, sans-serif;
        }
        main {
            max-width: 480px;
            margin: 30px auto;
            padding: 28px;
            background: #fffdf9;
            border: 1px solid #ded4c7;
        }
        h1 { font-size: 25px; }
        label {
            display: block;
            margin: 18px 0 7px;
        }
        input {
            box-sizing: border-box;
            width: 100%;
            padding: 12px;
            font-size: 16px;
        }
        button {
            width: 100%;
            margin-top: 24px;
            padding: 14px;
            border: 0;
            background: #211a14;
            color: white;
            font-weight: bold;
            cursor: pointer;
        }
        .message {
            padding: 12px;
            border: 1px solid #ded4c7;
            overflow-wrap: anywhere;
        }
        .success { color: #167647; }
        .error { color: #b42318; }
    </style>
</head>
<body>
<main>
    <h1>Institute administrator password reset</h1>
    <p>Use this temporary form only on your local development environment.</p>

    <?php if ($message !== ''): ?>
        <p class="message <?= $success ? 'success' : 'error' ?>"
           role="status"><?= htmlspecialchars($message, ENT_QUOTES, 'UTF-8') ?></p>
    <?php endif; ?>

    <?php if (!$success): ?>
    <form method="post" action="">
        <label for="email">Administrator email</label>
        <input
            id="email"
            name="email"
            type="email"
            maxlength="254"
            autocomplete="username"
            required
            value="<?= htmlspecialchars(
                (string) ($_POST['email'] ?? ''),
                ENT_QUOTES,
                'UTF-8'
            ) ?>"
        >

        <label for="password">New password</label>
        <input
            id="password"
            name="password"
            type="password"
            minlength="12"
            maxlength="72"
            autocomplete="new-password"
            required
        >

        <label for="confirm_password">Confirm new password</label>
        <input
            id="confirm_password"
            name="confirm_password"
            type="password"
            minlength="12"
            maxlength="72"
            autocomplete="new-password"
            required
        >

        <button type="submit">Reset administrator password</button>
    </form>
    <?php else: ?>
        <p><a href="../../pages/institute-admin-login.html">Go to institute login</a></p>
    <?php endif; ?>
</main>
</body>
</html>
