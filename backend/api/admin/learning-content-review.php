
<?php


/*
|--------------------------------------------------------------------------
| Foundev — Learning Content Review API
|--------------------------------------------------------------------------
| File: backend/api/admin/learning-content-review.php
|
| GET:
|   ?project_id=123
|   ?project_id=123&package_id=456
|
| Reads curriculum files directly from the private ZIP.
| Admin-only endpoint: includes answer keys and explanations.
| Never approves or publishes a package automatically.
|--------------------------------------------------------------------------
*/

ini_set('display_errors', '0');
ini_set('display_startup_errors', '0');
ini_set('log_errors', '1');
error_reporting(E_ALL);

require_once __DIR__ . '/project-catalogue-helper.php';
require_once __DIR__ . '/../../lib/learning-package.php';

/*
|--------------------------------------------------------------------------
| Response helpers
|--------------------------------------------------------------------------
*/

function lcr_reply(int $status, array $body): void
{
    catalogue_response($body, $status);
}

function lcr_error(string $message, int $status = 422): void
{
    lcr_reply($status, [
        'success' => false,
        'message' => $message,
    ]);
}

/*
|--------------------------------------------------------------------------
| Private storage path
|--------------------------------------------------------------------------
*/

function lcr_zip_path(string $relativePath): string
{
    if (str_starts_with($relativePath, 'private://')) {
        $path = foundev_package_path($relativePath);
        if (!is_file($path)) {
            throw new RuntimeException('The stored ZIP file is missing.');
        }
        return $path;
    }

    // Legacy uploads are supported while existing packages are migrated.
    $prefix = 'storage/learning-content-packages/';
    $normalized = str_replace('\\', '/', $relativePath);

    if (
        !str_starts_with($normalized, $prefix)
        || str_contains($normalized, '..')
        || str_contains($normalized, "\0")
    ) {
        throw new RuntimeException('Invalid package storage path.');
    }

    $filename = substr($normalized, strlen($prefix));

    if (!preg_match('/^[a-f0-9]{48}\.zip$/i', $filename)) {
    throw new RuntimeException('Invalid package filename.');
}

    $path = dirname(__DIR__, 3)
        . DIRECTORY_SEPARATOR . 'storage'
        . DIRECTORY_SEPARATOR . 'learning-content-packages'
        . DIRECTORY_SEPARATOR . $filename;

    $realDirectory = realpath(dirname($path));

    if ($realDirectory === false || !is_file($path)) {
        throw new RuntimeException('The stored ZIP file is missing.');
    }

    return $path;
}

/*
|--------------------------------------------------------------------------
| ZIP reader
|--------------------------------------------------------------------------
*/


/** Minimal bounded ZIP reader used only when PHP ext-zip is unavailable. */
final class LCRZipFallback
{
    private $handle;
    private int $fileSize;
    private array $entries = [];

