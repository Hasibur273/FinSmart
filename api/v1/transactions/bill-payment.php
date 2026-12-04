<?php
/**
 * FinSmart REST API v1 - Customer Utility Bill Payment Endpoint
 *
 * POST /api/v1/transactions/bill-payment.php
 * Headers: Content-Type: application/json, X-CSRF-Token, [Idempotency-Key]
 * Body: { "account_id": 1, "biller_name": "DESCO Electricity", "amount": 120.00, "category": "Bills", "description": "..." }
 */

declare(strict_types=1);

require_once __DIR__ . '/_common.php';

api_txn_handle_post('bill_payment', static function (array $body): array {
    if (!isset($body['account_id'])) {
        api_error(422, 'VALIDATION_ERROR', "Field 'account_id' is required.");
    }
    $accountId   = api_validate_int($body['account_id'], 'account_id', 1);
    $billerName  = api_txn_validate_string($body['biller_name'] ?? null, 'biller_name', true, 120);
    $amount      = api_txn_validate_amount($body['amount'] ?? null);
    $category    = api_txn_validate_category($body['category'] ?? null, 'Bills');
    $description = api_txn_validate_string($body['description'] ?? null, 'description', false, 180);

    return [
        'account_id'  => $accountId,
        'biller_name' => $billerName,
        'amount'      => $amount,
        'category'    => $category,
        'description' => $description,
    ];
});
