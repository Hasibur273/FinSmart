<?php
/**
 * FinSmart REST API v1 - Customer Scheduled Transfers Endpoint
 *
 * GET    /api/v1/scheduled-transfers.php            (list or ?id=<id> details)
 * POST   /api/v1/scheduled-transfers.php            (create scheduled transfer)
 * PATCH  /api/v1/scheduled-transfers.php?id=<id>    (pause/resume recurring or cancel pending)
 * DELETE /api/v1/scheduled-transfers.php?id=<id>    (delete only cancelled/failed/completed)
 */

declare(strict_types=1);

require_once __DIR__ . '/_bootstrap.php';

/**
 * Format a scheduled_transfers row cleanly without exposing sensitive recipient data.
 *
 * @param array<string, mixed> $row
 * @return array<string, mixed>
 */
function api_format_scheduled(array $row): array
{
    $amount = round((float)$row['amount'], 2);

    return [
        'id'                    => (int)$row['id'],
        'from_account_id'       => (int)$row['from_account_id'],
        'from_account_number'   => (string)$row['from_account_number'],
        'to_account_id'         => (int)$row['to_account_id'],
        'to_account_number'     => (string)$row['to_account_number'],
        'to_account_type'       => (string)$row['to_account_type'],
        'recipient_name'        => (string)$row['recipient_name'],
        'amount'                => $amount,
        'formatted_amount'      => format_bdt($amount),
        'category'              => (string)$row['category'],
        'frequency'             => (string)$row['frequency'],
        'description'           => $row['description'] !== null ? (string)$row['description'] : null,
        'next_run_date'         => (string)$row['next_run_date'],
        'last_run_at'           => $row['last_run_at'] !== null ? (string)$row['last_run_at'] : null,
        'status'                => (string)$row['status'],
        'failure_reason'        => $row['failure_reason'] !== null ? (string)$row['failure_reason'] : null,
        'created_at'            => (string)$row['created_at'],
    ];
}