    public function __construct(string $path)
    {
        $size = filesize($path);
        if ($size === false || $size < 22 || $size > 200 * 1024 * 1024) throw new RuntimeException('The ZIP archive size is not supported.');
        $this->fileSize = $size;
        $this->handle = fopen($path, 'rb');
        if (!is_resource($this->handle)) throw new RuntimeException('The ZIP archive could not be opened.');
        $tailLength = min($size, 65_557);
        fseek($this->handle, $size - $tailLength);
        $tail = $this->readExact($tailLength);
        $eocd = strrpos($tail, "PK\x05\x06");
        while ($eocd !== false) {
            if ($eocd + 22 <= strlen($tail)) {
                $end = unpack('vdisk/vstart/vdiskEntries/ventries/VcentralSize/VcentralOffset/vcommentLength', substr($tail, $eocd + 4, 18));
                if ($end && $eocd + 22 + $end['commentLength'] === strlen($tail)) break;
            }
            $eocd = strrpos(substr($tail, 0, (int) $eocd), "PK\x05\x06");
        }
        if ($eocd === false || !$end || $end['disk'] !== 0 || $end['start'] !== 0 || $end['diskEntries'] !== $end['entries'] || $end['entries'] > 5000 || $end['centralOffset'] === 0xffffffff || $end['centralSize'] === 0xffffffff) {
            throw new RuntimeException('The ZIP directory is invalid or not supported.');
        }
        $centralOffset = (int) $end['centralOffset'];
        $eocdOffset = $size - $tailLength + $eocd;
        if ($centralOffset < 0 || $centralOffset + $end['centralSize'] > $eocdOffset) throw new RuntimeException('The ZIP directory bounds are invalid.');
        fseek($this->handle, $centralOffset);
        for ($i = 0; $i < $end['entries']; $i++) {
            $header = $this->readExact(46);
            if (substr($header, 0, 4) !== "PK\x01\x02") throw new RuntimeException('The ZIP directory entry is invalid.');
            $meta = unpack('vmade/vneed/vflags/vmethod/vtime/vdate/Vcrc/Vcompressed/Vsize/vnameLength/vextraLength/vcommentLength/vdisk/vinternal/Vexternal/VlocalOffset', substr($header, 4));
            if (!$meta || $meta['disk'] !== 0 || $meta['compressed'] === 0xffffffff || $meta['size'] === 0xffffffff || $meta['localOffset'] === 0xffffffff || ($meta['flags'] & 1) || !in_array($meta['method'], [0, 8], true)) throw new RuntimeException('The ZIP uses an unsupported or encrypted entry.');
            $name = $this->readExact($meta['nameLength']);
            $this->readExact($meta['extraLength'] + $meta['commentLength']);
            $this->entries[] = ['name' => $name, 'size' => $meta['size'], 'compressed' => $meta['compressed'], 'method' => $meta['method'], 'crc' => $meta['crc'], 'offset' => $meta['localOffset']];
        }
    }

    private function readExact(int $length): string
    {
        $data = $length > 0 ? fread($this->handle, $length) : '';
        if (!is_string($data) || strlen($data) !== $length) throw new RuntimeException('The ZIP archive ended unexpectedly.');
        return $data;
    }

    public function getNumberOfFiles(): int { return count($this->entries); }
    public function statIndex(int $index): array|false { return $this->entries[$index] ?? false; }

    public function getFromIndex(int $index): string|false
    {
        $entry = $this->entries[$index] ?? null;
        if (!$entry || $entry['size'] > 5_242_880 || $entry['compressed'] > $this->fileSize) return false;
        fseek($this->handle, $entry['offset']);
        $local = $this->readExact(30);
        if (substr($local, 0, 4) !== "PK\x03\x04") return false;
        $parts = unpack('vneed/vflags/vmethod/vtime/vdate/Vcrc/Vcompressed/Vsize/vnameLength/vextraLength', substr($local, 4));
        if (!$parts || $parts['method'] !== $entry['method'] || ($parts['flags'] & 1)) return false;
        $localName = $this->readExact($parts['nameLength']);
        if ($localName !== $entry['name']) return false;
        $this->readExact($parts['extraLength']);
        $compressed = $this->readExact($entry['compressed']);
        if ($entry['method'] === 0) $content = $compressed;
        else $content = @gzinflate($compressed, 5_242_880);
        if (!is_string($content) || strlen($content) !== $entry['size'] || sprintf('%u', crc32($content)) !== sprintf('%u', $entry['crc'])) return false;
        return $content;
    }

    public function close(): void { if (is_resource($this->handle)) fclose($this->handle); }
    public function __destruct() { $this->close(); }
}

final class LCRPackageReader
{
    private ZipArchive|LCRZipFallback|null $zip = null;
    private array $entries = [];
    private array $entrySizes = [];
    private int $totalReadBytes = 0;
    private string $rootPrefix = '';
    private bool $closed = false;

    private const MAX_ENTRY_BYTES = 5_242_880;
    private const MAX_TOTAL_BYTES = 52_428_800;
    private const MAX_ENTRIES = 5000;

