<?php
/**
 * FinSmart - Scheduled Transfers Execution Engine (CLI Cron + Admin Batch Runner)
 * Run via CLI / Windows Task Scheduler daily:
 *   C:\xampp\php\php.exe C:\xampp\htdocs\FinSmart\cron\process_scheduled_transfers.php
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli' && realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === realpath(__FILE__)) {
    http_response_code(403);
    exit('Forbidden: This scheduled processor can only be executed via CLI or an authorized admin trigger.');
}

require_once __DIR__ . '/../includes/functions.php';

/**
 * Execute due active scheduled transfers atomically using InnoDB row locking.
 * Never auto-runs on customer page loads; prevents duplicate execution via
 * scheduled_transfers FOR UPDATE row locking + status/date guards.
 *
 * @return array{processed:int, succeeded:int, failed:int, skipped:int, messages:string[]}
 */
function run_scheduled_transfers(PDO $pdo, ?int $triggeredByUserId = null, ?int $onlyScheduleId = null): array
{
    finsmart_require_healthy_schema($pdo, ['accounts', 'transactions', 'scheduled_transfers', 'notifications']);
    $summary           = ['processed' => 0, 'succeeded' => 0, 'failed' => 0, 'skipped' => 0, 'messages' => []];
    $allowedCategories = ['Food', 'Bills', 'Education', 'Shopping', 'Others'];
    $today             = date('Y-m-d');

    if ($onlyScheduleId !== null && $onlyScheduleId > 0) {
        $dueStmt = $pdo->prepare(
            "SELECT id FROM scheduled_transfers
             WHERE id = ? AND status = 'active' AND next_run_date <= CURDATE()"
        );
        $dueStmt->execute([$onlyScheduleId]);
    } else {
        $dueStmt = $pdo->query(
            "SELECT id FROM scheduled_transfers
             WHERE status = 'active' AND next_run_date <= CURDATE()
             ORDER BY next_run_date ASC, id ASC"
        );
    }
    $dueIds = $dueStmt->fetchAll(PDO::FETCH_COLUMN);

    foreach ($dueIds as $rawSchedId) {
        $schedId = (int)$rawSchedId;

        try {
            $pdo->beginTransaction();

            // Lock scheduled transfer row first to eliminate concurrent/duplicate execution
            $lockSchedStmt = $pdo->prepare('SELECT * FROM scheduled_transfers WHERE id = ? FOR UPDATE');
            $lockSchedStmt->execute([$schedId]);
            $item = $lockSchedStmt->fetch();

            if (!$item || $item['status'] !== 'active' || (string)$item['next_run_date'] > $today) {
                $pdo->rollBack();
                $summary['skipped']++;
                continue;
            }

            // Prevent same-day duplicate execution
            if (!empty($item['last_run_at']) && substr((string)$item['last_run_at'], 0, 10) >= $today) {
                $pdo->rollBack();
                $summary['skipped']++;
                continue;
            }

            $summary['processed']++;
            $amount        = round((float)$item['amount'], 2);
            $fromAccountId = (int)$item['from_account_id'];
            $toAccountId   = (int)$item['to_account_id'];
            $category      = in_array((string)$item['category'], $allowedCategories, true) ? (string)$item['category'] : 'Others';

            if ($amount <= 0) {
                throw new RuntimeException('Scheduled transfer amount must be greater than zero.');
            }
            if ($fromAccountId === $toAccountId) {
                throw new RuntimeException('Source and destination accounts must be different.');
            }

            // Lock both accounts in deterministic ID order to prevent deadlocks
            $ids = [$fromAccountId, $toAccountId];
            sort($ids);
            $lockAccStmt = $pdo->prepare(
                'SELECT a.*, u.full_name, u.approval_status AS user_approval, u.account_status AS user_state
                 FROM accounts a
                 JOIN users u ON u.id = a.user_id
                 WHERE a.id = ?
                 FOR UPDATE'
            );
            $accs = [];
            foreach ($ids as $id) {
                $lockAccStmt->execute([$id]);
                if ($r = $lockAccStmt->fetch()) {
                    $accs[$id] = $r;
                }
            }

            $fromAcc = $accs[$fromAccountId] ?? null;
            $toAcc   = $accs[$toAccountId] ?? null;

            if (!$fromAcc || (int)$fromAcc['user_id'] !== (int)$item['user_id']) {
                throw new RuntimeException('Unauthorized or missing source account.');
            }
            if ($fromAcc['approval_status'] !== 'approved' || $fromAcc['status'] !== 'active' || $fromAcc['user_approval'] !== 'approved' || $fromAcc['user_state'] !== 'active') {
                throw new RuntimeException("Source account ({$fromAcc['account_number']}) is not approved/active.");
            }
            if (!$toAcc) {
                throw new RuntimeException('Recipient account not found.');
            }
            if ($toAcc['approval_status'] !== 'approved' || $toAcc['status'] !== 'active' || $toAcc['user_approval'] !== 'approved' || $toAcc['user_state'] !== 'active') {
                throw new RuntimeException("Recipient account ({$toAcc['account_number']}) is not approved/active.");
            }
            if ((float)$fromAcc['balance'] < $amount) {
                throw new RuntimeException(
                    'Insufficient balance in account ' . $fromAcc['account_number']
                    . '. Available: ' . format_bdt($fromAcc['balance'])
                    . ', Required: ' . format_bdt($amount)
                );
            }

            $senderBefore = round((float)$fromAcc['balance'], 2);
            $senderAfter  = round($senderBefore - $amount, 2);
            $recvBefore   = round((float)$toAcc['balance'], 2);
            $recvAfter    = round($recvBefore + $amount, 2);

            $updBal = $pdo->prepare('UPDATE accounts SET balance = ? WHERE id = ?');
            $updBal->execute([$senderAfter, $fromAccountId]);
            $updBal->execute([$recvAfter, $toAccountId]);

            $ref       = generate_reference('SCH');
            $recvRef   = generate_reference('RCV');
            $rawDesc   = trim((string)($item['description'] ?? ''));
            $cleanDesc = $rawDesc !== '' ? mb_substr($rawDesc, 0, 255) : 'Scheduled Bank Transfer';

            $insTxn = $pdo->prepare(
                'INSERT INTO transactions (
                    reference_no, account_id, related_account_id, user_id,
                    transaction_type, category, amount, fee,
                    balance_before, balance_after, description,
                    fraud_risk_status, status, created_at
                 ) VALUES (?, ?, ?, ?, ?, ?, ?, 0.00, ?, ?, ?, ?, ?, NOW())'
            );

            // Sender debit ledger row
            $insTxn->execute([
                $ref,
                $fromAccountId,
                $toAccountId,
                (int)$fromAcc['user_id'],
                'transfer',
                $category,
                $amount,
                $senderBefore,
                $senderAfter,
                $cleanDesc,
                'low',
                'completed',
            ]);
            $senderTxnId = (int)$pdo->lastInsertId();

            // Recipient credit ledger row
            $recvNote = 'Scheduled transfer from ' . $fromAcc['full_name'] . ($rawDesc !== '' ? ' — ' . mb_substr($rawDesc, 0, 170) : '');
            $insTxn->execute([
                $recvRef,
                $toAccountId,
                $fromAccountId,
                (int)$toAcc['user_id'],
                'received',
                $category,
                $amount,
                $recvBefore,
                $recvAfter,
                mb_substr($recvNote, 0, 255),
                'low',
                'completed',
            ]);
            $recvTxnId = (int)$pdo->lastInsertId();

            // Update schedule state atomically to prevent duplicate runs
            if ($item['frequency'] === 'once') {
                $pdo->prepare(
                    "UPDATE scheduled_transfers
                     SET status = 'completed', last_run_at = NOW(), failure_reason = NULL
                     WHERE id = ?"
                )->execute([$schedId]);
            } else {
                $interval = match ($item['frequency']) {
                    'daily'  => '+1 day',
                    'weekly' => '+1 week',
                    'yearly' => '+1 year',
                    default  => '+1 month',
                };
                $nextDate = date('Y-m-d', strtotime((string)$item['next_run_date'] . ' ' . $interval));
                if ($nextDate <= $today) {
                    $nextDate = date('Y-m-d', strtotime($today . ' ' . $interval));
                }

                $pdo->prepare(
                    'UPDATE scheduled_transfers
                     SET next_run_date = ?, last_run_at = NOW(), failure_reason = NULL
                     WHERE id = ?'
                )->execute([$nextDate, $schedId]);
            }

            // Notifications
            $notifStmt = $pdo->prepare(
                'INSERT INTO notifications (user_id, related_transaction_id, title, message, type) VALUES (?, ?, ?, ?, ?)'
            );
            $notifStmt->execute([
                (int)$fromAcc['user_id'],
                $senderTxnId,
                'Scheduled Transfer Executed',
                format_bdt($amount) . " sent to {$toAcc['full_name']} ({$toAcc['account_number']}). Ref: {$ref}",
                'success',
            ]);
            if ((int)$toAcc['user_id'] !== (int)$fromAcc['user_id']) {
                $notifStmt->execute([
                    (int)$toAcc['user_id'],
                    $recvTxnId,
                    'Scheduled Funds Received',
                    'You received ' . format_bdt($amount) . " from {$fromAcc['full_name']}. Ref: {$recvRef}",
                    'success',
                ]);
            }

            // Low-balance check & Auto Fraud Flagging
            evaluate_low_balance_alert($pdo, (int)$fromAcc['user_id'], $fromAcc['account_number'], $senderAfter, $senderTxnId);
            evaluate_low_balance_alert($pdo, (int)$toAcc['user_id'], $toAcc['account_number'], $recvAfter, $recvTxnId);
            evaluate_transaction_fraud($pdo, $senderTxnId, (int)$fromAcc['user_id'], $fromAccountId, $toAccountId, $amount, $ref);

            log_audit($pdo, $triggeredByUserId ?? (int)$fromAcc['user_id'], 'CRON_SCHEDULED_TRANSFER', "Executed schedule #{$schedId}, Ref {$ref}");

            $pdo->commit();
            $summary['succeeded']++;
            $summary['messages'][] = "Schedule #{$schedId}: Transferred " . format_bdt($amount) . " to {$toAcc['account_number']} ({$toAcc['full_name']}) — Ref: {$ref}";
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }

            $reason = mb_substr($e->getMessage(), 0, 255);
            $pdo->prepare(
                "UPDATE scheduled_transfers
                 SET status = 'failed', failure_reason = ?, last_run_at = NOW()
                 WHERE id = ? AND status = 'active'"
            )->execute([$reason, $schedId]);

            if (!empty($item['user_id'])) {
                try {
                    create_notification(
                        $pdo,
                        (int)$item['user_id'],
                        'Scheduled Transfer Failed',
                        "Scheduled transfer #{$schedId} failed: {$reason}",
                        'danger'
                    );
                } catch (Throwable) {
                    // Best-effort failure notification
                }
            }

            $summary['failed']++;
            $summary['messages'][] = "Schedule #{$schedId} FAILED: {$reason}";
        }
    }

    return $summary;
}

if (PHP_SAPI === 'cli' && realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === realpath(__FILE__)) {
    $opts          = getopt('', ['id::']);
    $onlyId        = isset($opts['id']) && is_numeric($opts['id']) ? (int)$opts['id'] : null;
    $pdo           = getDB();
    $res           = run_scheduled_transfers($pdo, null, $onlyId);
    echo sprintf(
        "[FinSmart Cron] Scheduled Transfers — Processed: %d | Succeeded: %d | Failed: %d | Skipped: %d\n",
        $res['processed'],
        $res['succeeded'],
        $res['failed'],
        $res['skipped']
    );
    foreach ($res['messages'] as $msg) {
        echo " - {$msg}\n";
    }
}
