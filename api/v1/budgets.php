<?php
/**
 * FinSmart REST API v1 - Customer Monthly Budgets Endpoint
 *
 * GET    /api/v1/budgets.php            (list & guard summary for ?month=YYYY-MM, or ?id=<id>)
 * POST   /api/v1/budgets.php            (create or upsert monthly category budget)
 * PUT    /api/v1/budgets.php?id=<id>    (update budget_limit)
 * PATCH  /api/v1/budgets.php?id=<id>    (update budget_limit)
 * DELETE /api/v1/budgets.php?id=<id>    (delete owned budget)
 */

declare(strict_types=1);

require_once __DIR__ . '/_bootstrap.php';
require_once __DIR__ . '/../../includes/monthly_budget_module.php';

/**
 * Validate YYYY-MM month format strictly for API requests.
 */
function api_validate_budget_month(mixed $raw, string $default): string
{
    if ($raw === null || trim((string)$raw) === '') {
        return $default;
    }
    if (!is_string($raw)) {
        api_error(400, 'INVALID_PARAMETER', "Parameter 'month' must be in YYYY-MM format.");
    }
    $clean = trim($raw);
    if (!preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $clean)) {
        api_error(400, 'INVALID_PARAMETER', "Parameter 'month' must be in YYYY-MM format.");
    }
    return $clean;
}