    public function __construct(string $path)
    {
        if (class_exists(ZipArchive::class)) {
            $this->zip = new ZipArchive();
            if ($this->zip->open($path, ZipArchive::CHECKCONS) !== true) {
                throw new RuntimeException('The stored ZIP is invalid or unreadable.');
            }
            if ($this->zip->numFiles > self::MAX_ENTRIES) {
                $this->close();
                throw new RuntimeException('The ZIP contains too many entries.');
            }
            for ($i = 0; $i < $this->zip->numFiles; $i++) {
                $stat = $this->zip->statIndex($i);
                if (!is_array($stat) || !isset($stat['name'])) continue;
                $this->registerEntry((string) $stat['name'], $i, (int) ($stat['size'] ?? 0));
            }
        } else {
            $this->zip = new LCRZipFallback($path);
            if ($this->zip->getNumberOfFiles() > self::MAX_ENTRIES) throw new RuntimeException('The ZIP contains too many entries.');
            for ($i = 0; $i < $this->zip->getNumberOfFiles(); $i++) {
                $stat = $this->zip->statIndex($i);
                if (!is_array($stat) || !isset($stat['name'])) continue;
                $this->registerEntry((string) $stat['name'], $i, (int) ($stat['size'] ?? 0));
            }
        }

        // Prefer a manifest at the actual ZIP root.
        if (isset($this->entries['manifest.json'])) {
            $this->rootPrefix = '';
            return;
        }

        // Otherwise support a single wrapper directory:
        // package-name/manifest.json
        $candidates = [];
        foreach (array_keys($this->entries) as $name) {
            if (preg_match('~^([^/]+)/manifest\.json$~i', $name, $matches)) {
                $candidates[] = $matches[1] . '/';
            }
        }
        $candidates = array_values(array_unique($candidates));
        if (count($candidates) === 1) $this->rootPrefix = $candidates[0];
    }

    private function registerEntry(string $rawName, mixed $reference, int $size): void
    {
            $name = str_replace('\\', '/', $rawName);
            $name = preg_replace('~/+~', '/', $name);

            // Normalize common ZIP path variations such as ./manifest.json.
            while (str_starts_with($name, './')) {
                $name = substr($name, 2);
            }

            if (
                $name === ''
                || str_starts_with($name, '/')
                || preg_match('/^[A-Za-z]:\//', $name) === 1
                || preg_match('~(^|/)\.\.(/|$)~', $name) === 1
                || str_contains($name, "\0")
            ) {
                $this->close();
                throw new RuntimeException(
                    'The ZIP contains an unsafe file path.'
                );
            }

            if (isset($this->entries[$name])) {
                $this->close();
                throw new RuntimeException(
                    'The ZIP contains duplicate paths.'
                );
            }

            $this->entries[$name] = $reference;
            $this->entrySizes[$name] = $size;
    }

    public function close(): void
    {
        if (!$this->closed) {
            $this->zip->close();
            $this->zip = null;
            $this->closed = true;
        }
    }

    public function __destruct()
    {
        $this->close();
    }

    private function normalizeRequestedPath(string $name): string
    {
        $name = str_replace('\\', '/', $name);
        $name = preg_replace('~/+~', '/', $name);

        while (str_starts_with($name, './')) {
            $name = substr($name, 2);
        }

        return $this->rootPrefix . ltrim($name, '/');
    }

    public function names(): array
    {
        $result = [];

        foreach (array_keys($this->entries) as $name) {
            if (
                $this->rootPrefix !== ''
                && !str_starts_with($name, $this->rootPrefix)
            ) {
                continue;
            }

            $relative = substr($name, strlen($this->rootPrefix));

            if ($relative !== '') {
                $result[] = $relative;
            }
        }

        return $result;
    }

    public function exists(string $name): bool
    {
        return isset(
            $this->entries[$this->normalizeRequestedPath($name)]
        );
    }

    public function read(
        string $name,
        int $maxBytes = self::MAX_ENTRY_BYTES
    ): string {
        $normalized = $this->normalizeRequestedPath($name);

        if (!isset($this->entries[$normalized])) {
            throw new UnexpectedValueException(
                "Missing package file: {$name}"
            );
        }

        $reference = $this->entries[$normalized];
        $size = (int) ($this->entrySizes[$normalized] ?? 0);

        if ($size < 0 || $size > $maxBytes) {
            throw new UnexpectedValueException(
                "Package file exceeds the permitted size: {$name}"
            );
        }

        $this->totalReadBytes += $size;

        if ($this->totalReadBytes > self::MAX_TOTAL_BYTES) {
            throw new UnexpectedValueException(
                'The total curriculum content exceeds the review limit.'
            );
        }

        $content = $this->zip instanceof ZipArchive
            ? $this->zip->getFromIndex((int) $reference)
            : $this->zip->getFromIndex((int) $reference);

        if (!is_string($content)) {
            throw new UnexpectedValueException(
                "Unable to read package file: {$name}"
            );
        }

        return $content;
    }

