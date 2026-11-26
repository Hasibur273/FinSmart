<?php
/**
 * FinSmart - Cron Job: Monthly Interest Calculation & Credit
 * Run via CLI / Windows Task Scheduler monthly:
 *   C:\xampp\php\php.exe C:\xampp\htdocs\FinSmart\cron\calculate_interest.php
 */

declare(strict_types=1);

require_once __DIR__ . '/../includes/functions.php';

/**
 * Credit monthly interest to eligible active accounts not yet credited in the current month.
 *
 * @return array{credited_accounts:int, total_interest:float, messages:string[]}
 */
function run_monthly_interest(PDO $pdo, ?int $triggeredByUserId = null): array
{
    $summary = ['credited_accounts' => 0, 'total_interest' => 0.0, 'messages' => []];

    $stmt = $pdo->query(
        "SELECT id FROM accounts
         WHERE status = 'active'
           AND balance > 0
           AND interest_rate > 0
           AND (last_interest_date IS NULL OR DATE_FORMAT(last_interest_date, '%Y-%m') < DATE_FORMAT(CURDATE(), '%Y-%m'))"
    );
    $eligibleIds = $stmt->fetchAll(PDO::FETCH_COLUMN);

    foreach ($eligibleIds as $accId) {
        $accId = (int)$accId;
        try {
            $pdo->beginTransaction();

            $lock = $pdo->prepare('SELECT * FROM accounts WHERE id = ? FOR UPDATE');
            $lock->execute([$accId]);
            $acc = $lock->fetch();
            if (!$acc || $acc['status'] !== 'active') {
                $pdo->rollBack();
                continue;
            }

            $monthlyRate = ((float)$acc['interest_rate'] / 100) / 12;
            $interest    = round((float)$acc['balance'] * $monthlyRate, 2);

            if ($interest < 0.01) {
                $pdo->prepare('UPDATE accounts SET last_interest_date = CURDATE() WHERE id = ?')->execute([$accId]);
                $pdo->commit();
                continue;
            }

            $newBal = round((float)$acc['balance'] + $interest, 2);
            $pdo->prepare('UPDATE accounts SET balance = ?, last_interest_date = CURDATE() WHERE id = ?')
                ->execute([$newBal, $accId]);

            $ref = generate_reference('INT');
            $pdo->prepare(
                'INSERT INTO transactions (reference_no, from_account_id, to_account_id, initiated_by, transaction_type, category, amount, fee, balance_after_sender, balance_after_receiver, description, status)
                 VALUES (?, NULL, ?, ?, ?, ?, ?, 0.00, NULL, ?, ?, ?)'
            )->execute([
                $ref,
                $accId,
                $triggeredByUserId,
                'interest',
                'Interest',
                $interest,
                $newBal,
                "Monthly Interest Credit ({$acc['interest_rate']}% APY)",
                'completed',
            ]);

            create_notification(
                $pdo,
                (int)$acc['user_id'],
                'Monthly Interest Credited',
                format_currency($interest) . " earned on {$acc['account_type']} account {$acc['account_number']}.",
                'success'
            );
            log_audit($pdo, $triggeredByUserId, 'CRON_INTEREST_CREDITED', "Credited $" . number_format($interest, 2) . " to {$acc['account_number']}");

            $pdo->commit();
            $summary['credited_accounts']++;
            $summary['total_interest'] += $interest;
            $summary['messages'][] = "{$acc['account_number']} ({$acc['account_type']}): +" . format_currency($interest);
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            $summary['messages'][] = "Account #{$accId} error: " . $e->getMessage();
        }
    }

    return $summary;
}

if (PHP_SAPI === 'cli' && realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === realpath(__FILE__)) {
    $pdo = getDB();
    $res = run_monthly_interest($pdo);
    echo sprintf(
        "[FinSmart Cron] Monthly Interest — Credited Accounts: %d | Total Paid: $%.2f\n",
        $res['credited_accounts'],
        $res['total_interest']
    );
    foreach ($res['messages'] as $msg) {
        echo " - {$msg}\n";
    }
}