api_run(static function (): never {
    api_dispatch_methods([
        'GET' => static function (): never {
            $pdo    = api_get_db();
            $user   = api_require_customer($pdo);
            $userId = (int)$user['id'];

            $rawId = $_GET['id'] ?? null;
            if ($rawId !== null && trim((string)$rawId) !== '') {
                $budgetId = api_validate_int($rawId, 'id', 1);
                $own      = api_require_owned_resource(
                    $pdo,
                    'monthly_budgets',
                    $budgetId,
                    $userId,
                    ['id', 'category', 'budget_month'],
                    'BUDGET_NOT_FOUND',
                    'Monthly budget rule not found or unauthorized.'
                );
                $guard = get_monthly_budget_guard_data($pdo, $userId, (string)$own['budget_month']);
                foreach ($guard['rows'] as $row) {
                    if ((int)$row['id'] === $budgetId) {
                        api_success(['budget' => $row], 200);
                    }
                }
                api_error(404, 'BUDGET_NOT_FOUND', 'Monthly budget rule not found.');
            }

            $selectedMonth = api_validate_budget_month($_GET['month'] ?? null, date('Y-m'));
            $guard         = get_monthly_budget_guard_data($pdo, $userId, $selectedMonth);

            api_success([
                'month'                => $guard['month'],
                'month_label'          => $guard['month_label'],
                'total_budget'         => $guard['total_budget'],
                'total_expense'        => $guard['total_expense'],
                'total_remaining'      => $guard['total_remaining'],
                'spending_by_category' => $guard['spending_by_category'],
                'count_by_category'    => $guard['count_by_category'],
                'budgets'              => $guard['rows'],
                'warnings'             => $guard['warnings'],
                'exceeded'             => $guard['exceeded'],
            ], 200);
        },

        'POST' => static function (): never {
            $pdo    = api_get_db();
            $user   = api_require_customer($pdo);
            $userId = (int)$user['id'];
            api_require_csrf();

            $body = api_parse_json_body(true);

            $rawCategory = $body['category'] ?? null;
            if (!is_string($rawCategory) || !in_array(trim($rawCategory), BUDGET_CATEGORIES, true)) {
                api_error(
                    422,
                    'VALIDATION_ERROR',
                    'Invalid budget category. Allowed: ' . implode(', ', BUDGET_CATEGORIES) . '.'
                );
            }
            $category      = trim($rawCategory);
            $selectedMonth = api_validate_budget_month($body['budget_month'] ?? null, date('Y-m'));
            $rawLimit      = $body['budget_limit'] ?? 0;
            $limit         = is_numeric($rawLimit) ? round((float)$rawLimit, 2) : 0.0;

            if ($limit <= 0 || $limit > 100000000) {
                api_error(422, 'VALIDATION_ERROR', 'Please provide a positive monthly budget limit in BDT.');
            }

            $existsStmt = $pdo->prepare(
                'SELECT id FROM monthly_budgets WHERE user_id = ? AND category = ? AND budget_month = ? LIMIT 1'
            );
            $existsStmt->execute([$userId, $category, $selectedMonth]);
            $alreadyExists = (bool)$existsStmt->fetch();

            $stmt = $pdo->prepare(
                'INSERT INTO monthly_budgets (user_id, category, budget_month, budget_limit)
                 VALUES (?, ?, ?, ?)
                 ON DUPLICATE KEY UPDATE budget_limit = VALUES(budget_limit)'
            );
            $stmt->execute([$userId, $category, $selectedMonth, $limit]);

            log_audit($pdo, $userId, 'BUDGET_SAVED', "Set {$category} ({$selectedMonth}) budget to " . format_bdt($limit));

            $guard   = get_monthly_budget_guard_data($pdo, $userId, $selectedMonth);
            $matched = null;
            foreach ($guard['rows'] as $row) {
                if ($row['category'] === $category) {
                    $matched = $row;
                    break;
                }
            }

            api_success(['budget' => $matched], $alreadyExists ? 200 : 201);
        },

        'PUT' => static function (): never {
            $pdo    = api_get_db();
            $user   = api_require_customer($pdo);
            $userId = (int)$user['id'];
            api_require_csrf();

            $body     = api_parse_json_body(true);
            $rawId    = $_GET['id'] ?? ($body['id'] ?? null);
            $budgetId = api_validate_int($rawId, 'id', 1);

            $existing = api_require_owned_resource(
                $pdo,
                'monthly_budgets',
                $budgetId,
                $userId,
                ['id', 'category', 'budget_month'],
                'BUDGET_NOT_FOUND',
                'Budget rule not found or unauthorized.'
            );

            $rawLimit = $body['budget_limit'] ?? 0;
            $limit    = is_numeric($rawLimit) ? round((float)$rawLimit, 2) : 0.0;
            if ($limit <= 0 || $limit > 100000000) {
                api_error(422, 'VALIDATION_ERROR', 'Please provide a positive monthly budget limit in BDT.');
            }

            $pdo->prepare('UPDATE monthly_budgets SET budget_limit = ? WHERE id = ? AND user_id = ?')
                ->execute([$limit, $budgetId, $userId]);

            log_audit(
                $pdo,
                $userId,
                'BUDGET_UPDATED',
                "Updated {$existing['category']} ({$existing['budget_month']}) budget to " . format_bdt($limit)
            );

            $guard   = get_monthly_budget_guard_data($pdo, $userId, (string)$existing['budget_month']);
            $matched = null;
            foreach ($guard['rows'] as $row) {
                if ((int)$row['id'] === $budgetId) {
                    $matched = $row;
                    break;
                }
            }

            api_success(['budget' => $matched], 200);
        },

        'PATCH' => static function (): never {
            $pdo    = api_get_db();
            $user   = api_require_customer($pdo);
            $userId = (int)$user['id'];
            api_require_csrf();

            $body     = api_parse_json_body(true);
            $rawId    = $_GET['id'] ?? ($body['id'] ?? null);
            $budgetId = api_validate_int($rawId, 'id', 1);

            $existing = api_require_owned_resource(
                $pdo,
                'monthly_budgets',
                $budgetId,
                $userId,
                ['id', 'category', 'budget_month'],
                'BUDGET_NOT_FOUND',
                'Budget rule not found or unauthorized.'
            );

            $rawLimit = $body['budget_limit'] ?? 0;
            $limit    = is_numeric($rawLimit) ? round((float)$rawLimit, 2) : 0.0;
            if ($limit <= 0 || $limit > 100000000) {
                api_error(422, 'VALIDATION_ERROR', 'Please provide a positive monthly budget limit in BDT.');
            }

            $pdo->prepare('UPDATE monthly_budgets SET budget_limit = ? WHERE id = ? AND user_id = ?')
                ->execute([$limit, $budgetId, $userId]);

            log_audit(
                $pdo,
                $userId,
                'BUDGET_UPDATED',
                "Updated {$existing['category']} ({$existing['budget_month']}) budget to " . format_bdt($limit)
            );

            $guard   = get_monthly_budget_guard_data($pdo, $userId, (string)$existing['budget_month']);
            $matched = null;
            foreach ($guard['rows'] as $row) {
                if ((int)$row['id'] === $budgetId) {
                    $matched = $row;
                    break;
                }
            }

            api_success(['budget' => $matched], 200);
        },

        'DELETE' => static function (): never {
            $pdo    = api_get_db();
            $user   = api_require_customer($pdo);
            $userId = (int)$user['id'];
            api_require_csrf();

            $body     = api_parse_json_body(false);
            $rawId    = $_GET['id'] ?? ($body['id'] ?? null);
            $budgetId = api_validate_int($rawId, 'id', 1);

            $del = $pdo->prepare('DELETE FROM monthly_budgets WHERE id = ? AND user_id = ?');
            $del->execute([$budgetId, $userId]);

            if ($del->rowCount() === 0) {
                api_error(404, 'BUDGET_NOT_FOUND', 'Budget rule not found or unauthorized.');
            }

            api_success(['message' => 'Monthly budget rule removed.', 'deleted_id' => $budgetId], 200);
        },
    ]);
});