    public function readJson(string $name): array
    {
        try {
            $data = json_decode(
                $this->read($name),
                true,
                128,
                JSON_THROW_ON_ERROR
            );
        } catch (JsonException $e) {
            throw new UnexpectedValueException(
                "Invalid JSON in {$name}: " . $e->getMessage()
            );
        }

        if (!is_array($data)) {
            throw new UnexpectedValueException(
                "JSON root must be an object or array: {$name}"
            );
        }

        return $data;
    }

    public function readOptionalText(string $name): ?string
    {
        return $this->exists($name) ? $this->read($name) : null;
    }

    public function getRootPrefix(): string
    {
        return $this->rootPrefix;
    }
}


/*
|--------------------------------------------------------------------------
| Curriculum helpers
|--------------------------------------------------------------------------
*/

function lcr_string(mixed $value): string
{
    return is_string($value) || is_numeric($value)
        ? trim((string) $value)
        : '';
}

function lcr_json_file(
    LCRPackageReader $reader,
    string $path,
    array &$errors
): ?array {
    if (!$reader->exists($path)) {
        $errors[] = "Missing required file: {$path}";
        return null;
    }

    try {
        return $reader->readJson($path);
    } catch (Throwable $e) {
        $errors[] = $e->getMessage();
        return null;
    }
}

function lcr_find_answer(
    array $answerMap,
    string $questionId
): ?array {
    if (isset($answerMap[$questionId]) && is_array($answerMap[$questionId])) {
        return $answerMap[$questionId];
    }

    foreach ($answerMap as $answer) {
        if (
            is_array($answer)
            && (string) ($answer['question_id'] ?? '') === $questionId
        ) {
            return $answer;
        }
    }

    return null;
}

/*
|--------------------------------------------------------------------------
| Build curriculum from actual package files
|--------------------------------------------------------------------------
*/

