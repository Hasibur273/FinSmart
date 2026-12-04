<?php
/**
 * FinSmart REST API v1 - Customer Savings Goals Endpoint
 *
 * GET    /api/v1/goals.php            (list, or ?id=<goal_id> for details)
 * POST   /api/v1/goals.php            (create goal)
 * PUT    /api/v1/goals.php?id=<id>    (update goal)
 * PATCH  /api/v1/goals.php?id=<id>    (partial update goal or add_savings)
 * DELETE /api/v1/goals.php?id=<id>    (delete owned goal)
 */

declare(strict_types=1);

require_once __DIR__ . '/_bootstrap.php';

/**
 * Format a savings_goals row cleanly for JSON output.
 *
 * @param array<string, mixed> $g
 * @return array<string, mixed>
 */
function api_format_goal(array $g): array
{
    $target    = round((float)$g['target_amount'], 2);
    $current   = round((float)$g['current_amount'], 2);
    $remaining = max(0.0, round($target - $current, 2));
    $pct       = $target > 0 ? min(100.0, round(($current / $target) * 100, 1)) : 0.0;

    return [
        'id'               => (int)$g['id'],
        'account_id'       => (int)$g['account_id'],
        'account_number'   => isset($g['account_number']) ? (string)$g['account_number'] : null,
        'account_type'     => isset($g['account_type']) ? (string)$g['account_type'] : null,
        'goal_name'        => (string)$g['goal_name'],
        'target_amount'    => $target,
        'current_amount'   => $current,
        'remaining_amount' => $remaining,
        'progress_percent' => $pct,
        'target_date'      => $g['target_date'] !== null ? (string)$g['target_date'] : null,
        'status'           => (string)$g['status'],
        'created_at'       => (string)$g['created_at'],
    ];
}

