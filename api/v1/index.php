<?php
/**
 * FinSmart REST API v1 - API Discovery & Health Metadata Endpoint
 *
 * GET /api/v1/index.php
 */

declare(strict_types=1);

require_once __DIR__ . '/_bootstrap.php';

api_run(static function (): never {
    api_require_get();
    $authenticated = is_logged_in();
    api_release_session_lock();

    api_json_response([
        'success' => true,
        'data'    => [
            'name'           => APP_NAME . ' REST API',
            'version'        => 'v1',
            'authentication' => 'session',
            'authenticated'  => $authenticated,
            'currency'       => APP_CURRENCY,
            'endpoints'      => [
                [
                    'method'      => 'GET',
                    'path'        => '/api/v1/index.php',
                    'auth'        => 'public',
                    'description' => 'API discovery metadata and supported endpoints.',
                ],
                [
                    'method'      => 'GET',
                    'path'        => '/api/v1/accounts.php',
                    'auth'        => 'customer_session',
                    'description' => 'Authenticated customer bank accounts and balances.',
                    'query_params' => ['account_id', 'status', 'account_type'],
                ],
                [
                    'method'      => 'GET',
                    'path'        => '/api/v1/transactions.php',
                    'auth'        => 'customer_session',
                    'description' => 'Authenticated customer transaction history with pagination and filtering.',
                    'query_params' => ['page', 'per_page', 'account_id', 'type', 'status', 'category', 'q', 'date_from', 'date_to'],
                ],
                [
                    'method'      => 'GET',
                    'path'        => '/api/v1/dashboard.php',
                    'auth'        => 'customer_session',
                    'description' => 'Authenticated customer dashboard financial summary, cashflow, budgets, goals, and recent activity.',
                    'query_params' => ['expense_month'],
                ],
            ],
        ],
    ], 200);
});
