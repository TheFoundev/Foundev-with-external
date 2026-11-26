<?php

/**
 * Foundev — Super Admin Project Pricing API
 *
 * File: backend/api/admin/project-pricing.php
 *
 * GET:
 *   ?search=keyword
 *   ?id=123
 *
 * POST JSON — Save fixed institutional pricing:
 *   {
 *     "action": "save",
 *     "project_id": 123,
 *     "customer_type": "external_institution",
 *     "price": "4999.00",
 *     "currency": "INR",
 *     "is_active": 1
 *   }
 *
 * POST JSON — Save individual team pricing:
 *   {
 *     "action": "save_tier",
 *     "project_id": 123,
 *     "team_size": 2,
 *     "price": "799.00",
 *     "currency": "INR",
 *     "is_active": 1
 *   }
 *
 * POST JSON — Delete a complete category:
 *   {
 *     "action": "delete",
 *     "id": 1
 *   }
 *
 * POST JSON — Delete one individual team tier:
 *   {
 *     "action": "delete_tier",
 *     "project_id": 123,
 *     "team_size": 2
 *   }
 */

ini_set('display_errors', '0');
ini_set('display_startup_errors', '0');
ini_set('log_errors', '1');

error_reporting(E_ALL);

require_once __DIR__ . '/project-catalogue-helper.php';


/*
|--------------------------------------------------------------------------
| JSON Response
|--------------------------------------------------------------------------
*/

function project_pricing_response(int $status, array $body): void
{
    catalogue_response($body, $status);
}


/*
|--------------------------------------------------------------------------
| Validate Positive Integer
|--------------------------------------------------------------------------
*/

function project_pricing_id($value): ?int
{
    $id = filter_var($value, FILTER_VALIDATE_INT);

    if ($id === false || $id === null || $id < 1) {
        return null;
    }

    return (int) $id;
}


/*
|--------------------------------------------------------------------------
| Supported Customer Categories
|--------------------------------------------------------------------------
*/

function project_pricing_categories(): array
{
    return [
        'individual',
        'external_institution',
        'partner_institution'
    ];
}


/*
|--------------------------------------------------------------------------
| Validate Price
|--------------------------------------------------------------------------
*/

function project_pricing_validate_price($value): ?string
{
    $price = trim((string) $value);

    if (
        $price === '' ||
        !preg_match('/^\d{1,10}(\.\d{1,2})?$/', $price)
    ) {
        return null;
    }

    return $price;
}


/*
|--------------------------------------------------------------------------
| Validate Currency
|--------------------------------------------------------------------------
*/

function project_pricing_validate_currency($value): ?string
{
    $currency = strtoupper(trim((string) $value));

    if (!preg_match('/^[A-Z]{3}$/', $currency)) {
        return null;
    }

    return $currency;
}


/*
|--------------------------------------------------------------------------
| Validate Active Status
|--------------------------------------------------------------------------
*/

function project_pricing_validate_active($value): ?int
{
    if (is_bool($value)) {
        return $value ? 1 : 0;
    }

    if (
        $value === 0 ||
        $value === 1 ||
        $value === '0' ||
        $value === '1'
    ) {
        return (int) $value;
    }

    return null;
}


/*
|--------------------------------------------------------------------------
| Verify Project Exists
|--------------------------------------------------------------------------
*/

function project_pricing_project_exists(PDO $pdo, int $projectId): bool
{
    $stmt = $pdo->prepare(
        'SELECT id
         FROM project_catalogue
         WHERE id = :id
         LIMIT 1'
    );

    $stmt->execute([
        'id' => $projectId
    ]);

    return (bool) $stmt->fetchColumn();
}


/*
|--------------------------------------------------------------------------
| Main API
|--------------------------------------------------------------------------
*/

