<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__ . '/../backend/config/db.php';
require_once __DIR__ . '/../external-users/api/_learning-common.php';
require_once __DIR__ . '/../backend/lib/external-assessment.php';

$ids = $pdo->query("SELECT id,user_id,project_id FROM external_assessment_attempts WHERE status='in_progress' AND ends_at <= UTC_TIMESTAMP() ORDER BY ends_at LIMIT 500")->fetchAll(PDO::FETCH_ASSOC);
$finalized = 0; $failed = 0;
foreach ($ids as $candidate) {
    try {
        $pdo->beginTransaction();
        $attempt = external_assessment_load_attempt($pdo, (int) $candidate['id'], (int) $candidate['user_id'], (int) $candidate['project_id'], true);
        if ($attempt && $attempt['status'] === 'in_progress') {
            external_assessment_finalize($pdo, $attempt, 'timeout');
            $finalized++;
        }
        $pdo->commit();
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        $failed++;
        error_log('[Foundev assessment finalizer] Attempt ' . (int) $candidate['id'] . ': ' . $error->getMessage());
    }
}
fwrite(STDOUT, json_encode(['examined' => count($ids), 'finalized' => $finalized, 'failed' => $failed], JSON_UNESCAPED_SLASHES) . PHP_EOL);
exit($failed > 0 ? 1 : 0);
