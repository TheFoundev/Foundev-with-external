<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require_once __DIR__ . '/../backend/config/db.php';
require_once __DIR__ . '/../backend/lib/learning-package.php';

function usage(): never
{
    fwrite(STDERR, "Usage:\n  php tools/import-project-zips.php --all <directory> [--dry-run]\n  php tools/import-project-zips.php --project <catalogue-id> --zip <file.zip> [--dry-run]\n\nBulk mode maps ZIP manifest slugs or filenames to normalized catalogue titles/package paths.\n");
    exit(2);
}

$args = $argv;
array_shift($args);
$options = [];
for ($i = 0; $i < count($args); $i++) {
    if ($args[$i] === '--dry-run') { $options['dry_run'] = true; continue; }
    if (in_array($args[$i], ['--all','--project','--zip'], true)) {
        if (!isset($args[$i + 1])) usage();
        $options[substr($args[$i], 2)] = $args[++$i];
        continue;
    }
    usage();
}
if (isset($options['all']) === isset($options['zip'])) usage();
if (isset($options['zip']) && empty($options['project'])) usage();

function slug(string $value): string
{
    $value = strtolower(trim($value));
    $value = preg_replace('/[^a-z0-9]+/', '-', $value) ?? '';
    return trim($value, '-');
}

function catalogMap(PDO $pdo): array
{
    $rows = $pdo->query('SELECT id, title, package_path FROM project_catalogue')->fetchAll(PDO::FETCH_ASSOC);
    $map = [];
    foreach ($rows as $row) {
        $map[slug((string) $row['title'])] = (int) $row['id'];
        $path = trim((string) ($row['package_path'] ?? ''));
        if ($path !== '') $map[slug(pathinfo($path, PATHINFO_FILENAME))] = (int) $row['id'];
    }
    return $map;
}

function readManifestSlug(string $zipPath): ?string
{
    if (!class_exists(ZipArchive::class)) throw new RuntimeException('PHP ZipArchive is required; enable the PHP zip extension.');
    $zip = new ZipArchive();
    if ($zip->open($zipPath, ZipArchive::CHECKCONS) !== true) throw new InvalidArgumentException('Invalid ZIP archive.');
    try {
        $manifestIndex = $zip->locateName('manifest.json', ZipArchive::FL_NOCASE);
        if ($manifestIndex === false) {
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $stat = $zip->statIndex($i);
                if (is_array($stat) && preg_match('~^[^/]+/manifest\.json$~i', (string) ($stat['name'] ?? ''))) { $manifestIndex = $i; break; }
            }
        }
        if ($manifestIndex === false) return null;
        $raw = $zip->getFromIndex($manifestIndex);
        $manifest = is_string($raw) ? json_decode($raw, true) : null;
        return is_array($manifest) && is_string($manifest['project_slug'] ?? null) ? slug($manifest['project_slug']) : null;
    } finally { $zip->close(); }
}

