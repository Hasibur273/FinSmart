<?php
/**
 * FinSmart REST API v1 - Customer Withdrawal Endpoint
 *
 * POST /api/v1/transactions/withdraw.php
 * Headers: Content-Type: application/json, X-CSRF-Token, [Idempotency-Key]
 * Body: { "account_id": 1, "amount": 250.00, "category": "Others", "description": "..." }
 */

declare(strict_types=1);

require_once __DIR__ . '/_common.php';

api_txn_handle_post('withdrawal', static function (array $body): array {
    if (!isset($body['account_id'])) {
        api_error(422, 'VALIDATION_ERROR', "Field 'account_id' is required.");
    }
    $accountId   = api_validate_int($body['account_id'], 'account_id', 1);
    $amount      = api_txn_validate_amount($body['amount'] ?? null);
    $category    = api_txn_validate_category($body['category'] ?? null, 'Others');
    $description = api_txn_validate_string($body['description'] ?? null, 'description', false, 255);

    return [
        'account_id'  => $accountId,
        'amount'      => $amount,
        'category'    => $category,
        'description' => $description,
    ];
});
