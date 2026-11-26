<?php
declare(strict_types=1);

require_once __DIR__ . '/_learning-common.php';

$code = strtolower(trim((string) ($_GET['code'] ?? '')));
if (!preg_match('/^[a-f0-9]{32}$/', $code)) { http_response_code(404); exit('Certificate not found.'); }
$stmt = $pdo->prepare('SELECT certificate_code,issued_at,final_score,student_name,project_title FROM external_student_certificates WHERE certificate_code=:code LIMIT 1');
$stmt->execute(['code' => $code]);
$certificate = $stmt->fetch(PDO::FETCH_ASSOC);
if (!$certificate) { http_response_code(404); exit('Certificate not found.'); }
$host = (string) ($_SERVER['SERVER_NAME'] ?? $_SERVER['HTTP_HOST'] ?? 'localhost');
if (!preg_match('/^[A-Za-z0-9.-]+$/', $host)) $host = 'localhost';
$scriptDirectory = rtrim(str_replace('\\', '/', dirname((string) ($_SERVER['SCRIPT_NAME'] ?? '/external-users/api/certificate.php'))), '/');
$verifyUrl = (((isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http') . '://' . $host . $scriptDirectory . '/certificate.php?code=' . rawurlencode($code));
$esc = static fn(mixed $value): string => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$scoreLabel = $certificate['final_score'] === null ? 'Not recorded' : number_format((float) $certificate['final_score'], 2) . '%';
$issuedDate = (new DateTimeImmutable((string) $certificate['issued_at'], new DateTimeZone('UTC')))->format('F j, Y');
$projectTitle = (string) $certificate['project_title'];
$documentTitle = 'Foundev Certificate - ' . (string) $certificate['student_name'] . ' - ' . $projectTitle;
header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');
header('Expires: 0');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');
header("Content-Security-Policy: default-src 'none'; img-src 'self' https://api.qrserver.com; style-src 'unsafe-inline'; script-src 'unsafe-inline'; base-uri 'none'; frame-ancestors 'none'");
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="color-scheme" content="light">
    <title><?= $esc($documentTitle) ?></title>
    <style>
        @page { size: A4 landscape; margin: 0; }
        :root { --ink:#26342f; --muted:#6b756f; --green:#294c3e; --gold:#b18b55; --paper:#fbf3e6; --line:#dce3dc; }
        * { box-sizing:border-box; }
        body { margin:0; padding:28px; background:#f2f4f1; color:var(--ink); font-family:Arial,"Helvetica Neue",sans-serif; }
        .certificate { position:relative; display:flex; flex-direction:column; width:min(1120px,100%); min-height:740px; margin:0 auto; padding:52px 72px 30px; overflow:hidden; background:var(--paper); border:1px solid #cbd6cf; border-top:5px solid var(--green); box-shadow:0 18px 48px #1d302510; text-align:center; }
        .certificate::before,.certificate::after { display:none; }
        .corner { display:none; }
        .brand { display:flex; justify-content:center; align-items:center; gap:10px; color:var(--green); font-size:12px; font-weight:800; letter-spacing:.2em; }
        .brand-logo { display:block; width:52px; height:52px; object-fit:contain; }
        .brand-mark { display:none; }
        .eyebrow { margin:27px 0 9px; color:#738178; font-size:10px; font-weight:700; letter-spacing:.2em; text-transform:uppercase; }
        h1 { margin:0; color:var(--ink); font:500 clamp(36px,4.7vw,54px)/1.1 Georgia,"Times New Roman",serif; letter-spacing:-.035em; }
        .ornament { width:64px; height:2px; margin:20px auto 18px; background:var(--gold); }
        .ornament::before,.ornament::after,.ornament span { display:none; }
        .presented { margin:0; color:var(--muted); font:italic 16px Georgia,"Times New Roman",serif; }
        .student { max-width:90%; margin:12px auto 0; color:var(--ink); font:600 clamp(28px,3.8vw,40px)/1.2 Georgia,"Times New Roman",serif; overflow-wrap:anywhere; }
        .completion-copy { margin:14px 0 8px; color:var(--muted); font:italic 15px Georgia,"Times New Roman",serif; }
        .project { max-width:760px; margin:0 auto; color:var(--green); font:700 clamp(18px,2.3vw,25px)/1.3 Arial,sans-serif; }
        .credential-row { display:flex; justify-content:center; align-items:center; gap:42px; margin:27px auto 19px; }
        .score-block { min-width:160px; padding:12px 24px; border-left:2px solid var(--gold); background:#f5f7f5; text-align:left; }
        .score-label { display:block; color:#738178; font-size:9px; font-weight:700; letter-spacing:.16em; text-transform:uppercase; }
        .score { display:block; margin-top:5px; color:var(--green); font:600 25px Georgia,"Times New Roman",serif; }
        .seal { display:none; }
        .seal-inner { display:none; }
        .certificate-footer { display:grid; grid-template-columns:1fr auto 1fr; align-items:end; gap:24px; margin-top:auto; padding:14px 10px 0; border-top:1px solid var(--line); }
        .signature { justify-self:center; min-width:190px; padding-top:12px; color:var(--muted); font:12px Georgia,serif; }
        .signature strong { display:block; margin-bottom:5px; color:var(--ink); font:700 10px Arial,sans-serif; letter-spacing:.04em; }
        .verify { display:flex; align-items:center; gap:9px; justify-self:end; text-align:left; }
        .verify img { width:70px; height:70px; padding:3px; border:1px solid var(--line); background:#fff; }
        .verify-copy { max-width:112px; color:var(--muted); font-size:9px; line-height:1.5; }
        .verify-copy strong { display:block; margin-bottom:4px; color:var(--green); font-size:10px; }
        .record { justify-self:start; max-width:175px; color:var(--muted); font-size:9px; line-height:1.6; text-align:left; }
        .record strong { display:block; color:var(--ink); font:700 9px monospace; letter-spacing:.08em; overflow-wrap:anywhere; }
        .issued { margin-top:5px; }
        .actions { width:min(1120px,100%); margin:18px auto 0; display:flex; justify-content:flex-end; align-items:center; gap:14px; }
        .actions p { margin:0; color:#56635d; font-size:12px; }
        .actions button { min-height:44px; padding:0 20px; border:1px solid var(--green); border-radius:9px; background:var(--green); color:white; font-size:12px; font-weight:700; cursor:pointer; }
        .actions button:hover { background:#236452; }.actions button:focus-visible { outline:3px solid #c49a5a; outline-offset:3px; }
        @media print { body { padding:0; background:#fff; print-color-adjust:exact; -webkit-print-color-adjust:exact; }.certificate { width:297mm; height:210mm; min-height:0; padding:14mm 20mm 8mm; border:1px solid #cbd6cf; border-top:5px solid var(--green); box-shadow:none; }.eyebrow { margin-top:7mm; }.credential-row { margin:7mm auto 4mm; }.certificate-footer { padding-top:3mm; }.actions { display:none; } }
        @media(max-width:700px) { body { padding:10px; }.certificate { min-height:850px; padding:40px 24px 24px; }.brand-logo { width:44px; height:44px; }.eyebrow { margin-top:24px; }.credential-row { gap:20px; }.certificate-footer { grid-template-columns:1fr 1fr; gap:20px 10px; padding:15px 8px 0; }.signature { grid-column:1/-1; grid-row:1; }.record { grid-column:1; grid-row:2; }.verify { grid-column:2; grid-row:2; }.verify img { width:62px; height:62px; }.actions { justify-content:center; flex-wrap:wrap; }.actions p { flex-basis:100%; text-align:center; } }
        @media(max-width:420px) { .certificate { padding-inline:18px; }.credential-row { gap:14px; }.score-block { min-width:125px; padding-inline:14px; }.verify { gap:5px; }.verify-copy { max-width:80px; } }
    </style>
</head>
<body>
    <main class="certificate" aria-label="Foundev certificate of achievement">
        <span class="corner corner--tl" aria-hidden="true"><svg viewBox="0 0 100 100" fill="none"><path d="M8 92V8h84M8 32c14 0 24-10 24-24M8 52c25 0 44-19 44-44M8 72C44 72 72 44 72 8M8 91c46 0 83-37 83-83" stroke="currentColor" stroke-width="1.2"/><circle cx="9" cy="9" r="3" fill="currentColor"/></svg></span>
        <span class="corner corner--tr" aria-hidden="true"><svg viewBox="0 0 100 100" fill="none"><path d="M8 92V8h84M8 32c14 0 24-10 24-24M8 52c25 0 44-19 44-44M8 72C44 72 72 44 72 8M8 91c46 0 83-37 83-83" stroke="currentColor" stroke-width="1.2"/><circle cx="9" cy="9" r="3" fill="currentColor"/></svg></span>
        <span class="corner corner--bl" aria-hidden="true"><svg viewBox="0 0 100 100" fill="none"><path d="M8 92V8h84M8 32c14 0 24-10 24-24M8 52c25 0 44-19 44-44M8 72C44 72 72 44 72 8M8 91c46 0 83-37 83-83" stroke="currentColor" stroke-width="1.2"/><circle cx="9" cy="9" r="3" fill="currentColor"/></svg></span>
        <span class="corner corner--br" aria-hidden="true"><svg viewBox="0 0 100 100" fill="none"><path d="M8 92V8h84M8 32c14 0 24-10 24-24M8 52c25 0 44-19 44-44M8 72C44 72 72 44 72 8M8 91c46 0 83-37 83-83" stroke="currentColor" stroke-width="1.2"/><circle cx="9" cy="9" r="3" fill="currentColor"/></svg></span>
        <div class="brand"><img class="brand-logo" src="../../assets/images/foundev-logo.png" alt="Foundev logo"><span>FOUNDEV</span></div>
        <p class="eyebrow">Learning achievement</p>
        <h1>Certificate of Completion</h1>
        <div class="ornament" aria-hidden="true"><span>✦</span></div>
        <p class="presented">This certificate is proudly presented to</p>
        <p class="student"><?= $esc($certificate['student_name']) ?></p>
        <p class="completion-copy">for successfully completing the learning project</p>
        <p class="project"><?= $esc($projectTitle) ?></p>
        <div class="credential-row"><div class="seal" aria-label="Foundev verified achievement seal"><div class="seal-inner">FOUNDEV<strong>✓</strong>VERIFIED</div></div><div class="score-block"><span class="score-label">Final project score</span><strong class="score"><?= $esc($scoreLabel) ?></strong></div></div>
        <footer class="certificate-footer"><div class="record">CERTIFICATE ID<strong><?= $esc($certificate['certificate_code']) ?></strong><div class="issued">Issued <?= $esc($issuedDate) ?></div></div><div class="signature"><strong>Foundev Learning Studio</strong>Learning &amp; Career Development</div><aside class="verify"><img alt="QR code to verify this Foundev certificate" src="https://api.qrserver.com/v1/create-qr-code/?size=220x220&amp;data=<?= rawurlencode($verifyUrl) ?>"><span class="verify-copy"><strong>Verify credential</strong>Scan to view this certificate’s live verification page.</span></aside></footer>
    </main>
    <div class="actions"><p>Choose “Save as PDF” in the print dialog to download your certificate.</p><button type="button" onclick="window.print()">Download certificate</button></div>
</body>
</html>
