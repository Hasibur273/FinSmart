<?php
/**
 * FinSmart REST API v1 - Customer Smart Loans Endpoint
 *
 * GET  /api/v1/loans.php            (list owned loans or ?id=<id> details)
 * POST /api/v1/loans.php            (submit pending loan application; admin-only approval preserved)
 */

declare(strict_types=1);

require_once __DIR__ . '/_bootstrap.php';

/**
 * Format a loan row safely for JSON output.
 *
 * @param array<string, mixed> $l
 * @return array<string, mixed>
 */
function api_format_loan(array $l): array
{
    $principal = round((float)$l['principal_amount'], 2);
    $remaining = round((float)$l['remaining_balance'], 2);
    $repaid    = max(0.0, round($principal - $remaining, 2));
    $pct       = $principal > 0 ? round(($repaid / $principal) * 100, 1) : 0.0;

    return [
        'id'                 => (int)$l['id'],
        'loan_reference'     => (string)$l['loan_reference'],
        'account_id'         => (int)$l['account_id'],
        'account_number'     => isset($l['account_number']) ? (string)$l['account_number'] : null,
        'loan_type'          => (string)$l['loan_type'],
        'principal_amount'   => $principal,
        'interest_rate'      => round((float)$l['interest_rate'], 2),
        'term_months'        => (int)$l['term_months'],
        'monthly_payment'    => round((float)$l['monthly_payment'], 2),
        'remaining_balance'  => $remaining,
        'repaid_percent'     => $pct,
        'purpose'            => (string)$l['purpose'],
        'status'             => (string)$l['status'],
        'reviewed_at'        => $l['reviewed_at'] !== null ? (string)$l['reviewed_at'] : null,
        'created_at'         => (string)$l['created_at'],
    ];
}

api_run(static function (): never {
    api_dispatch_methods([
        'GET' => static function (): never {
            $pdo    = api_get_db();
            $user   = api_require_customer($pdo);
            $userId = (int)$user['id'];

            if (!finsmart_table_exists($pdo, 'loans')) {
                api_error(503, 'SERVICE_UNAVAILABLE', 'Smart Loans module is not initialized.');
            }

            $rawId = $_GET['id'] ?? null;
            if ($rawId !== null && trim((string)$rawId) !== '') {
                $loanId = api_validate_int($rawId, 'id', 1);
                $stmt   = $pdo->prepare(
                    'SELECT l.*, a.account_number
                     FROM loans l
                     JOIN accounts a ON a.id = l.account_id
                     WHERE l.id = ? AND l.user_id = ?
                     LIMIT 1'
                );
                $stmt->execute([$loanId, $userId]);
                $loan = $stmt->fetch();

                if (!$loan) {
                    api_error(404, 'LOAN_NOT_FOUND', 'Loan application not found or unauthorized.');
                }

                api_success(['loan' => api_format_loan($loan)], 200);
            }

            $stmt = $pdo->prepare(
                'SELECT l.*, a.account_number
                 FROM loans l
                 JOIN accounts a ON a.id = l.account_id
                 WHERE l.user_id = ?
                 ORDER BY l.created_at DESC, l.id DESC'
            );
            $stmt->execute([$userId]);
            $loans = array_map('api_format_loan', $stmt->fetchAll());

            api_success([
                'loan_rates' => LOAN_RATES,
                'loans'      => $loans,
            ], 200);
        },

        'POST' => static function (): never {
            $pdo    = api_get_db();
            $user   = api_require_customer($pdo);
            $userId = (int)$user['id'];
            api_require_csrf();

            if (!finsmart_table_exists($pdo, 'loans')) {
                api_error(503, 'SERVICE_UNAVAILABLE', 'Smart Loans module is not initialized.');
            }

            $body = api_parse_json_body(true);

            // Prevent customers from passing admin underwriting fields
            foreach (['status', 'reviewed_by', 'reviewed_at'] as $adminField) {
                if (array_key_exists($adminField, $body)) {
                    api_error(403, 'FORBIDDEN', "Customers cannot set '{$adminField}'. Loans require administrator underwriting.");
                }
            }

            $loanType  = is_string($body['loan_type'] ?? null) ? trim($body['loan_type']) : '';
            $accountId = isset($body['account_id']) ? api_validate_int($body['account_id'], 'account_id', 1) : 0;
            $rawPrin   = $body['principal_amount'] ?? 0;
            $principal = is_numeric($rawPrin) ? round((float)$rawPrin, 2) : 0.0;
            $term      = isset($body['term_months']) ? api_validate_int($body['term_months'], 'term_months', 6, 120) : 0;
            $purpose   = is_string($body['purpose'] ?? null) ? trim($body['purpose']) : '';

            if (!array_key_exists($loanType, LOAN_RATES)) {
                api_error(422, 'VALIDATION_ERROR', 'Invalid loan_type. Allowed: ' . implode(', ', array_keys(LOAN_RATES)) . '.');
            }
            if ($principal < 500 || $principal > 250000) {
                api_error(422, 'VALIDATION_ERROR', 'Loan amount must be between 500.00 and 250,000.00.');
            }
            if ($purpose === '') {
                api_error(422, 'VALIDATION_ERROR', 'Please state the purpose of the loan.');
            }

            $accStmt = $pdo->prepare(
                "SELECT id FROM accounts WHERE id = ? AND user_id = ? AND approval_status = 'approved' AND status = 'active' LIMIT 1"
            );
            $accStmt->execute([$accountId, $userId]);
            if (!$accStmt->fetch()) {
                api_error(404, 'ACCOUNT_NOT_FOUND', 'Valid active disbursement account not found for your profile.');
            }

            $rate = LOAN_RATES[$loanType];
            $emi  = calculate_monthly_emi($principal, $rate, $term);
            $ref  = generate_reference('LN');

            $pdo->prepare(
                'INSERT INTO loans (user_id, account_id, loan_reference, loan_type, principal_amount, interest_rate, term_months, monthly_payment, remaining_balance, purpose, status)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
            )->execute([
                $userId,
                $accountId,
                $ref,
                $loanType,
                $principal,
                $rate,
                $term,
                $emi,
                $principal,
                mb_substr($purpose, 0, 255),
                'pending',
            ]);

            $newId = (int)$pdo->lastInsertId();
            create_notification(
                $pdo,
                $userId,
                'Loan Application Submitted',
                "Loan {$ref} for " . format_currency($principal) . ' is pending underwriting review.',
                'info'
            );
            log_audit($pdo, $userId, 'LOAN_APPLIED', "Applied for {$loanType} loan {$ref} ($" . number_format($principal, 2) . ')');

            $fetchStmt = $pdo->prepare(
                'SELECT l.*, a.account_number
                 FROM loans l
                 JOIN accounts a ON a.id = l.account_id
                 WHERE l.id = ? AND l.user_id = ? LIMIT 1'
            );
            $fetchStmt->execute([$newId, $userId]);

            api_success(['loan' => api_format_loan($fetchStmt->fetch())], 201);
        },
    ]);
});