api_run(static function (): never {
    $allowedCategories  = ['Food', 'Bills', 'Education', 'Shopping', 'Others'];
    $allowedFrequencies = ['once', 'daily', 'weekly', 'monthly', 'yearly'];

    api_dispatch_methods([
        'GET' => static function (): never {
            $pdo    = api_get_db();
            $user   = api_require_customer($pdo);
            $userId = (int)$user['id'];

            $rawId = $_GET['id'] ?? null;
            if ($rawId !== null && trim((string)$rawId) !== '') {
                $schedId = api_validate_int($rawId, 'id', 1);
                $stmt    = $pdo->prepare(
                    'SELECT s.*,
                            fa.account_number AS from_account_number,
                            ta.account_number AS to_account_number,
                            ta.account_type AS to_account_type,
                            ru.full_name AS recipient_name
                     FROM scheduled_transfers s
                     JOIN accounts fa ON fa.id = s.from_account_id
                     JOIN accounts ta ON ta.id = s.to_account_id
                     JOIN users ru ON ru.id = ta.user_id
                     WHERE s.id = ? AND s.user_id = ?
                     LIMIT 1'
                );
                $stmt->execute([$schedId, $userId]);
                $row = $stmt->fetch();

                if (!$row) {
                    api_error(404, 'SCHEDULE_NOT_FOUND', 'Scheduled transfer not found or unauthorized.');
                }

                api_success(['scheduled_transfer' => api_format_scheduled($row)], 200);
            }

            $filterStatus = api_validate_enum(
                isset($_GET['status']) ? (string)$_GET['status'] : null,
                'status',
                ['all', 'active', 'paused', 'completed', 'cancelled', 'failed']
            ) ?? 'all';

            $whereSql = 'WHERE s.user_id = ?';
            $params   = [$userId];
            if ($filterStatus !== 'all') {
                $whereSql .= ' AND s.status = ?';
                $params[]  = $filterStatus;
            }

            $stmt = $pdo->prepare(
                "SELECT s.*,
                        fa.account_number AS from_account_number,
                        ta.account_number AS to_account_number,
                        ta.account_type AS to_account_type,
                        ru.full_name AS recipient_name
                 FROM scheduled_transfers s
                 JOIN accounts fa ON fa.id = s.from_account_id
                 JOIN accounts ta ON ta.id = s.to_account_id
                 JOIN users ru ON ru.id = ta.user_id
                 {$whereSql}
                 ORDER BY
                   CASE WHEN s.status = 'active' THEN 0 WHEN s.status = 'paused' THEN 1 ELSE 2 END,
                   s.next_run_date ASC,
                   s.id DESC"
            );
            $stmt->execute($params);
            $schedules = array_map('api_format_scheduled', $stmt->fetchAll());

            $summaryStmt = $pdo->prepare(
                'SELECT status, COUNT(*) AS cnt, COALESCE(SUM(amount), 0) AS total_amt
                 FROM scheduled_transfers
                 WHERE user_id = ?
                 GROUP BY status'
            );
            $summaryStmt->execute([$userId]);
            $statusCounts  = ['active' => 0, 'paused' => 0, 'completed' => 0, 'cancelled' => 0, 'failed' => 0];
            $pendingAmount = 0.0;
            foreach ($summaryStmt->fetchAll() as $sr) {
                $st = (string)$sr['status'];
                if (array_key_exists($st, $statusCounts)) {
                    $statusCounts[$st] = (int)$sr['cnt'];
                }
                if ($st === 'active') {
                    $pendingAmount = round((float)$sr['total_amt'], 2);
                }
            }

            api_success([
                'summary' => [
                    'status_counts'  => $statusCounts,
                    'pending_amount' => $pendingAmount,
                ],
                'scheduled_transfers' => $schedules,
            ], 200);
        },

        'POST' => static function () use ($allowedCategories, $allowedFrequencies): never {
            $pdo    = api_get_db();
            $user   = api_require_customer($pdo);
            $userId = (int)$user['id'];
            api_require_csrf();

            $body            = api_parse_json_body(true);
            $today           = date('Y-m-d');
            $fromAccountId   = isset($body['from_account_id']) ? api_validate_int($body['from_account_id'], 'from_account_id', 1) : 0;
            $toAccountNumber = is_string($body['to_account_number'] ?? null) ? strtoupper(trim($body['to_account_number'])) : '';
            $rawAmount       = $body['amount'] ?? 0;
            $amount          = is_numeric($rawAmount) ? round((float)$rawAmount, 2) : 0.0;

            $rawCategory = $body['category'] ?? 'Bills';
            $category    = is_string($rawCategory) && in_array(trim($rawCategory), $allowedCategories, true)
                ? trim($rawCategory)
                : 'Bills';

            $rawFrequency = $body['frequency'] ?? 'once';
            $frequency    = is_string($rawFrequency) ? trim($rawFrequency) : '';
            if (!in_array($frequency, $allowedFrequencies, true)) {
                api_error(422, 'VALIDATION_ERROR', 'Invalid schedule frequency selected.');
            }

            $nextRunDate = array_key_exists('next_run_date', $body) && $body['next_run_date'] !== null
                ? (api_validate_date(is_string($body['next_run_date']) ? $body['next_run_date'] : 'invalid', 'next_run_date') ?? $today)
                : $today;

            if ($nextRunDate < $today) {
                api_error(422, 'VALIDATION_ERROR', 'Please choose today or a valid future transfer date.');
            }
            if ($amount <= 0 || $amount > 1000000) {
                api_error(422, 'VALIDATION_ERROR', 'Transfer amount must be greater than 0 BDT (up to 1,000,000.00 BDT).');
            }
            if ($toAccountNumber === '') {
                api_error(422, 'VALIDATION_ERROR', "Field 'to_account_number' is required.");
            }

            $rawDesc   = is_string($body['description'] ?? null) ? trim($body['description']) : '';
            $cleanDesc = $rawDesc !== '' ? mb_substr($rawDesc, 0, 255) : 'Scheduled Bank Transfer';

            $srcCheck = $pdo->prepare(
                "SELECT a.id, a.account_number, a.balance
                 FROM accounts a
                 JOIN users u ON u.id = a.user_id
                 WHERE a.id = ? AND a.user_id = ?
                   AND a.approval_status = 'approved' AND a.status = 'active'
                   AND u.approval_status = 'approved' AND u.account_status = 'active'
                 LIMIT 1"
            );
            $srcCheck->execute([$fromAccountId, $userId]);
            $srcAcc = $srcCheck->fetch();
            if (!$srcAcc) {
                api_error(404, 'ACCOUNT_NOT_FOUND', 'Unauthorized or inactive source account selected.');
            }

            $dstCheck = $pdo->prepare(
                "SELECT a.id, a.account_number, u.full_name
                 FROM accounts a
                 JOIN users u ON u.id = a.user_id
                 WHERE a.account_number = ?
                   AND a.approval_status = 'approved' AND a.status = 'active'
                   AND u.approval_status = 'approved' AND u.account_status = 'active'
                 LIMIT 1"
            );
            $dstCheck->execute([$toAccountNumber]);
            $dstAcc = $dstCheck->fetch();
            if (!$dstAcc) {
                api_error(404, 'RECIPIENT_NOT_FOUND', 'Recipient account was not found or is not approved and active.');
            }

            if ((int)$srcAcc['id'] === (int)$dstAcc['id']) {
                api_error(422, 'SELF_TRANSFER_NOT_ALLOWED', 'Self-transfer to the same account is not allowed. Source and recipient accounts must be different.');
            }

            $pdo->prepare(
                'INSERT INTO scheduled_transfers (user_id, from_account_id, to_account_id, amount, category, frequency, description, next_run_date, status)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
            )->execute([
                $userId,
                (int)$srcAcc['id'],
                (int)$dstAcc['id'],
                $amount,
                $category,
                $frequency,
                $cleanDesc,
                $nextRunDate,
                'active',
            ]);

            $newId = (int)$pdo->lastInsertId();
            log_audit(
                $pdo,
                $userId,
                'SCHEDULE_CREATED',
                "Scheduled {$frequency} transfer of " . format_bdt($amount) . " to {$dstAcc['account_number']} for {$nextRunDate}"
            );

            $fetchStmt = $pdo->prepare(
                'SELECT s.*,
                        fa.account_number AS from_account_number,
                        ta.account_number AS to_account_number,
                        ta.account_type AS to_account_type,
                        ru.full_name AS recipient_name
                 FROM scheduled_transfers s
                 JOIN accounts fa ON fa.id = s.from_account_id
                 JOIN accounts ta ON ta.id = s.to_account_id
                 JOIN users ru ON ru.id = ta.user_id
                 WHERE s.id = ? AND s.user_id = ? LIMIT 1'
            );
            $fetchStmt->execute([$newId, $userId]);

            api_success([
                'scheduled_transfer'        => api_format_scheduled($fetchStmt->fetch()),
                'insufficient_balance_note' => (float)$srcAcc['balance'] < $amount,
            ], 201);
        },

        'PATCH' => static function (): never {
            $pdo    = api_get_db();
            $user   = api_require_customer($pdo);
            $userId = (int)$user['id'];
            api_require_csrf();

            $body    = api_parse_json_body(true);
            $rawId   = $_GET['id'] ?? ($body['id'] ?? null);
            $schedId = api_validate_int($rawId, 'id', 1);

            $newStatus = api_validate_enum(
                is_string($body['status'] ?? null) ? $body['status'] : null,
                'status',
                ['active', 'paused', 'cancelled']
            );
            if ($newStatus === null) {
                api_error(422, 'VALIDATION_ERROR', "Field 'status' is required (active, paused, or cancelled).");
            }

            $existing = api_require_owned_resource(
                $pdo,
                'scheduled_transfers',
                $schedId,
                $userId,
                ['id', 'frequency', 'status'],
                'SCHEDULE_NOT_FOUND',
                'Scheduled transfer not found or unauthorized.'
            );

            if ($newStatus === 'cancelled') {
                if (!in_array($existing['status'], ['active', 'paused'], true)) {
                    api_error(409, 'INVALID_STATUS_TRANSITION', 'Only pending scheduled transfers you own can be cancelled.');
                }
                $pdo->prepare("UPDATE scheduled_transfers SET status = 'cancelled' WHERE id = ? AND user_id = ?")
                    ->execute([$schedId, $userId]);
                log_audit($pdo, $userId, 'SCHEDULE_CANCELLED', "Cancelled scheduled transfer #{$schedId}");
            } else {
                if ($existing['frequency'] === 'once' || !in_array($existing['status'], ['active', 'paused'], true)) {
                    api_error(409, 'INVALID_STATUS_TRANSITION', 'Only active or paused recurring transfers can be paused or resumed.');
                }
                $pdo->prepare('UPDATE scheduled_transfers SET status = ? WHERE id = ? AND user_id = ?')
                    ->execute([$newStatus, $schedId, $userId]);
            }

            $fetchStmt = $pdo->prepare(
                'SELECT s.*,
                        fa.account_number AS from_account_number,
                        ta.account_number AS to_account_number,
                        ta.account_type AS to_account_type,
                        ru.full_name AS recipient_name
                 FROM scheduled_transfers s
                 JOIN accounts fa ON fa.id = s.from_account_id
                 JOIN accounts ta ON ta.id = s.to_account_id
                 JOIN users ru ON ru.id = ta.user_id
                 WHERE s.id = ? AND s.user_id = ? LIMIT 1'
            );
            $fetchStmt->execute([$schedId, $userId]);

            api_success(['scheduled_transfer' => api_format_scheduled($fetchStmt->fetch())], 200);
        },

        'DELETE' => static function (): never {
            $pdo    = api_get_db();
            $user   = api_require_customer($pdo);
            $userId = (int)$user['id'];
            api_require_csrf();

            $body    = api_parse_json_body(false);
            $rawId   = $_GET['id'] ?? ($body['id'] ?? null);
            $schedId = api_validate_int($rawId, 'id', 1);

            $existing = api_require_owned_resource(
                $pdo,
                'scheduled_transfers',
                $schedId,
                $userId,
                ['id', 'status'],
                'SCHEDULE_NOT_FOUND',
                'Scheduled transfer not found or unauthorized.'
            );

            if (!in_array($existing['status'], ['cancelled', 'failed', 'completed'], true)) {
                api_error(409, 'SCHEDULE_STILL_ACTIVE', 'Cancel a pending scheduled transfer before removing it from history.');
            }

            $pdo->prepare('DELETE FROM scheduled_transfers WHERE id = ? AND user_id = ?')
                ->execute([$schedId, $userId]);

            api_success(['message' => 'Scheduled transfer record removed.', 'deleted_id' => $schedId], 200);
        },
    ]);
});