function processZip(PDO $pdo, string $zipPath, ?int $projectId, array $catalogue, bool $dryRun): array
{
    if (!is_file($zipPath) || strtolower(pathinfo($zipPath, PATHINFO_EXTENSION)) !== 'zip') throw new InvalidArgumentException('Input is not a ZIP file.');
    $sha = hash_file('sha256', $zipPath);
    $manifestSlug = readManifestSlug($zipPath);
    if ($projectId === null) {
        $key = $manifestSlug ?: slug(pathinfo($zipPath, PATHINFO_FILENAME));
        $projectId = $catalogue[$key] ?? null;
        if (!$projectId) throw new InvalidArgumentException("No catalogue project matches package slug '{$key}'. Use --project for a single package or align the catalogue title/package path.");
    }
    $projectStmt = $pdo->prepare('SELECT id, title FROM project_catalogue WHERE id = :id');
    $projectStmt->execute(['id' => $projectId]);
    $project = $projectStmt->fetch(PDO::FETCH_ASSOC);
    if (!$project) throw new InvalidArgumentException("Catalogue project {$projectId} was not found.");

    $staging = null; $final = null; $renamed = false;
    try {
        if ($dryRun) {
            $index = foundev_index_zip($zipPath, '', false);
            return ['file' => basename($zipPath), 'status' => 'dry-run', 'project_id' => (int) $projectId, 'project' => $project['title'], 'sha256' => $sha, 'files' => $index['file_count'], 'modules' => $index['module_count'], 'lessons' => $index['lesson_count'], 'assessments' => $index['assessment_count'], 'questions' => $index['question_count'], 'warnings' => $index['warnings']];
        }

        $existing = $pdo->prepare('SELECT id FROM learning_content_packages WHERE catalogue_project_id = :project_id AND sha256 = :sha LIMIT 1');
        $existing->execute(['project_id' => $projectId, 'sha' => $sha]);
        $oldId = $existing->fetchColumn();
        if ($oldId) return ['file' => basename($zipPath), 'status' => 'unchanged', 'project_id' => (int) $projectId, 'package_id' => (int) $oldId, 'sha256' => $sha];

        $root = foundev_private_storage_root();
        if (!is_dir($root) && !mkdir($root, 0750, true) && !is_dir($root)) throw new RuntimeException('Private storage cannot be created.');
        $staging = $root . DIRECTORY_SEPARATOR . '.import-' . bin2hex(random_bytes(16));
        $index = foundev_index_zip($zipPath, $staging, true);
        if (!copy($zipPath, $staging . DIRECTORY_SEPARATOR . 'original.zip')) throw new RuntimeException('Could not preserve the original ZIP.');
        @chmod($staging . DIRECTORY_SEPARATOR . 'original.zip', 0640);

        $pdo->beginTransaction();
        $lock = $pdo->prepare('SELECT id FROM project_catalogue WHERE id = :id FOR UPDATE');
        $lock->execute(['id' => $projectId]);
        $versionStmt = $pdo->prepare('SELECT COALESCE(MAX(version_number),0)+1 FROM learning_content_packages WHERE catalogue_project_id = :project_id');
        $versionStmt->execute(['project_id' => $projectId]);
        $version = (int) $versionStmt->fetchColumn();
        $relative = 'learning-content-imports/project-' . $projectId . '/package-';
        $manifestJson = $index['manifest'] === null ? null : json_encode($index['manifest'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $report = json_encode([
            'status' => 'indexed', 'validation_passed' => false,
            'file_count' => $index['file_count'], 'module_count' => $index['module_count'],
            'lesson_count' => $index['lesson_count'], 'assessment_count' => $index['assessment_count'],
            'assessment_question_count' => $index['question_count'], 'warnings' => $index['warnings'],
            'sha256' => $sha, 'indexed_at' => gmdate('c'),
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $insert = $pdo->prepare(
            "INSERT INTO learning_content_packages
                (catalogue_project_id, version_number, original_filename, sha256, storage_path,
                 extracted_path, indexed_at, status, manifest_json, validation_report_json)
             VALUES (:project_id, :version, :filename, :sha, :zip_path, :extract_path,
                     UTC_TIMESTAMP(), 'uploaded', :manifest, :report)"
        );
        // ID is allocated below; token paths are updated before transaction commit.
        $insert->execute([
            'project_id' => $projectId, 'version' => $version,
            'filename' => substr(basename($zipPath), 0, 255), 'sha' => $sha,
            'zip_path' => 'private://pending', 'extract_path' => 'private://pending',
            'manifest' => $manifestJson, 'report' => $report,
        ]);
        $packageId = (int) $pdo->lastInsertId();
        $relative = 'learning-content-imports/project-' . $projectId . '/package-' . $packageId;
        $final = foundev_package_path('private://' . $relative);
        if (!is_dir(dirname($final)) && !mkdir(dirname($final), 0750, true) && !is_dir(dirname($final))) throw new RuntimeException('Package storage path cannot be created.');
        if (file_exists($final) || !rename($staging, $final)) throw new RuntimeException('Package could not be installed atomically.');
        $renamed = true;
        $update = $pdo->prepare('UPDATE learning_content_packages SET storage_path = :zip_path, extracted_path = :extract_path WHERE id = :id');
        $update->execute(['zip_path' => 'private://' . $relative . '/original.zip', 'extract_path' => 'private://' . $relative . '/files', 'id' => $packageId]);
        foundev_store_package_index($pdo, $packageId, $index);
        $pdo->commit();
        return ['file' => basename($zipPath), 'status' => 'uploaded-for-review', 'project_id' => (int) $projectId, 'package_id' => $packageId, 'version' => $version, 'sha256' => $sha, 'files' => $index['file_count'], 'modules' => $index['module_count'], 'lessons' => $index['lesson_count'], 'assessments' => $index['assessment_count'], 'questions' => $index['question_count'], 'warnings' => $index['warnings']];
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        if ($renamed && $final !== null) foundev_safe_remove_tree($final);
        elseif ($staging !== null) foundev_safe_remove_tree($staging);
        throw $error;
    }
}

$catalogue = catalogMap($pdo);
$jobs = [];
if (isset($options['zip'])) {
    $id = filter_var($options['project'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    if (!$id) usage();
    $jobs[] = [$options['zip'], (int) $id];
} else {
    $directory = realpath($options['all']);
    if ($directory === false || !is_dir($directory)) { fwrite(STDERR, "Directory not found.\n"); exit(2); }
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS)) as $file) {
        if ($file->isFile() && strtolower($file->getExtension()) === 'zip') $jobs[] = [$file->getPathname(), null];
    }
}
if (!$jobs) { fwrite(STDOUT, "No ZIP files found.\n"); exit(0); }

$failures = 0;
foreach ($jobs as [$file, $projectId]) {
    try { $result = processZip($pdo, $file, $projectId, $catalogue, !empty($options['dry_run'])); }
    catch (Throwable $error) { $failures++; $result = ['file' => basename($file), 'status' => 'failed', 'message' => $error->getMessage()]; }
    fwrite(STDOUT, json_encode($result, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . PHP_EOL);
}
fwrite(STDOUT, sprintf("Processed %d ZIP(s); %d failed.%s\n", count($jobs), $failures, !empty($options['dry_run']) ? ' Dry run: no project/database files were written.' : ''));
exit($failures > 0 ? 1 : 0);