function lcr_build_curriculum(
    LCRPackageReader $reader,
    array $manifest
): array {
    $errors = [];
    $warnings = [];
    $modules = [];
    $allAssessments = [];
    $answerMap = [];
    $includedFiles = [];

    $manifestFiles = $manifest['included_files'] ?? [];

    if (!is_array($manifestFiles)) {
        $errors[] = 'manifest.json included_files must be an array.';
        $manifestFiles = [];
    }

    $actualFiles = $reader->names();

    foreach ($manifestFiles as $declaredFile) {
        if (!is_string($declaredFile) || $declaredFile === '') {
            $errors[] = 'manifest.json contains an invalid file entry.';
            continue;
        }

        $declaredFile = str_replace('\\', '/', $declaredFile);

        if (!$reader->exists($declaredFile)) {
            $errors[] = "Manifest references a missing file: {$declaredFile}";
        } else {
            $includedFiles[] = $declaredFile;
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Read module metadata, lessons, assessments and answer keys
    |--------------------------------------------------------------------------
    */

    $modulePaths = [];

    foreach ($actualFiles as $file) {
        if (preg_match('~^modules/[^/]+/module\.json$~', $file)) {
            $modulePaths[] = $file;
        }
    }

    sort($modulePaths, SORT_NATURAL);

    if (!$modulePaths) {
        $errors[] = 'No modules/*/module.json files were found.';
    }

    foreach ($modulePaths as $modulePath) {
        $moduleMeta = lcr_json_file($reader, $modulePath, $errors);

        if ($moduleMeta === null) {
            continue;
        }

        $moduleDirectory = dirname($modulePath);
        $moduleId = lcr_string($moduleMeta['module_id'] ?? basename($moduleDirectory));
        $moduleTitle = lcr_string($moduleMeta['title'] ?? '');

        if ($moduleTitle === '') {
            $errors[] = "Module metadata has no title: {$modulePath}";
            $moduleTitle = $moduleId ?: 'Untitled module';
        }

        $module = [
            'module_id' => $moduleId,
            'title' => $moduleTitle,
            'description' => lcr_string($moduleMeta['description'] ?? ''),
            'learning_objectives' => $moduleMeta['learning_objectives'] ?? [],
            'prerequisites' => $moduleMeta['prerequisites'] ?? [],
            'lesson_ids' => $moduleMeta['lesson_ids'] ?? [],
            'estimated_duration' => lcr_string($moduleMeta['estimated_duration'] ?? ''),
            'concepts_covered' => $moduleMeta['concepts_covered'] ?? [],
            'practical_outcomes' => $moduleMeta['practical_outcomes'] ?? [],
            'completion_criteria' => $moduleMeta['completion_criteria'] ?? [],
            'lessons' => [],
            'assessment' => null,
            'questions' => [],
            'answer_key' => [],
            'exercises' => [],
        ];

        /*
        | Lessons are separate Markdown files.
        */

        $lessonPaths = [];

        foreach ($actualFiles as $file) {
            if (
                str_starts_with($file, $moduleDirectory . '/lessons/')
                && preg_match('~\.md$~i', $file)
            ) {
                $lessonPaths[] = $file;
            }
        }

        sort($lessonPaths, SORT_NATURAL);

        foreach ($lessonPaths as $lessonPath) {
            try {
                $markdown = $reader->read($lessonPath);
            } catch (Throwable $e) {
                $errors[] = $e->getMessage();
                continue;
            }

            $lessonId = pathinfo($lessonPath, PATHINFO_FILENAME);
            $lessonTitle = $lessonId;

            if (preg_match('/^#\s+(.+)$/m', $markdown, $matches)) {
                $lessonTitle = trim($matches[1]);
            }

            $module['lessons'][] = [
                'lesson_id' => $lessonId,
                'title' => $lessonTitle,
                'description' => '',
                'content' => $markdown,
                'content_format' => 'markdown',
                'file_path' => $lessonPath,
            ];
        }

        /*
        | Exercises are also Markdown files.
        */

        foreach ($actualFiles as $file) {
            if (
                str_starts_with($file, $moduleDirectory . '/exercises/')
                && preg_match('~\.md$~i', $file)
            ) {
                try {
                    $module['exercises'][] = [
                        'file_path' => $file,
                        'content' => $reader->read($file),
                        'content_format' => 'markdown',
                    ];
                } catch (Throwable $e) {
                    $errors[] = $e->getMessage();
                }
            }
        }

        /*
        | Assessment questions.
        */

        $assessmentPath = $moduleDirectory . '/assessment.json';

        if ($reader->exists($assessmentPath)) {
            $assessment = lcr_json_file($reader, $assessmentPath, $errors);

            if ($assessment !== null) {
                $questions = $assessment['questions'] ?? [];

                if (!is_array($questions)) {
                    $errors[] = "Assessment questions must be an array: {$assessmentPath}";
                    $questions = [];
                }

                $module['assessment'] = [
                    'title' => $moduleTitle . ' assessment',
                    'file_path' => $assessmentPath,
                    'questions' => $questions,
                ];

                foreach ($questions as $question) {
                    if (!is_array($question)) {
                        $errors[] = "Invalid question entry in {$assessmentPath}";
                        continue;
                    }

                    $question['_module_id'] = $moduleId;
                    $question['_module_title'] = $moduleTitle;
                    $allAssessments[] = $question;
                    $module['questions'][] = $question;
                }
            }
        } else {
            $warnings[] = "No assessment file found for {$moduleId}.";
        }

        /*
        | Answer key. This data is returned only from this authenticated
        | admin endpoint. It must never be exposed by public APIs.
        */

        $answerPath = $moduleDirectory . '/answer-key.json';

        if ($reader->exists($answerPath)) {
            $answers = lcr_json_file($reader, $answerPath, $errors);

            if ($answers !== null) {
                // Support either a JSON array or an object containing answers.
                $answerRows = $answers['answers'] ?? $answers;

                if (is_array($answerRows)) {
                    foreach ($answerRows as $answer) {
                        if (!is_array($answer)) {
                            continue;
                        }

                        $questionId = lcr_string($answer['question_id'] ?? '');

                        if ($questionId !== '') {
                            $answerMap[$questionId] = $answer;
                            $module['answer_key'][] = $answer;
                        }
                    }
                }
            }
        } else {
            $warnings[] = "No answer-key.json found for {$moduleId}.";
        }

        $modules[] = $module;
    }

    /*
    |--------------------------------------------------------------------------
    | Attach matching answer keys to the admin assessment response
    |--------------------------------------------------------------------------
    */

    foreach ($modules as &$module) {
        foreach ($module['questions'] as &$question) {
            $questionId = lcr_string($question['question_id'] ?? '');
            $answer = lcr_find_answer($answerMap, $questionId);

            if ($answer !== null) {
                $question['answer_key'] = $answer;
                $question['correct_option_id'] =
                    $answer['correct_option_id'] ?? null;
                $question['explanation_correct'] =
                    $answer['explanation_correct'] ?? null;
                $question['explanation_wrong'] =
                    $answer['explanation_wrong'] ?? [];
            } else {
                $question['answer_key'] = null;
                $warnings[] = "No answer key found for question {$questionId}.";
            }
        }
        unset($question);

        if (is_array($module['assessment'])) {
            $module['assessment']['questions'] = $module['questions'];
        }
    }
    unset($module);

    /*
    |--------------------------------------------------------------------------
    | Standalone assessments, documentation and project files
    |--------------------------------------------------------------------------
    */

    $standaloneAssessments = [];

    if ($reader->exists('assessments.json')) {
        $standalone = lcr_json_file($reader, 'assessments.json', $errors);

        if ($standalone !== null) {
            $standaloneAssessments = $standalone['assessments'] ?? $standalone;

            if (!is_array($standaloneAssessments)) {
                $errors[] = 'assessments.json must contain an array.';
                $standaloneAssessments = [];
            }
        }
    }

    $documentationPaths = [
        'README.md',
        'PROJECT_SUMMARY.md',
        'architecture.md',
        'glossary.md',
        'prerequisites.md',
        'setup-guide.md',
        'ALL_ASSESSMENT_ANSWERS.md',
        'final-project/requirements.md',
        'final-project/solution-guide.md',
    ];

    $documentation = [];

    foreach ($documentationPaths as $path) {
        if (!$reader->exists($path)) {
            $warnings[] = "Optional documentation file missing: {$path}";
            continue;
        }

        try {
            $documentation[$path] = $reader->read($path);
        } catch (Throwable $e) {
            $errors[] = $e->getMessage();
        }
    }

    $projectJson = null;

    if ($reader->exists('project.json')) {
        $projectJson = lcr_json_file($reader, 'project.json', $errors);
    }

    $references = null;

    if ($reader->exists('references.json')) {
        $references = lcr_json_file($reader, 'references.json', $errors);
    }

    $evaluationRubric = null;

    if ($reader->exists('final-project/evaluation-rubric.json')) {
        $evaluationRubric = lcr_json_file(
            $reader,
            'final-project/evaluation-rubric.json',
            $errors
        );
    }

    /*
    |--------------------------------------------------------------------------
    | Counts and validation
    |--------------------------------------------------------------------------
    */

    $lessonCount = 0;
    $questionCount = count($allAssessments);

    foreach ($modules as $module) {
        $lessonCount += count($module['lessons']);
    }

    $declaredModuleCount = (int) ($manifest['module_count'] ?? -1);
    $declaredLessonCount = (int) ($manifest['lesson_count'] ?? -1);
    $declaredQuestionCount = (int) (
        $manifest['assessment_question_count'] ?? -1
    );

    if ($declaredModuleCount >= 0 && $declaredModuleCount !== count($modules)) {
        $errors[] = sprintf(
            'Manifest module_count is %d, but %d module files were read.',
            $declaredModuleCount,
            count($modules)
        );
    }

    if ($declaredLessonCount >= 0 && $declaredLessonCount !== $lessonCount) {
        $errors[] = sprintf(
            'Manifest lesson_count is %d, but %d lesson files were read.',
            $declaredLessonCount,
            $lessonCount
        );
    }

    if ($declaredQuestionCount >= 0 && $declaredQuestionCount !== $questionCount) {
        $errors[] = sprintf(
            'Manifest assessment_question_count is %d, but %d questions were read.',
            $declaredQuestionCount,
            $questionCount
        );
    }

    $answerCount = count($answerMap);

    $validation = [
        'validation_passed' => count($errors) === 0,
        'errors' => array_values(array_unique($errors)),
        'warnings' => array_values(array_unique($warnings)),
        'module_count' => count($modules),
        'lesson_count' => $lessonCount,
        'assessment_count' => count($allAssessments) + count($standaloneAssessments),
        'assessment_question_count' => $questionCount,
        'answer_key_count' => $answerCount,
        'declared_counts' => [
            'modules' => $declaredModuleCount,
            'lessons' => $declaredLessonCount,
            'assessment_questions' => $declaredQuestionCount,
        ],
        'actual_counts' => [
            'modules' => count($modules),
            'lessons' => $lessonCount,
            'assessment_questions' => $questionCount,
            'answer_keys' => $answerCount,
        ],
        'validated_at' => date('c'),
    ];

    return [
        'manifest' => $manifest,
        'modules' => $modules,
        'assessments' => $standaloneAssessments,
        'assessment_questions' => $allAssessments,
        'documentation' => $documentation,
        'project_files' => $actualFiles,
        'project_json' => $projectJson,
        'references' => $references,
        'evaluation_rubric' => $evaluationRubric,
        'validation' => $validation,
    ];
}

/*
|--------------------------------------------------------------------------
| Main request
|--------------------------------------------------------------------------
*/

try {
    if (strtoupper($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') {
        header('Allow: GET');
        lcr_error('Method not allowed.', 405);
    }

    if (!isset($pdo) || !($pdo instanceof PDO)) {
        lcr_error('Database connection is unavailable.', 500);
    }

    // All returned content, including answer keys, is admin-only.
    catalogue_require_admin($pdo);

    $projectId = filter_var(
        $_GET['project_id'] ?? null,
        FILTER_VALIDATE_INT
    );

    if ($projectId === false || $projectId === null || $projectId < 1) {
        lcr_error('A valid project_id is required.');
    }

    $packageId = null;

    if (isset($_GET['package_id'])) {
        $packageId = filter_var(
            $_GET['package_id'],
            FILTER_VALIDATE_INT
        );

        if ($packageId === false || $packageId === null || $packageId < 1) {
            lcr_error('A valid package_id is required.');
        }
    }

    $projectStmt = $pdo->prepare(
        'SELECT id, title, description, domain, project_type
         FROM project_catalogue
         WHERE id = :id
         LIMIT 1'
    );

    $projectStmt->execute(['id' => $projectId]);
    $project = $projectStmt->fetch(PDO::FETCH_ASSOC);

    if (!$project) {
        lcr_error('The catalogue project was not found.', 404);
    }

    $sql = '
        SELECT
            id,
            catalogue_project_id,
            version_number,
            original_filename,
            storage_path,
            status,
            manifest_json,
            validation_report_json,
            review_notes,
            uploaded_at,
            reviewed_at,
            published_at
        FROM learning_content_packages
        WHERE catalogue_project_id = :project_id
    ';

    $params = ['project_id' => $projectId];

    if ($packageId !== null) {
        $sql .= ' AND id = :package_id';
        $params['package_id'] = $packageId;
    }

    $sql .= ' ORDER BY version_number DESC, id DESC LIMIT 1';

    $packageStmt = $pdo->prepare($sql);
    $packageStmt->execute($params);
    $package = $packageStmt->fetch(PDO::FETCH_ASSOC);

    if (!$package) {
        lcr_error('No learning content package was found.', 404);
    }

    $zipPath = lcr_zip_path((string) $package['storage_path']);

    if (!is_file($zipPath) || !is_readable($zipPath)) {
        lcr_error('The stored ZIP file is missing or unreadable.', 404);
    }

    $reader = new LCRPackageReader($zipPath);

    $hasSourceManifest = false;
    try {
        if ($reader->exists('manifest.json')) {
            $manifest = $reader->readJson('manifest.json');
            $hasSourceManifest = true;
        } else {
            // Build reviewer metadata in memory only; package files stay untouched.
            $manifest = [
                'project_slug' => preg_replace('/\.zip$/i', '', (string) $package['original_filename']),
                'included_files' => $reader->names(),
                'manifest_inferred' => true,
            ];
        }

        // A manifest must be an object, not a JSON list.
        if (array_is_list($manifest)) {
            throw new UnexpectedValueException(
                'The manifest root must be a JSON object.'
            );
        }

        $curriculum = lcr_build_curriculum($reader, $manifest);
    } finally {
        $reader->close();
    }

    $validation = $curriculum['validation'];
    if (!$hasSourceManifest) {
        $validation['warnings'][] = 'No package manifest was present; the reviewer used the archive paths and module metadata.';
    }
    $indexedReport = json_decode((string) ($package['validation_report_json'] ?? ''), true);
    if (is_array($indexedReport) && is_array($indexedReport['warnings'] ?? null)) {
        $validation['warnings'] = array_merge($validation['warnings'] ?? [], $indexedReport['warnings']);
    }
    $reportJson = json_encode(
        $validation,
        JSON_UNESCAPED_SLASHES
            | JSON_UNESCAPED_UNICODE
            | JSON_THROW_ON_ERROR
    );

    $manifestJson = json_encode(
        $manifest,
        JSON_UNESCAPED_SLASHES
            | JSON_UNESCAPED_UNICODE
            | JSON_THROW_ON_ERROR
    );

    // Persist the real manifest and validation result.
    $pdo->beginTransaction();

    try {
        $update = $pdo->prepare(
            'UPDATE learning_content_packages
             SET manifest_json = :manifest_json,
                 validation_report_json = :validation_report_json
             WHERE id = :package_id
               AND catalogue_project_id = :project_id'
        );

        $update->execute([
            'manifest_json' => $manifestJson,
            'validation_report_json' => $reportJson,
            'package_id' => (int) $package['id'],
            'project_id' => (int) $projectId,
        ]);

        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }

        throw $e;
    }

    $docs = $curriculum['documentation'];

    $readme = $docs['README.md'] ?? '';
    $projectSummary = $docs['PROJECT_SUMMARY.md'] ?? '';

    $overview = $projectSummary !== '' ? $projectSummary : $readme;

    $content = [
        'project_id' => (int) $project['id'],
        'project_title' => (string) $project['title'],
        'title' => (string) $project['title'],
        'description' => (string) ($project['description'] ?? ''),

        'package_id' => (int) $package['id'],
        'package_version' => (int) $package['version_number'],
        'version_number' => (int) $package['version_number'],
        'original_filename' => (string) $package['original_filename'],

        'status' => (string) $package['status'],
        'publication_status' => (string) $package['status'],

        'manifest' => $curriculum['manifest'],
        'manifest_json' => $manifestJson,

        'validation_passed' => $validation['validation_passed'],
        'validation_errors' => $validation['errors'],
        'validation_report' => $validation,
        'validation_report_json' => $reportJson,

        'module_count' => $validation['module_count'],
        'lesson_count' => $validation['lesson_count'],
        'assessment_count' => $validation['assessment_count'],
        'assessment_question_count' => $validation['assessment_question_count'],
        'answer_key_count' => $validation['answer_key_count'],

        'readme_content' => $readme,
        'overview' => $overview,
        'project_summary' => $projectSummary,
        'learning_outcomes' => $manifest['learning_outcomes'] ?? [],

        'modules' => $curriculum['modules'],
        'assessments' => $curriculum['assessments'],
        'assessment_questions' => $curriculum['assessment_questions'],

        'documentation' => $curriculum['documentation'],
        'project_files' => $curriculum['project_files'],
        'project_json' => $curriculum['project_json'],
        'references' => $curriculum['references'],
        'evaluation_rubric' => $curriculum['evaluation_rubric'],

        'review_notes' => $package['review_notes'],
        'uploaded_at' => $package['uploaded_at'],
        'reviewed_at' => $package['reviewed_at'],
        'published_at' => $package['published_at'],
    ];

    lcr_reply(200, [
        'success' => true,
        'message' => $validation['validation_passed']
            ? 'Package retrieved and curriculum validation passed.'
            : 'Package retrieved, but curriculum validation found issues.',
        'content' => $content,
    ]);

} catch (UnexpectedValueException $e) {
    error_log(
        '[Foundev Learning Content Review] Validation: '
        . substr($e->getMessage(), 0, 1000)
    );

    lcr_error($e->getMessage(), 422);

} catch (Throwable $e) {
    if (isset($pdo) && $pdo instanceof PDO && $pdo->inTransaction()) {
        $pdo->rollBack();
    }

    error_log(
        '[Foundev Learning Content Review] '
        . get_class($e) . ': '
        . substr($e->getMessage(), 0, 1000)
    );

    lcr_error(
        'Unable to retrieve or validate the learning content package. '
        . 'Check the PHP error log.',
        500
    );
}
