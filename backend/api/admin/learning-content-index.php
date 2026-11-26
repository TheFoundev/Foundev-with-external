<?php
declare(strict_types=1);

ini_set('display_errors', '0');
ini_set('log_errors', '1');
error_reporting(E_ALL);

require_once __DIR__ . '/project-catalogue-helper.php';
require_once __DIR__ . '/../../lib/learning-package.php';

function lci_reply(int $status, array $body): never
{
    catalogue_response($body, $status);
    exit;
}

try {
    if (strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? '')) !== 'POST') {
        header('Allow: POST');
        lci_reply(405, ['success' => false, 'message' => 'Method not allowed.']);
    }
    if (!isset($pdo) || !($pdo instanceof PDO)) {
        lci_reply(500, ['success' => false, 'message' => 'Database connection is unavailable.']);
    }
    catalogue_require_admin($pdo);
    $input = json_decode((string) file_get_contents('php://input'), true);
    $packageId = filter_var(is_array($input) ? ($input['package_id'] ?? null) : null, FILTER_VALIDATE_INT);
    if (!$packageId || $packageId < 1) {
        lci_reply(422, ['success' => false, 'message' => 'A valid package ID is required.']);
    }

    $stmt = $pdo->prepare(
        'SELECT id, catalogue_project_id, storage_path, extracted_path, sha256, indexed_at
         FROM learning_content_packages WHERE id = :id LIMIT 1'
    );
    $stmt->execute(['id' => $packageId]);
    $package = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$package) lci_reply(404, ['success' => false, 'message' => 'Learning package not found.']);

    if (!empty($package['extracted_path']) && !empty($package['indexed_at'])) {
        try {
            $existing = foundev_package_path((string) $package['extracted_path']);
            if (is_dir($existing)) {
                lci_reply(200, [
                    'success' => true, 'message' => 'Package is already indexed.',
                    'package_id' => (int) $packageId, 'already_indexed' => true,
                ]);
            }
        } catch (Throwable) {
            // Missing extracted content is repaired by rebuilding from the private ZIP.
        }
    }

    $storedZip = (string) ($package['storage_path'] ?? '');
    $legacyZipPath = null;
    if (str_starts_with($storedZip, 'private://')) {
        $zipPath = foundev_package_path($storedZip);
    } else {
        $legacyPrefix = 'storage/learning-content-packages/';
        $normalized = str_replace('\\', '/', $storedZip);
        if (!str_starts_with($normalized, $legacyPrefix)) {
            throw new RuntimeException('The stored ZIP reference is invalid.');
        }
        $filename = substr($normalized, strlen($legacyPrefix));
        if (!preg_match('/^[a-f0-9]{48}\.zip$/i', $filename)) {
            throw new RuntimeException('The stored ZIP filename is invalid.');
        }
        $zipPath = dirname(__DIR__, 3) . '/storage/learning-content-packages/' . $filename;
        $legacyZipPath = $zipPath;
    }
    if (!is_file($zipPath)) throw new RuntimeException('The stored ZIP file is missing.');

    $root = foundev_private_storage_root();
    $staging = $root . DIRECTORY_SEPARATOR . '.staging-' . bin2hex(random_bytes(16));
    $relativeFinal = 'learning-content-extracted/project-' . (int) $package['catalogue_project_id']
        . '/package-' . (int) $packageId;
    $final = foundev_package_path('private://' . $relativeFinal);
    $createdFinal = false;

    try {
        $index = foundev_index_zip($zipPath, $staging);
        if ($index['file_count'] < 1) throw new InvalidArgumentException('The ZIP has no usable content files.');
        if ($legacyZipPath !== null) {
            if (!copy($zipPath, $staging . DIRECTORY_SEPARATOR . 'original.zip')) throw new RuntimeException('Unable to move the original ZIP into private storage.');
            @chmod($staging . DIRECTORY_SEPARATOR . 'original.zip', 0640);
        }
        if (!is_dir(dirname($final)) && !mkdir(dirname($final), 0750, true) && !is_dir(dirname($final))) {
            throw new RuntimeException('Unable to create the package destination directory.');
        }
        if (file_exists($final)) throw new RuntimeException('The package destination already exists and cannot be overwritten safely.');

        $pdo->beginTransaction();
        $check = $pdo->prepare('SELECT id FROM learning_content_packages WHERE id = :id FOR UPDATE');
        $check->execute(['id' => $packageId]);
        if (!$check->fetchColumn()) throw new RuntimeException('The package was removed during indexing.');

        $delete = $pdo->prepare('DELETE FROM learning_package_items WHERE package_id = :id');
        $delete->execute(['id' => $packageId]);
        if (!rename($staging, $final)) throw new RuntimeException('Unable to atomically install the extracted package.');
        $createdFinal = true;
        foundev_store_package_index($pdo, (int) $packageId, $index);

        $report = [
            'status' => 'indexed', 'file_count' => $index['file_count'],
            'module_count' => $index['module_count'], 'lesson_count' => $index['lesson_count'],
            'assessment_count' => $index['assessment_count'], 'warnings' => $index['warnings'],
            'sha256' => $index['sha256'], 'indexed_at' => gmdate('c'),
        ];
        $update = $pdo->prepare(
            'UPDATE learning_content_packages
             SET storage_path = :storage, sha256 = :sha, extracted_path = :extracted, indexed_at = UTC_TIMESTAMP(),
                 manifest_json = COALESCE(:manifest, manifest_json),
                 validation_report_json = :report
             WHERE id = :id'
        );
        $update->execute([
            'storage' => $legacyZipPath !== null ? 'private://' . $relativeFinal . '/original.zip' : $storedZip,
            'sha' => $index['sha256'], 'extracted' => 'private://' . $relativeFinal . '/files',
            'manifest' => $index['manifest'] !== null ? json_encode($index['manifest'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) : null,
            'report' => json_encode($report, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
            'id' => $packageId,
        ]);
        $pdo->commit();
        if ($legacyZipPath !== null && is_file($legacyZipPath)) @unlink($legacyZipPath);

        lci_reply(200, [
            'success' => true, 'message' => 'Package extracted and indexed.',
            'package_id' => (int) $packageId, 'already_indexed' => false,
            'summary' => [
                'files' => $index['file_count'], 'modules' => $index['module_count'],
                'lessons' => $index['lesson_count'], 'assessments' => $index['assessment_count'],
                'warnings' => $index['warnings'], 'sha256' => $index['sha256'],
            ],
        ]);
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        if ($createdFinal) foundev_safe_remove_tree($final);
        else foundev_safe_remove_tree($staging);
        throw $error;
    }
} catch (InvalidArgumentException $error) {
    lci_reply(422, ['success' => false, 'message' => $error->getMessage()]);
} catch (Throwable $error) {
    error_log('[Foundev learning package index] ' . get_class($error) . ': ' . $error->getMessage());
    lci_reply(500, ['success' => false, 'message' => 'Package indexing failed. Check the server log.']);
}