api_run(static function (): never {
    api_dispatch_methods([
        'GET' => static function (): never {
            $pdo    = api_get_db();
            $user   = api_require_customer($pdo);
            $userId = (int)$user['id'];

            $rawId = $_GET['id'] ?? null;
            if ($rawId !== null && trim((string)$rawId) !== '') {
                $goalId = api_validate_int($rawId, 'id', 1);
                $stmt   = $pdo->prepare(
                    'SELECT g.*, a.account_number, a.account_type
                     FROM savings_goals g
                     JOIN accounts a ON a.id = g.account_id
                     WHERE g.id = ? AND g.user_id = ?
                     LIMIT 1'
                );
                $stmt->execute([$goalId, $userId]);
                $goal = $stmt->fetch();

                if (!$goal) {
                    api_error(404, 'GOAL_NOT_FOUND', 'Savings goal not found or unauthorized.');
                }

                api_success(['goal' => api_format_goal($goal)], 200);
            }

            $stmt = $pdo->prepare(
                "SELECT g.*, a.account_number, a.account_type
                 FROM savings_goals g
                 JOIN accounts a ON a.id = g.account_id
                 WHERE g.user_id = ?
                 ORDER BY FIELD(g.status, 'active', 'paused', 'completed', 'cancelled'), g.created_at DESC, g.id DESC"
            );
            $stmt->execute([$userId]);
            $rows  = $stmt->fetchAll();
            $goals = array_map('api_format_goal', $rows);

            $completedCount = 0;
            $activeCount    = 0;
            $totalSaved     = 0.0;
            foreach ($goals as $item) {
                $totalSaved += $item['current_amount'];
                if ($item['status'] === 'completed' || $item['current_amount'] >= $item['target_amount']) {
                    $completedCount++;
                } else {
                    $activeCount++;
                }
            }

            api_success([
                'summary' => [
                    'total_goals'     => count($goals),
                    'active_goals'    => $activeCount,
                    'completed_goals' => $completedCount,
                    'total_saved'     => round($totalSaved, 2),
                ],
                'goals' => $goals,
            ], 200);
        },

        'POST' => static function (): never {
            $pdo    = api_get_db();
            $user   = api_require_customer($pdo);
            $userId = (int)$user['id'];
            api_require_csrf();

            $body       = api_parse_json_body(true);
            $goalName   = is_string($body['goal_name'] ?? null) ? trim($body['goal_name']) : '';
            $accountId  = isset($body['account_id']) ? api_validate_int($body['account_id'], 'account_id', 1) : 0;
            $rawTarget  = $body['target_amount'] ?? 0;
            $targetAmt  = is_numeric($rawTarget) ? round((float)$rawTarget, 2) : 0.0;
            $targetDate = array_key_exists('target_date', $body) && $body['target_date'] !== null
                ? api_validate_date(is_string($body['target_date']) ? $body['target_date'] : 'invalid', 'target_date')
                : null;

            if (mb_strlen($goalName) < 2) {
                api_error(422, 'VALIDATION_ERROR', 'Goal name must be at least 2 characters.');
            }
            if ($targetAmt <= 0 || $targetAmt > 100000000) {
                api_error(422, 'VALIDATION_ERROR', 'Target amount must be positive (up to 100,000,000.00).');
            }

            $accStmt = $pdo->prepare(
                "SELECT id FROM accounts WHERE id = ? AND user_id = ? AND approval_status = 'approved' LIMIT 1"
            );
            $accStmt->execute([$accountId, $userId]);
            if (!$accStmt->fetch()) {
                api_error(404, 'ACCOUNT_NOT_FOUND', 'Valid approved account not found for your profile.');
            }

            $cleanName = mb_substr($goalName, 0, 120);
            $pdo->prepare(
                'INSERT INTO savings_goals (user_id, account_id, goal_name, target_amount, current_amount, target_date, status)
                 VALUES (?, ?, ?, ?, 0.00, ?, ?)'
            )->execute([$userId, $accountId, $cleanName, $targetAmt, $targetDate, 'active']);

            $newId = (int)$pdo->lastInsertId();
            log_audit($pdo, $userId, 'GOAL_CREATED', "Created savings goal '{$cleanName}' target " . format_bdt($targetAmt));

            $fetchStmt = $pdo->prepare(
                'SELECT g.*, a.account_number, a.account_type
                 FROM savings_goals g
                 JOIN accounts a ON a.id = g.account_id
                 WHERE g.id = ? AND g.user_id = ? LIMIT 1'
            );
            $fetchStmt->execute([$newId, $userId]);
            $created = $fetchStmt->fetch();

            api_success(['goal' => api_format_goal($created)], 201);
        },

        'PUT' => static function (): never {
            $pdo    = api_get_db();
            $user   = api_require_customer($pdo);
            $userId = (int)$user['id'];
            api_require_csrf();

            $body   = api_parse_json_body(true);
            $rawId  = $_GET['id'] ?? ($body['id'] ?? null);
            $goalId = api_validate_int($rawId, 'id', 1);

            $gStmt = $pdo->prepare('SELECT * FROM savings_goals WHERE id = ? AND user_id = ? LIMIT 1');
            $gStmt->execute([$goalId, $userId]);
            $goal = $gStmt->fetch();
            if (!$goal) {
                api_error(404, 'GOAL_NOT_FOUND', 'Savings goal not found or unauthorized.');
            }

            $goalName   = is_string($body['goal_name'] ?? null) ? trim($body['goal_name']) : '';
            $accountId  = isset($body['account_id']) ? api_validate_int($body['account_id'], 'account_id', 1) : 0;
            $rawTarget  = $body['target_amount'] ?? 0;
            $targetAmt  = is_numeric($rawTarget) ? round((float)$rawTarget, 2) : 0.0;
            $targetDate = array_key_exists('target_date', $body) && $body['target_date'] !== null
                ? api_validate_date(is_string($body['target_date']) ? $body['target_date'] : 'invalid', 'target_date')
                : null;

            if (mb_strlen($goalName) < 2 || $targetAmt <= 0 || $targetAmt > 100000000) {
                api_error(422, 'VALIDATION_ERROR', 'Please provide valid goal details (goal_name >= 2 chars, positive target_amount).');
            }

            $accStmt = $pdo->prepare(
                "SELECT id FROM accounts WHERE id = ? AND user_id = ? AND approval_status = 'approved' LIMIT 1"
            );
            $accStmt->execute([$accountId, $userId]);
            if (!$accStmt->fetch()) {
                api_error(404, 'ACCOUNT_NOT_FOUND', 'Valid approved account not found for your profile.');
            }

            $cleanName  = mb_substr($goalName, 0, 120);
            $currentAmt = (float)$goal['current_amount'];
            $newStatus  = $currentAmt >= $targetAmt ? 'completed' : 'active';

            $pdo->prepare(
                'UPDATE savings_goals
                 SET goal_name = ?, account_id = ?, target_amount = ?, target_date = ?, status = ?
                 WHERE id = ? AND user_id = ?'
            )->execute([$cleanName, $accountId, $targetAmt, $targetDate, $newStatus, $goalId, $userId]);

            log_audit($pdo, $userId, 'GOAL_UPDATED', "Updated savings goal #{$goalId} ('{$cleanName}')");

            $fetchStmt = $pdo->prepare(
                'SELECT g.*, a.account_number, a.account_type
                 FROM savings_goals g
                 JOIN accounts a ON a.id = g.account_id
                 WHERE g.id = ? AND g.user_id = ? LIMIT 1'
            );
            $fetchStmt->execute([$goalId, $userId]);

            api_success(['goal' => api_format_goal($fetchStmt->fetch())], 200);
        },

        'PATCH' => static function (): never {
            $pdo    = api_get_db();
            $user   = api_require_customer($pdo);
            $userId = (int)$user['id'];
            api_require_csrf();

            $body   = api_parse_json_body(true);
            $rawId  = $_GET['id'] ?? ($body['id'] ?? null);
            $goalId = api_validate_int($rawId, 'id', 1);
            $action = is_string($body['action'] ?? null) ? trim($body['action']) : 'edit_goal';

            if ($action === 'add_savings') {
                $rawAdd    = $body['amount'] ?? 0;
                $addAmount = is_numeric($rawAdd) ? round((float)$rawAdd, 2) : 0.0;
                if ($addAmount <= 0 || $addAmount > 100000000) {
                    api_error(422, 'VALIDATION_ERROR', 'Please enter a valid positive savings amount.');
                }

                try {
                    $pdo->beginTransaction();

                    $gStmt = $pdo->prepare('SELECT * FROM savings_goals WHERE id = ? AND user_id = ? FOR UPDATE');
                    $gStmt->execute([$goalId, $userId]);
                    $goal = $gStmt->fetch();
                    if (!$goal) {
                        $pdo->rollBack();
                        api_error(404, 'GOAL_NOT_FOUND', 'Savings goal not found or unauthorized.');
                    }

                    $newCurrent = round((float)$goal['current_amount'] + $addAmount, 2);
                    $targetAmt  = round((float)$goal['target_amount'], 2);
                    $newStatus  = $newCurrent >= $targetAmt ? 'completed' : 'active';

                    $pdo->prepare('UPDATE savings_goals SET current_amount = ?, status = ? WHERE id = ? AND user_id = ?')
                        ->execute([$newCurrent, $newStatus, $goalId, $userId]);

                    create_notification(
                        $pdo,
                        $userId,
                        $newStatus === 'completed' ? 'Savings Goal Completed!' : 'Savings Added to Goal',
                        'Added ' . format_bdt($addAmount) . " to '{$goal['goal_name']}'. Saved: " . format_bdt($newCurrent) . ' / ' . format_bdt($targetAmt) . '.',
                        'success'
                    );
                    log_audit($pdo, $userId, 'GOAL_SAVINGS_ADDED', 'Added ' . format_bdt($addAmount) . " to goal #{$goalId}");

                    $pdo->commit();
                } catch (Throwable $e) {
                    if ($pdo->inTransaction()) {
                        $pdo->rollBack();
                    }
                    throw $e;
                }

                $fetchStmt = $pdo->prepare(
                    'SELECT g.*, a.account_number, a.account_type
                     FROM savings_goals g
                     JOIN accounts a ON a.id = g.account_id
                     WHERE g.id = ? AND g.user_id = ? LIMIT 1'
                );
                $fetchStmt->execute([$goalId, $userId]);

                api_success(['goal' => api_format_goal($fetchStmt->fetch())], 200);
            }

            // Partial field update
            $gStmt = $pdo->prepare('SELECT * FROM savings_goals WHERE id = ? AND user_id = ? LIMIT 1');
            $gStmt->execute([$goalId, $userId]);
            $goal = $gStmt->fetch();
            if (!$goal) {
                api_error(404, 'GOAL_NOT_FOUND', 'Savings goal not found or unauthorized.');
            }

            $goalName = array_key_exists('goal_name', $body)
                ? (is_string($body['goal_name']) ? trim($body['goal_name']) : '')
                : (string)$goal['goal_name'];
            $accountId = array_key_exists('account_id', $body)
                ? api_validate_int($body['account_id'], 'account_id', 1)
                : (int)$goal['account_id'];
            $targetAmt = array_key_exists('target_amount', $body)
                ? (is_numeric($body['target_amount']) ? round((float)$body['target_amount'], 2) : 0.0)
                : round((float)$goal['target_amount'], 2);

            if (array_key_exists('target_date', $body)) {
                $targetDate = $body['target_date'] !== null
                    ? api_validate_date(is_string($body['target_date']) ? $body['target_date'] : 'invalid', 'target_date')
                    : null;
            } else {
                $targetDate = $goal['target_date'] !== null ? (string)$goal['target_date'] : null;
            }

            if (mb_strlen($goalName) < 2 || $targetAmt <= 0 || $targetAmt > 100000000) {
                api_error(422, 'VALIDATION_ERROR', 'Please provide valid goal details.');
            }

            $accStmt = $pdo->prepare(
                "SELECT id FROM accounts WHERE id = ? AND user_id = ? AND approval_status = 'approved' LIMIT 1"
            );
            $accStmt->execute([$accountId, $userId]);
            if (!$accStmt->fetch()) {
                api_error(404, 'ACCOUNT_NOT_FOUND', 'Valid approved account not found for your profile.');
            }

            $cleanName  = mb_substr($goalName, 0, 120);
            $currentAmt = (float)$goal['current_amount'];
            $newStatus  = $currentAmt >= $targetAmt ? 'completed' : 'active';

            $pdo->prepare(
                'UPDATE savings_goals
                 SET goal_name = ?, account_id = ?, target_amount = ?, target_date = ?, status = ?
                 WHERE id = ? AND user_id = ?'
            )->execute([$cleanName, $accountId, $targetAmt, $targetDate, $newStatus, $goalId, $userId]);

            log_audit($pdo, $userId, 'GOAL_UPDATED', "Updated savings goal #{$goalId} ('{$cleanName}')");

            $fetchStmt = $pdo->prepare(
                'SELECT g.*, a.account_number, a.account_type
                 FROM savings_goals g
                 JOIN accounts a ON a.id = g.account_id
                 WHERE g.id = ? AND g.user_id = ? LIMIT 1'
            );
            $fetchStmt->execute([$goalId, $userId]);

            api_success(['goal' => api_format_goal($fetchStmt->fetch())], 200);
        },

        'DELETE' => static function (): never {
            $pdo    = api_get_db();
            $user   = api_require_customer($pdo);
            $userId = (int)$user['id'];
            api_require_csrf();

            $body   = api_parse_json_body(false);
            $rawId  = $_GET['id'] ?? ($body['id'] ?? null);
            $goalId = api_validate_int($rawId, 'id', 1);

            $del = $pdo->prepare('DELETE FROM savings_goals WHERE id = ? AND user_id = ?');
            $del->execute([$goalId, $userId]);

            if ($del->rowCount() === 0) {
                api_error(404, 'GOAL_NOT_FOUND', 'Savings goal not found or unauthorized.');
            }

            log_audit($pdo, $userId, 'GOAL_DELETED', "Deleted savings goal #{$goalId}");
            api_success(['message' => 'Savings goal deleted.', 'deleted_id' => $goalId], 200);
        },
    ]);
});
