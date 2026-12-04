<?php
/**
 * FinSmart REST API v1 - Customer Fund Transfer Endpoint
 *
 * POST /api/v1/transactions/transfer.php
 * Headers: Content-Type: application/json, X-CSRF-Token, [Idempotency-Key]
 * Body: { "from_account_id": 1, "to_account_number": "FS1000002001", "amount": 100.00, "category": "Others", "description": "..." }
 */

declare(strict_types=1);

require_once __DIR__ . '/_common.php';

api_txn_handle_post('transfer', static function (array $body): array {
    if (!isset($body['from_account_id'])) {
        api_error(422, 'VALIDATION_ERROR', "Field 'from_account_id' is required.");
    }
    $fromAccountId   = api_validate_int($body['from_account_id'], 'from_account_id', 1);
    $toAccountNumber = strtoupper(api_txn_validate_string($body['to_account_number'] ?? null, 'to_account_number', true, 24));
    $amount          = api_txn_validate_amount($body['amount'] ?? null);
    $category        = api_txn_validate_category($body['category'] ?? null, 'Others');

    $hasDesc     = array_key_exists('description', $body) && $body['description'] !== null;
    $description = $hasDesc ? api_txn_validate_string($body['description'], 'description', false, 255) : 'Fund Transfer';

    return [
        'from_account_id'   => $fromAccountId,
        'to_account_number' => $toAccountNumber,
        'amount'            => $amount,
        'category'          => $category,
        'description'       => $description,
    ];
});