try {

    /*
    |--------------------------------------------------------------------------
    | 1. Authentication
    |--------------------------------------------------------------------------
    */

    catalogue_require_admin($pdo);

    if (!isset($pdo) || !($pdo instanceof PDO)) {
        project_pricing_response(500, [
            'success' => false,
            'message' => 'Database connection is unavailable.'
        ]);
    }

    $method = strtoupper(
        (string) ($_SERVER['REQUEST_METHOD'] ?? 'GET')
    );


    /*
    |--------------------------------------------------------------------------
    | 2. GET — Retrieve Project Pricing
    |--------------------------------------------------------------------------
    */

    if ($method === 'GET') {

        $id = null;

        if (isset($_GET['id'])) {

            $id = project_pricing_id($_GET['id']);

            if ($id === null) {
                project_pricing_response(422, [
                    'success' => false,
                    'message' => 'A valid project ID is required.'
                ]);
            }
        }

        $search = trim(
            (string) ($_GET['search'] ?? '')
        );

        if (strlen($search) > 200) {
            project_pricing_response(422, [
                'success' => false,
                'message' => 'Search text must be 200 characters or fewer.'
            ]);
        }

        $where = [];
        $params = [];

        if ($id !== null) {
            $where[] = 'p.id = ?';
            $params[] = $id;
        }

        if ($search !== '') {

            $where[] = '(
                p.title LIKE ?
                OR p.domain LIKE ?
                OR p.technologies LIKE ?
            )';

            $term = '%' . $search . '%';

            $params[] = $term;
            $params[] = $term;
            $params[] = $term;
        }

        $sql = "
            SELECT
                p.id AS project_id,
                p.title,
                p.domain,
                p.project_type,
                p.difficulty_level,
                p.status AS project_status,

                pp.id AS pricing_id,
                pp.customer_type,
                pp.price,
                pp.currency,
                pp.is_active

            FROM project_catalogue p

            LEFT JOIN project_pricing pp
                ON pp.project_id = p.id
        ";

        if (!empty($where)) {
            $sql .= ' WHERE ' . implode(' AND ', $where);
        }

        $sql .= ' ORDER BY p.created_at DESC, p.id DESC';

        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);

        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $projects = [];
        $pricingIds = [];

        /*
        |--------------------------------------------------------------------------
        | Build Project And Category Records
        |--------------------------------------------------------------------------
        */

        foreach ($rows as $row) {

            $projectId = (int) $row['project_id'];

            if (!isset($projects[$projectId])) {

                $projects[$projectId] = [
                    'id' => $projectId,
                    'title' => $row['title'],
                    'domain' => $row['domain'],
                    'project_type' => $row['project_type'],
                    'difficulty_level' => $row['difficulty_level'],
                    'status' => $row['project_status'],

                    'pricing' => [
                        'individual' => null,
                        'external_institution' => null,
                        'partner_institution' => null
                    ]
                ];
            }

            if ($row['pricing_id'] !== null) {

                $pricingId = (int) $row['pricing_id'];
                $category = $row['customer_type'];

                $pricingIds[] = $pricingId;

                if ($category === 'individual') {

                    $projects[$projectId]['pricing']['individual'] = [
                        'id' => $pricingId,
                        'currency' => $row['currency'],
                        'is_active' => (int) $row['is_active'],
                        'tiers' => [
                            '1' => null,
                            '2' => null,
                            '3' => null
                        ]
                    ];

                } elseif (
                    in_array(
                        $category,
                        ['external_institution', 'partner_institution'],
                        true
                    )
                ) {

                    $projects[$projectId]['pricing'][$category] = [
                        'id' => $pricingId,
                        'price' => $row['price'],
                        'currency' => $row['currency'],
                        'is_active' => (int) $row['is_active']
                    ];
                }
            }
        }

        /*
        |--------------------------------------------------------------------------
        | Retrieve Individual Team Pricing Tiers
        |--------------------------------------------------------------------------
        */

        if (!empty($pricingIds)) {

            $placeholders = implode(
                ',',
                array_fill(0, count($pricingIds), '?')
            );

            $tierSql = "
                SELECT
                    id,
                    pricing_id,
                    team_size,
                    price,
                    currency,
                    is_active

                FROM project_pricing_tiers

                WHERE pricing_id IN ($placeholders)

                ORDER BY team_size ASC
            ";

            $tierStmt = $pdo->prepare($tierSql);
            $tierStmt->execute($pricingIds);

            $tierRows = $tierStmt->fetchAll(PDO::FETCH_ASSOC);

            /*
             * Map pricing IDs to projects.
             */

            $pricingToProject = [];

            foreach ($projects as $projectId => $project) {

                $individual = $project['pricing']['individual'];

                if ($individual !== null) {
                    $pricingToProject[$individual['id']] = $projectId;
                }
            }

            foreach ($tierRows as $tier) {

                $pricingId = (int) $tier['pricing_id'];
                $teamSize = (int) $tier['team_size'];

                if (
                    !isset($pricingToProject[$pricingId]) ||
                    $teamSize < 1 ||
                    $teamSize > 3
                ) {
                    continue;
                }

                $projectId = $pricingToProject[$pricingId];

                $projects[$projectId]['pricing']['individual']['tiers'][
                    (string) $teamSize
                ] = [
                    'id' => (int) $tier['id'],
                    'team_size' => $teamSize,
                    'price' => $tier['price'],
                    'currency' => $tier['currency'],
                    'is_active' => (int) $tier['is_active']
                ];
            }
        }

        project_pricing_response(200, [
            'success' => true,
            'projects' => array_values($projects),
            'total' => count($projects)
        ]);
    }


    /*
    |--------------------------------------------------------------------------
    | 3. Only GET And POST Are Supported
    |--------------------------------------------------------------------------
    */

    if ($method !== 'POST') {

        header('Allow: GET, POST');

        project_pricing_response(405, [
            'success' => false,
            'message' => 'Method not allowed.'
        ]);
    }


    /*
    |--------------------------------------------------------------------------
    | 4. Read JSON Input
    |--------------------------------------------------------------------------
    */

    $data = catalogue_input();

    $action = strtolower(
        catalogue_text($data['action'] ?? '', 30)
    );


    /*
    |--------------------------------------------------------------------------
    | 5. DELETE — Remove Complete Pricing Category
    |--------------------------------------------------------------------------
    */

    if ($action === 'delete') {

        $pricingId = project_pricing_id(
            $data['id'] ?? null
        );

        if ($pricingId === null) {
            project_pricing_response(422, [
                'success' => false,
                'message' => 'A valid pricing ID is required.'
            ]);
        }

        $stmt = $pdo->prepare(
            'DELETE FROM project_pricing
             WHERE id = :id'
        );

        $stmt->execute([
            'id' => $pricingId
        ]);

        if ($stmt->rowCount() === 0) {
            project_pricing_response(404, [
                'success' => false,
                'message' => 'Pricing entry not found.'
            ]);
        }

        project_pricing_response(200, [
            'success' => true,
            'message' => 'Pricing category deleted successfully.',
            'id' => $pricingId
        ]);
    }


    /*
    |--------------------------------------------------------------------------
    | 6. DELETE — Remove One Individual Team Tier
    |--------------------------------------------------------------------------
    */

    if ($action === 'delete_tier') {

        $projectId = project_pricing_id(
            $data['project_id'] ?? null
        );

        $teamSize = filter_var(
            $data['team_size'] ?? null,
            FILTER_VALIDATE_INT
        );

        if (
            $projectId === null ||
            $teamSize === false ||
            $teamSize === null ||
            $teamSize < 1 ||
            $teamSize > 3
        ) {
            project_pricing_response(422, [
                'success' => false,
                'message' => 'A valid project ID and team size from 1 to 3 are required.'
            ]);
        }

        $stmt = $pdo->prepare(
            "DELETE tier
             FROM project_pricing_tiers tier

             INNER JOIN project_pricing pricing
                ON pricing.id = tier.pricing_id

             WHERE pricing.project_id = :project_id
               AND pricing.customer_type = 'individual'
               AND tier.team_size = :team_size"
        );

        $stmt->execute([
            'project_id' => $projectId,
            'team_size' => $teamSize
        ]);

        if ($stmt->rowCount() === 0) {
            project_pricing_response(404, [
                'success' => false,
                'message' => 'Team pricing tier not found.'
            ]);
        }

        project_pricing_response(200, [
            'success' => true,
            'message' => 'Team pricing tier deleted successfully.',
            'project_id' => $projectId,
            'team_size' => (int) $teamSize
        ]);
    }


    /*
    |--------------------------------------------------------------------------
    | 7. SAVE TIER — Individual Team Pricing
    |--------------------------------------------------------------------------
    */

    if ($action === 'save_tier') {

        $projectId = project_pricing_id(
            $data['project_id'] ?? null
        );

        $teamSize = filter_var(
            $data['team_size'] ?? null,
            FILTER_VALIDATE_INT
        );

        if ($projectId === null) {
            project_pricing_response(422, [
                'success' => false,
                'message' => 'A valid project ID is required.'
            ]);
        }

        if (
            $teamSize === false ||
            $teamSize === null ||
            $teamSize < 1 ||
            $teamSize > 3
        ) {
            project_pricing_response(422, [
                'success' => false,
                'message' => 'Team size must be 1, 2, or 3.'
            ]);
        }

        $price = project_pricing_validate_price(
            $data['price'] ?? ''
        );

        if ($price === null) {
            project_pricing_response(422, [
                'success' => false,
                'message' => 'Enter a valid non-negative price with up to two decimal places.'
            ]);
        }

        $currency = project_pricing_validate_currency(
            $data['currency'] ?? 'INR'
        );

        if ($currency === null) {
            project_pricing_response(422, [
                'success' => false,
                'message' => 'Currency must be a valid three-letter currency code.'
            ]);
        }

        $isActive = project_pricing_validate_active(
            $data['is_active'] ?? 1
        );

        if ($isActive === null) {
            project_pricing_response(422, [
                'success' => false,
                'message' => 'Invalid pricing active status.'
            ]);
        }

        if (!project_pricing_project_exists($pdo, $projectId)) {
            project_pricing_response(404, [
                'success' => false,
                'message' => 'Project not found.'
            ]);
        }

        /*
         * Save parent individual pricing record and tier atomically.
         */

        $pdo->beginTransaction();

        try {

            /*
             * Create or update the individual category.
             *
             * The parent price is a placeholder.
             * Actual individual prices live in project_pricing_tiers.
             */

            $parentStmt = $pdo->prepare(
                "INSERT INTO project_pricing (
                    project_id,
                    customer_type,
                    price,
                    currency,
                    is_active
                ) VALUES (
                    :project_id,
                    'individual',
                    0.00,
                    :currency,
                    1
                )
                ON DUPLICATE KEY UPDATE
                    currency = VALUES(currency),
                    is_active = 1"
            );

            $parentStmt->execute([
                'project_id' => $projectId,
                'currency' => $currency
            ]);

            /*
             * Retrieve parent pricing ID.
             */

            $parentSelect = $pdo->prepare(
                "SELECT id
                 FROM project_pricing
                 WHERE project_id = :project_id
                   AND customer_type = 'individual'
                 LIMIT 1"
            );

            $parentSelect->execute([
                'project_id' => $projectId
            ]);

            $pricingId = (int) $parentSelect->fetchColumn();

            if ($pricingId < 1) {
                throw new RuntimeException(
                    'Unable to retrieve individual pricing record.'
                );
            }

            /*
             * Insert or update the selected team size.
             */

            $tierStmt = $pdo->prepare(
                "INSERT INTO project_pricing_tiers (
                    pricing_id,
                    team_size,
                    price,
                    currency,
                    is_active
                ) VALUES (
                    :pricing_id,
                    :team_size,
                    :price,
                    :currency,
                    :is_active
                )
                ON DUPLICATE KEY UPDATE
                    price = VALUES(price),
                    currency = VALUES(currency),
                    is_active = VALUES(is_active)"
            );

            $tierStmt->execute([
                'pricing_id' => $pricingId,
                'team_size' => $teamSize,
                'price' => $price,
                'currency' => $currency,
                'is_active' => $isActive
            ]);

            /*
             * Retrieve saved tier.
             */

            $savedStmt = $pdo->prepare(
                'SELECT
                    id,
                    pricing_id,
                    team_size,
                    price,
                    currency,
                    is_active,
                    created_at,
                    updated_at

                 FROM project_pricing_tiers

                 WHERE pricing_id = :pricing_id
                   AND team_size = :team_size

                 LIMIT 1'
            );

            $savedStmt->execute([
                'pricing_id' => $pricingId,
                'team_size' => $teamSize
            ]);

            $savedTier = $savedStmt->fetch(PDO::FETCH_ASSOC);

            $pdo->commit();

            project_pricing_response(200, [
                'success' => true,
                'message' => 'Individual team pricing saved successfully.',
                'pricing_id' => $pricingId,
                'tier' => $savedTier
            ]);

        } catch (Throwable $e) {

            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }

            throw $e;
        }
    }


    /*
    |--------------------------------------------------------------------------
    | 8. SAVE — Fixed Institutional Pricing
    |--------------------------------------------------------------------------
    */

    if ($action === 'save') {

        $projectId = project_pricing_id(
            $data['project_id'] ?? null
        );

        if ($projectId === null) {
            project_pricing_response(422, [
                'success' => false,
                'message' => 'A valid project ID is required.'
            ]);
        }

        $customerType = strtolower(
            trim((string) ($data['customer_type'] ?? ''))
        );

        /*
         * Individual pricing must use save_tier.
         */

        if (
            !in_array(
                $customerType,
                ['external_institution', 'partner_institution'],
                true
            )
        ) {
            project_pricing_response(422, [
                'success' => false,
                'message' => 'Individual pricing must be saved using the save_tier action. Fixed pricing is only for institutions.'
            ]);
        }

        $price = project_pricing_validate_price(
            $data['price'] ?? ''
        );

        if ($price === null) {
            project_pricing_response(422, [
                'success' => false,
                'message' => 'Enter a valid non-negative price with up to two decimal places.'
            ]);
        }

        $currency = project_pricing_validate_currency(
            $data['currency'] ?? 'INR'
        );

        if ($currency === null) {
            project_pricing_response(422, [
                'success' => false,
                'message' => 'Currency must be a valid three-letter currency code.'
            ]);
        }

        $isActive = project_pricing_validate_active(
            $data['is_active'] ?? 1
        );

        if ($isActive === null) {
            project_pricing_response(422, [
                'success' => false,
                'message' => 'Invalid pricing active status.'
            ]);
        }

        if (!project_pricing_project_exists($pdo, $projectId)) {
            project_pricing_response(404, [
                'success' => false,
                'message' => 'Project not found.'
            ]);
        }

        /*
         * Insert or update fixed institutional pricing.
         */

        $stmt = $pdo->prepare(
            "INSERT INTO project_pricing (
                project_id,
                customer_type,
                price,
                currency,
                is_active
            ) VALUES (
                :project_id,
                :customer_type,
                :price,
                :currency,
                :is_active
            )
            ON DUPLICATE KEY UPDATE
                price = VALUES(price),
                currency = VALUES(currency),
                is_active = VALUES(is_active)"
        );

        $stmt->execute([
            'project_id' => $projectId,
            'customer_type' => $customerType,
            'price' => $price,
            'currency' => $currency,
            'is_active' => $isActive
        ]);

        /*
         * Retrieve saved pricing.
         */

        $savedStmt = $pdo->prepare(
            'SELECT
                id,
                project_id,
                customer_type,
                price,
                currency,
                is_active,
                created_at,
                updated_at

             FROM project_pricing

             WHERE project_id = :project_id
               AND customer_type = :customer_type

             LIMIT 1'
        );

        $savedStmt->execute([
            'project_id' => $projectId,
            'customer_type' => $customerType
        ]);

        $savedPricing = $savedStmt->fetch(PDO::FETCH_ASSOC);

        project_pricing_response(200, [
            'success' => true,
            'message' => 'Institutional project pricing saved successfully.',
            'pricing' => $savedPricing
        ]);
    }


    /*
    |--------------------------------------------------------------------------
    | 9. Unknown Action
    |--------------------------------------------------------------------------
    */

    project_pricing_response(400, [
        'success' => false,
        'message' => 'Unknown pricing action.'
    ]);


} catch (Throwable $e) {

    /*
    |--------------------------------------------------------------------------
    | 10. Log Errors
    |--------------------------------------------------------------------------
    */

    error_log(
        '[Foundev Project Pricing API] '
        . get_class($e)
        . ': '
        . $e->getMessage()
        . ' in '
        . $e->getFile()
        . ':'
        . $e->getLine()
    );

    project_pricing_response(500, [
        'success' => false,
        'message' => 'A server error occurred while processing project pricing. Check the PHP error log.'
    ]);
}