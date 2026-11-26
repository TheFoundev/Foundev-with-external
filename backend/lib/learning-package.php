<?php
declare(strict_types=1);

/** Shared private package storage and ZIP indexing helpers. */

function foundev_private_storage_root(): string
{
    $configured = getenv('FOUNDEV_PRIVATE_STORAGE');
    if (!is_string($configured) || trim($configured) === '') {
        $localConfig = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'config'
            . DIRECTORY_SEPARATOR . 'learning-storage.local.php';
        if (is_file($localConfig)) {
            $localPath = require $localConfig;
            if (is_string($localPath)) $configured = $localPath;
        }
    }
    $documentRoot = (string) ($_SERVER['DOCUMENT_ROOT'] ?? '');
    if (is_string($configured) && trim($configured) !== '') {
        $candidate = trim($configured);
    } else {
        $base = $documentRoot !== '' ? dirname($documentRoot) : dirname(__DIR__, 4);
        $candidate = rtrim($base, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'foundev-private-storage';
    }
    if (!preg_match('~^(?:[A-Za-z]:[\\\\/]|/)~', $candidate)) {
        throw new RuntimeException('FOUNDEV_PRIVATE_STORAGE must be an absolute path.');
    }
    $realCandidate = realpath($candidate);
    if ($realCandidate === false) {
        $parent = realpath(dirname($candidate));
        $realCandidate = $parent !== false ? $parent . DIRECTORY_SEPARATOR . basename($candidate) : $candidate;
    }
    $realDocumentRoot = $documentRoot !== '' ? realpath($documentRoot) : false;
    if ($realDocumentRoot !== false) {
        $rootPrefix = rtrim($realDocumentRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
        if (strcasecmp(rtrim($realCandidate, DIRECTORY_SEPARATOR), rtrim($realDocumentRoot, DIRECTORY_SEPARATOR)) === 0
            || strncasecmp($realCandidate, $rootPrefix, strlen($rootPrefix)) === 0) {
            throw new RuntimeException('Learning package storage must be outside the web root.');
        }
    }
    return rtrim($realCandidate, DIRECTORY_SEPARATOR);
}

function foundev_package_path(string $relative): string
{
    $relative = str_replace('\\', '/', trim($relative));
    if (!preg_match('~^private://([a-zA-Z0-9._/-]+)$~', $relative, $m)) {
        throw new RuntimeException('The package storage reference is invalid.');
    }
    $parts = explode('/', $m[1]);
    if (in_array('..', $parts, true) || in_array('.', $parts, true)) {
        throw new RuntimeException('The package storage reference is invalid.');
    }
    return foundev_private_storage_root() . DIRECTORY_SEPARATOR
        . str_replace('/', DIRECTORY_SEPARATOR, $m[1]);
}

function foundev_safe_remove_tree(string $path): void
{
    if (!is_dir($path) || is_link($path)) {
        if (is_file($path) || is_link($path)) @unlink($path);
        return;
    }
    $items = new FilesystemIterator($path, FilesystemIterator::SKIP_DOTS);
    foreach ($items as $item) {
        $itemPath = $item->getPathname();
        if ($item->isDir() && !$item->isLink()) foundev_safe_remove_tree($itemPath);
        else @unlink($itemPath);
    }
    @rmdir($path);
}

function foundev_label_from_path(string $path): string
{
    $name = pathinfo(basename($path), PATHINFO_FILENAME);
    $name = preg_replace('/^\d+[-_. ]*/', '', $name) ?? $name;
    $name = preg_replace('/\b(module|lesson|exercise)[-_. ]*\d+(?:[-_. ]*\d+)?\b/i', '$1', $name) ?? $name;
    return ucwords(str_replace(['-', '_'], ' ', trim($name))) ?: 'Learning item';
}

function foundev_natural_compare(string $a, string $b): int
{
    return strnatcasecmp($a, $b);
}

/**
 * Safely extract and index an uploaded ZIP into a staging directory.
 * Package files are never executed. Unsafe server-side/executable formats are
 * reported and omitted; answer-key JSON is retained privately but protected.
 */
function foundev_index_zip(string $zipPath, string $stagingDirectory, bool $extract = true): array
{
    $limit = static function (string $name, int $default, int $minimum, int $maximum): int {
        $value = getenv($name);
        $parsed = is_string($value) && ctype_digit($value) ? (int) $value : $default;
        return min($maximum, max($minimum, $parsed));
    };
    $maxUploadBytes = $limit('FOUNDEV_PACKAGE_MAX_UPLOAD_BYTES', 50 * 1024 * 1024, 1024, 1024 * 1024 * 1024);
    $archiveSize = is_file($zipPath) ? filesize($zipPath) : false;
    if ($archiveSize === false || $archiveSize < 1 || $archiveSize > $maxUploadBytes) {
        throw new InvalidArgumentException('The ZIP exceeds the configured upload-size limit.');
    }
    if (!class_exists(ZipArchive::class)) {
        throw new RuntimeException('PHP ZipArchive is required; enable the PHP zip extension.');
    }

    $zip = new ZipArchive();
    if ($zip->open($zipPath, ZipArchive::CHECKCONS) !== true) {
        throw new InvalidArgumentException('The uploaded file is not a valid ZIP archive.');
    }

    $entries = [];
    $warnings = [];
    $totalBytes = 0;
    $maxEntries = $limit('FOUNDEV_PACKAGE_MAX_ENTRIES', 5000, 1, 100000);
    $maxFileBytes = $limit('FOUNDEV_PACKAGE_MAX_FILE_BYTES', 20 * 1024 * 1024, 1, 1024 * 1024 * 1024);
    $maxTotalBytes = $limit('FOUNDEV_PACKAGE_MAX_TOTAL_BYTES', 200 * 1024 * 1024, 1, 5 * 1024 * 1024 * 1024);
    $maxCompressionRatio = $limit('FOUNDEV_PACKAGE_MAX_COMPRESSION_RATIO', 200, 1, 10000);
    $blockedExtensions = ['php','phtml','phar','php3','php4','php5','php7','sh','bash','exe','dll','com','bat','cmd','ps1','msi','jar','class','cgi','pl','pyc'];

    try {
        if ($zip->numFiles < 1 || $zip->numFiles > $maxEntries) {
            throw new InvalidArgumentException('The ZIP must contain between 1 and 5000 entries.');
        }

        for ($i = 0; $i < $zip->numFiles; $i++) {
            $stat = $zip->statIndex($i);
            if (!is_array($stat) || !isset($stat['name'])) {
                throw new InvalidArgumentException('The ZIP contains an unreadable entry.');
            }
            $original = (string) $stat['name'];
            $name = str_replace('\\', '/', $original);
            while (str_starts_with($name, './')) $name = substr($name, 2);
            $directory = str_ends_with($name, '/');

            if ($name === '' || str_starts_with($name, '/')
                || preg_match('/^[A-Za-z]:/', $name) === 1
                || preg_match('~(^|/)\.\.(/|$)~', $name) === 1
                || str_contains($name, "\0") || preg_match('/[\x00-\x1F]/', $name) === 1) {
                throw new InvalidArgumentException('The ZIP contains an unsafe path.');
            }
            $name = preg_replace('~/+~', '/', $name) ?? $name;
            if (isset($entries[$name])) throw new InvalidArgumentException('The ZIP contains duplicate paths.');

            // Exercise assignments are retired from learner packages; keep lesson and assessment files intact.
            if (preg_match('~(?:^|/)modules/[^/]+/exercises?/~i', $name)) continue;

            $opsys = 0;
            $attributes = 0;
            if ($zip->getExternalAttributesIndex($i, $opsys, $attributes)) {
                $mode = ($attributes >> 16) & 0170000;
                if ($mode === 0120000) throw new InvalidArgumentException('The ZIP contains a symbolic link.');
                if ($mode !== 0 && !in_array($mode, [0100000, 0040000], true)) {
                    throw new InvalidArgumentException('The ZIP contains a non-regular file entry.');
                }
            }

            $size = (int) ($stat['size'] ?? 0);
            $compressed = (int) ($stat['comp_size'] ?? 0);
            if ($size < 0 || $compressed < 0 || $size > $maxFileBytes) {
                throw new InvalidArgumentException('The ZIP contains a file exceeding the configured per-file limit.');
            }
            $totalBytes += $size;
            if ($totalBytes > $maxTotalBytes) throw new InvalidArgumentException('The ZIP exceeds the configured expanded-size limit.');
            if ($size > 1024 * 1024 && $compressed > 0 && $size / $compressed > $maxCompressionRatio) {
                throw new InvalidArgumentException('The ZIP exceeds the allowed compression ratio.');
            }

            if ($directory) continue;
            $segments = explode('/', trim($name, '/'));
            if (in_array('__MACOSX', $segments, true) || basename($name) === '.DS_Store' || basename($name) === 'Thumbs.db') {
                continue;
            }
            $extension = strtolower(pathinfo($name, PATHINFO_EXTENSION));
            $blocked = in_array($extension, $blockedExtensions, true)
                || in_array(strtolower(basename($name)), ['.htaccess', '.user.ini', 'web.config'], true);
            if ($blocked) {
                $warnings[] = ['path' => $name, 'reason' => 'Executable or server-side file type skipped.'];
                continue;
            }
            $entries[$name] = ['index' => $i, 'size' => $size, 'extension' => $extension];
        }

        if ($extract && !is_dir($stagingDirectory) && !mkdir($stagingDirectory, 0750, true) && !is_dir($stagingDirectory)) {
            throw new RuntimeException('Unable to create the private package staging directory.');
        }

        $manifestName = null;
        if (isset($entries['manifest.json'])) $manifestName = 'manifest.json';
        else {
            $candidates = array_values(array_filter(array_keys($entries), static fn($n) => preg_match('~^[^/]+/manifest\.json$~i', $n) === 1));
            if (count($candidates) === 1) $manifestName = $candidates[0];
        }
        $rootPrefix = $manifestName !== null ? substr($manifestName, 0, -strlen('manifest.json')) : '';
        $manifest = null;
        if ($manifestName !== null) {
            $raw = $zip->getFromIndex($entries[$manifestName]['index']);
            $decoded = is_string($raw) ? json_decode($raw, true) : null;
            if (is_array($decoded)) $manifest = $decoded;
            else $warnings[] = ['path' => $manifestName, 'reason' => 'Manifest JSON is invalid; natural path ordering used.'];
        } else {
            $wrapperCandidates = [];
            foreach (array_keys($entries) as $entryName) {
                if (preg_match('~^([^/]+)/modules/[^/]+/module\.json$~i', $entryName, $wrapper)) {
                    $wrapperCandidates[$wrapper[1]] = true;
                }
            }
            if (count($wrapperCandidates) === 1) $rootPrefix = (string) array_key_first($wrapperCandidates) . '/';
        }

        $moduleFiles = [];
        foreach (array_keys($entries) as $name) {
            $relative = $rootPrefix !== '' && str_starts_with($name, $rootPrefix) ? substr($name, strlen($rootPrefix)) : $name;
            if (preg_match('~^modules/([^/]+)/module\.json$~i', $relative, $m)) $moduleFiles[$m[1]] = $name;
        }
        $moduleKeys = array_keys($moduleFiles);
        usort($moduleKeys, 'foundev_natural_compare');
        $moduleMetadata = [];
        foreach ($moduleKeys as $moduleKey) {
            $raw = $zip->getFromIndex($entries[$moduleFiles[$moduleKey]]['index']);
            $meta = is_string($raw) ? json_decode($raw, true) : null;
            $moduleMetadata[$moduleKey] = is_array($meta) ? $meta : [];
        }

        $sortOrder = 0;
        $indexed = [];
        $fileCount = 0;
        $questionCount = 0;
        foreach (array_keys($entries) as $name) {
            $relative = $rootPrefix !== '' && str_starts_with($name, $rootPrefix) ? substr($name, strlen($rootPrefix)) : $name;
            if ($relative === '') continue;
            $segments = explode('/', $relative);
            $moduleKey = null;
            if (count($segments) >= 3 && strtolower($segments[0]) === 'modules') $moduleKey = $segments[1];
            $moduleTitle = $moduleKey !== null
                ? (string) ($moduleMetadata[$moduleKey]['title'] ?? foundev_label_from_path($moduleKey))
                : null;
            $base = basename($relative);
            $isAnswerKey = preg_match('/(?:^|[-_.])(answer(?:s)?[-_.]?key|correct[-_.]?answers?|answers?|solutions?|grading[-_.]?key)(?:[-_.]|$)/i', pathinfo($base, PATHINFO_FILENAME)) === 1;
            $isModuleMetadata = preg_match('/^module\.json$/i', $base) === 1;
            $isManifest = preg_match('/^manifest\.json$/i', $base) === 1;
            $extension = $entries[$name]['extension'];
            $kind = 'file';
            if (preg_match('~^modules/[^/]+/lessons/~i', $relative)) $kind = 'lesson';
            elseif (preg_match('~^modules/[^/]+/exercises/~i', $relative)) $kind = 'assignment';
            elseif (preg_match('/^assessment\.json$/i', $base)) $kind = 'assessment';

            $title = foundev_label_from_path($relative);
            $estimatedMinutes = null;
            if ($extension === 'md') {
                $raw = $zip->getFromIndex($entries[$name]['index']);
                if (is_string($raw)) {
                    if (preg_match('/^#\s+(.+)$/m', $raw, $heading)) $title = trim($heading[1]);
                    $wordCount = str_word_count(strip_tags($raw));
                    $estimatedMinutes = $wordCount > 0 ? max(1, (int) ceil($wordCount / 200)) : null;
                }
            } elseif ($extension === 'json') {
                $raw = $zip->getFromIndex($entries[$name]['index']);
                $json = is_string($raw) ? json_decode($raw, true) : null;
                if (is_array($json) && is_string($json['title'] ?? null) && $json['title'] !== '') $title = $json['title'];
                if (is_array($json) && preg_match('/^assessment\.json$/i', $base) && is_array($json['questions'] ?? null)) {
                    $questionCount += count($json['questions']);
                }
            }

            $extensionMime = [
                'md' => 'text/markdown; charset=utf-8', 'txt' => 'text/plain; charset=utf-8',
                'json' => 'application/json; charset=utf-8', 'html' => 'text/html; charset=utf-8',
                'htm' => 'text/html; charset=utf-8', 'csv' => 'text/csv; charset=utf-8',
                'yaml' => 'text/yaml; charset=utf-8', 'yml' => 'text/yaml; charset=utf-8',
                'pdf' => 'application/pdf', 'png' => 'image/png', 'jpg' => 'image/jpeg',
                'jpeg' => 'image/jpeg', 'gif' => 'image/gif', 'webp' => 'image/webp',
                'svg' => 'image/svg+xml', 'mp4' => 'video/mp4', 'webm' => 'video/webm',
                'mp3' => 'audio/mpeg', 'wav' => 'audio/wav', 'ipynb' => 'application/x-ipynb+json',
                'zip' => 'application/zip', 'py' => 'text/plain; charset=utf-8',
                'js' => 'text/plain; charset=utf-8', 'css' => 'text/plain; charset=utf-8',
            ];
            $contentType = $extensionMime[$extension] ?? 'application/octet-stream';
            $protected = $isAnswerKey;

            if ($extract) {
                $target = $stagingDirectory . DIRECTORY_SEPARATOR . 'files' . DIRECTORY_SEPARATOR
                    . str_replace('/', DIRECTORY_SEPARATOR, $relative);
                $parent = dirname($target);
                if (!is_dir($parent) && !mkdir($parent, 0750, true) && !is_dir($parent)) {
                    throw new RuntimeException('Unable to create a package content directory.');
                }
                $bytes = $zip->getFromIndex($entries[$name]['index']);
                if (!is_string($bytes) || file_put_contents($target, $bytes, LOCK_EX) === false) {
                    throw new RuntimeException('Unable to safely extract package file: ' . $relative);
                }
                @chmod($target, 0640);
            }
            $fileCount++;
            $sortOrder++;
            $indexed[] = [
                'stable_key' => $relative, 'module_key' => $moduleKey,
                'module_title' => $moduleTitle, 'relative_path' => $relative,
                'display_title' => function_exists('mb_substr') ? mb_substr($title, 0, 255) : substr($title, 0, 255), 'item_kind' => $kind,
                'content_type' => $contentType, 'sort_order' => $sortOrder,
                'estimated_minutes' => $estimatedMinutes,
                'is_protected' => $protected ? 1 : 0,
                'is_available' => 1,
                'is_metadata' => ($isModuleMetadata || $isManifest) ? 1 : 0,
            ];
        }

        // Module order follows the manifest where available; each module then
        // presents lessons, assignments, and assessments in that fixed sequence.
        $manifestOrder = [];
        $manifestModuleOrder = [];
        if (is_array($manifest['included_files'] ?? null)) {
            foreach ($manifest['included_files'] as $position => $manifestPath) {
                if (!is_string($manifestPath)) continue;
                $manifestPath = ltrim(str_replace('\\', '/', $manifestPath), '/');
                if ($manifestPath !== '' && !str_contains($manifestPath, '../')) {
                    $manifestOrder[$manifestPath] = $position;
                    if (preg_match('~^modules/([^/]+)/~', $manifestPath, $moduleMatch)) {
                        $manifestModuleOrder[$moduleMatch[1]] ??= $position;
                    }
                }
            }
        }
        usort($indexed, static function (array $a, array $b) use ($moduleMetadata, $manifestOrder, $manifestModuleOrder): int {
            $aPath = (string) $a['relative_path'];
            $bPath = (string) $b['relative_path'];
            $aModule = (string) ($a['module_key'] ?? '');
            $bModule = (string) ($b['module_key'] ?? '');
            $aModulePosition = $manifestModuleOrder[$aModule] ?? null;
            $bModulePosition = $manifestModuleOrder[$bModule] ?? null;
            if ($aModulePosition !== null || $bModulePosition !== null) {
                if ($aModulePosition === null) return 1;
                if ($bModulePosition === null) return -1;
                if ($aModulePosition !== $bModulePosition) return $aModulePosition <=> $bModulePosition;
            } else {
                $moduleOrder = foundev_natural_compare($aModule, $bModule);
                if ($moduleOrder !== 0) return $moduleOrder;
            }
            $kindOrder = ['lesson' => 0, 'assignment' => 1, 'assessment' => 2];
            $aKindOrder = $kindOrder[$a['item_kind'] ?? ''] ?? 3;
            $bKindOrder = $kindOrder[$b['item_kind'] ?? ''] ?? 3;
            if ($aKindOrder !== $bKindOrder) return $aKindOrder <=> $bKindOrder;
            $aManifestPosition = $manifestOrder[$aPath] ?? null;
            $bManifestPosition = $manifestOrder[$bPath] ?? null;
            if ($aManifestPosition !== null || $bManifestPosition !== null) {
                if ($aManifestPosition === null) return 1;
                if ($bManifestPosition === null) return -1;
                if ($aManifestPosition !== $bManifestPosition) return $aManifestPosition <=> $bManifestPosition;
            }
            $ids = $moduleMetadata[$a['module_key'] ?? '']['lesson_ids'] ?? [];
            if (($a['item_kind'] ?? '') === 'lesson' && ($b['item_kind'] ?? '') === 'lesson' && is_array($ids)) {
                $aId = pathinfo($a['relative_path'], PATHINFO_FILENAME);
                $bId = pathinfo($b['relative_path'], PATHINFO_FILENAME);
                $ai = array_search($aId, $ids, true); $bi = array_search($bId, $ids, true);
                if ($ai !== false && $bi !== false && $ai !== $bi) return $ai <=> $bi;
            }
            return foundev_natural_compare($a['relative_path'], $b['relative_path']);
        });
        foreach ($indexed as $index => &$item) $item['sort_order'] = $index + 1;
        unset($item);

        $moduleList = [];
        foreach ($moduleKeys as $position => $moduleKey) {
            $moduleList[] = [
                'key' => $moduleKey,
                'title' => (string) ($moduleMetadata[$moduleKey]['title'] ?? foundev_label_from_path($moduleKey)),
                'position' => $position + 1,
                'items' => array_values(array_filter($indexed, static fn($row) => $row['module_key'] === $moduleKey && in_array($row['item_kind'], ['lesson','assignment','assessment'], true))),
            ];
        }

        return [
            'items' => $indexed,
            'modules' => $moduleList,
            'manifest' => $manifest,
            'warnings' => $warnings,
            'file_count' => $fileCount,
            'module_count' => count($moduleList),
            'lesson_count' => count(array_filter($indexed, static fn($row) => $row['item_kind'] === 'lesson')),
            'assessment_count' => count(array_filter($indexed, static fn($row) => $row['item_kind'] === 'assessment')),
            'question_count' => $questionCount,
            'sha256' => hash_file('sha256', $zipPath),
            'uncompressed_bytes' => $totalBytes,
        ];
    } finally {
        $zip->close();
    }
}

function foundev_store_package_index(PDO $pdo, int $packageId, array $index): void
{
    $stmt = $pdo->prepare(
        'INSERT INTO learning_package_items
            (package_id, stable_key, module_key, module_title, relative_path,
             display_title, item_kind, content_type, sort_order, estimated_minutes, is_protected, is_available)
         VALUES
            (:package_id, :stable_key, :module_key, :module_title, :relative_path,
             :display_title, :item_kind, :content_type, :sort_order, :estimated_minutes, :is_protected, :is_available)'
    );
    foreach ($index['items'] as $item) {
        $stmt->execute([
            'package_id' => $packageId, 'stable_key' => $item['stable_key'],
            'module_key' => $item['module_key'], 'module_title' => $item['module_title'],
            'relative_path' => $item['relative_path'], 'display_title' => $item['display_title'],
            'item_kind' => $item['item_kind'], 'content_type' => $item['content_type'],
            'sort_order' => $item['sort_order'], 'estimated_minutes' => $item['estimated_minutes'],
            'is_protected' => $item['is_protected'],
            'is_available' => $item['is_available'],
        ]);
    }
}
