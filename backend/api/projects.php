<?php

declare(strict_types=1);

ini_set('display_errors', '0');
ini_set('log_errors', '1');
error_reporting(E_ALL);

header('Content-Type: application/json; charset=UTF-8');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');
header('X-Content-Type-Options: nosniff');

function public_projects_response(int $status, array $payload): never
{
    http_response_code($status);
    echo json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

function public_project_domain(string $value): array
{
    $key = strtolower(trim(preg_replace('/[^a-z0-9]+/i', ' ', $value) ?? ''));
    $domains = [
        ['ai-ml', 'Artificial Intelligence & Machine Learning', ['ai machine learning', 'artificial intelligence machine learning', 'ai']],
        ['data-science', 'Data Science & Analytics', ['data science analytics', 'data']],
        ['cybersecurity', 'Cybersecurity', ['cybersecurity ethical hacking']],
        ['web-development', 'Web Development', ['web']],
        ['mobile-app-development', 'Mobile App Development', ['app development incl game dev', 'app development', 'game development', 'mobile']],
        ['iot', 'Internet of Things', ['iot']],
        ['cloud-computing', 'Cloud Computing', ['cloud devops', 'cloud']],
        ['blockchain', 'Blockchain', []],
        ['computer-vision', 'Computer Vision', []],
        ['nlp', 'Natural Language Processing', ['nlp']],
        ['robotics', 'Robotics', []],
        ['software-engineering', 'Software Engineering', []],
        ['embedded-systems', 'Embedded Systems', []],
        ['other', 'Other', []],
    ];
    foreach ($domains as [$slug, $name, $aliases]) {
        $canonical = strtolower(trim(preg_replace('/[^a-z0-9]+/i', ' ', $name) ?? ''));
        if ($key === $canonical || $key === str_replace('-', ' ', $slug) || in_array($key, $aliases, true)) {
            return ['slug' => $slug, 'name' => $name];
        }
    }
    return ['slug' => 'other', 'name' => 'Other'];
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') {
    header('Allow: GET');
    public_projects_response(405, ['success' => false, 'message' => 'Method not allowed.']);
}

try {
    if (session_status() !== PHP_SESSION_ACTIVE) {
        session_start();
    }
    require_once __DIR__ . '/../config/db.php';
    if (!isset($pdo) || !($pdo instanceof PDO)) {
        throw new RuntimeException('Database connection is unavailable.');
    }

    $userId = filter_var($_SESSION['user_id'] ?? null, FILTER_VALIDATE_INT);
    $authenticated = false;
    if (($userId !== false && $userId !== null && $userId > 0) && ($_SESSION['authenticated'] ?? false) === true) {
        $userStmt = $pdo->prepare("SELECT id FROM users WHERE id = :id AND account_status = 'active' AND email_verified_at IS NOT NULL LIMIT 1");
        $userStmt->execute(['id' => $userId]);
        $authenticated = (bool) $userStmt->fetchColumn();
    }

    $priceSelect = $authenticated
        ? ', pricing.price AS external_institution_price, pricing.currency AS currency'
        : ', NULL AS external_institution_price, NULL AS currency';
    $priceAvailability = ", EXISTS (
        SELECT 1
        FROM project_pricing AS available_pricing
        WHERE available_pricing.project_id = pc.id
          AND available_pricing.customer_type = 'external_institution'
          AND available_pricing.is_active = 1
    ) AS external_price_available";
    $checkoutAvailability = ", EXISTS (
        SELECT 1
        FROM project_pricing AS checkout_pricing
        WHERE checkout_pricing.project_id = pc.id
          AND checkout_pricing.customer_type = 'external_institution'
          AND checkout_pricing.is_active = 1
          AND checkout_pricing.price > 0
    ) AS external_checkout_available";
    $priceJoin = $authenticated
        ? " LEFT JOIN project_pricing AS pricing ON pricing.project_id = pc.id AND pricing.customer_type = 'external_institution' AND pricing.is_active = 1"
        : '';
    $stmt = $pdo->query(
        'SELECT pc.id, pc.title, pc.description, pc.domain, pc.project_type, pc.difficulty_level, pc.technologies' . $priceSelect . $priceAvailability . $checkoutAvailability .
        ' FROM project_catalogue AS pc' . $priceJoin .
        " WHERE pc.status = 'published' ORDER BY pc.title ASC"
    );
    $projects = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $domain = public_project_domain((string) ($row['domain'] ?? ''));
        $item = [
            'id' => (int) $row['id'],
            'title' => (string) $row['title'],
            'description' => (string) $row['description'],
            'domain' => $domain['name'],
            'domain_slug' => $domain['slug'],
            'project_type' => $row['project_type'],
            'difficulty_level' => $row['difficulty_level'],
            'technologies' => (string) ($row['technologies'] ?? ''),
            'external_price_available' => (bool) $row['external_price_available'],
            'external_checkout_available' => (bool) $row['external_checkout_available'],
        ];
        if ($authenticated) {
            $item['external_institution_price'] = $row['external_institution_price'] === null ? null : (string) $row['external_institution_price'];
            $item['currency'] = $row['currency'] === null ? null : (string) $row['currency'];
        }
        $projects[] = $item;
    }

    public_projects_response(200, [
        'success' => true,
        'authenticated' => $authenticated,
        'projects' => $projects,
    ]);
} catch (Throwable $error) {
    error_log('[Foundev public projects] ' . $error->getMessage());
    public_projects_response(500, ['success' => false, 'message' => 'The live project catalogue is temporarily unavailable.']);
}
