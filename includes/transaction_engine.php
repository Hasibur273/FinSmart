<?php
/**
 * FinSmart - Shared Atomic Transaction Engine
 *
 * Extracted directly from transactions/process.php so both traditional HTML form
 * workflows and REST API v1 endpoints execute the exact same InnoDB row-locked
 * business rules, balance updates, fraud checks, notifications, and audit logs.
 *
 * This module must never read request superglobals ($_POST/$_GET), manage HTML
 * redirects, or mutate flash/session state.
 */

declare(strict_types=1);

require_once __DIR__ . '/functions.php';

/**
 * Domain exception thrown by the shared transaction engine with HTTP/API metadata.
 */
class FinSmartTransactionException extends RuntimeException
{
    public function __construct(
        string $message,
        private readonly int $httpStatus = 422,
        private readonly string $errorCode = 'TRANSACTION_ERROR'
    ) {
        parent::__construct($message);
    }

    public function getHttpStatus(): int
    {
        return $this->httpStatus;
    }

    public function getErrorCode(): string
    {
        return $this->errorCode;
    }
}

/**
 * Execute an atomic FinSmart financial transaction using InnoDB row locking.
 *
 * Supported actions:
 *   - transfer
 *   - deposit
 *   - withdrawal
 *   - bill_payment
 *   - goal_contribution
 *   - loan_repayment
 *
 * @param array<string, mixed> $user  Authenticated user record (requires id, full_name)
 * @param array<string, mixed> $input Action-specific input parameters
 * @return array<string, mixed>       Structured transaction outcome
 *
 * @throws FinSmartTransactionException
 * @throws Throwable
 */
function finsmart_execute_transaction(PDO $pdo, array $user, string $action, array $input): array
{
    $allowedCategories = ['Food', 'Bills', 'Education', 'Shopping', 'Others'];
    $amount            = round((float)($input['amount'] ?? 0), 2);

    if ($amount <= 0 || $amount > 1000000) {
        throw new FinSmartTransactionException(
            'Please enter a valid positive transaction amount (up to 1,000,000.00).',
            422,
            'INVALID_AMOUNT'
        );
    }

    $userId          = (int)($user['id'] ?? 0);
    $userFullName    = (string)($user['full_name'] ?? '');
    $ownsTransaction = !$pdo->inTransaction();

    if ($ownsTransaction) {
        $pdo->beginTransaction();
    }

    try {
        $ref              = generate_reference('TXN');
        $lowBalanceNotice = '';
        $result           = [];

        if ($action === 'transfer') {
            $fromAccountId   = (int)($input['from_account_id'] ?? 0);
            $toAccountNumber = strtoupper(trim((string)($input['to_account_number'] ?? '')));
            $description     = trim((string)($input['description'] ?? 'Fund Transfer'));
            $rawCategory     = trim((string)($input['category'] ?? 'Others'));
            $category        = in_array($rawCategory, $allowedCategories, true) ? $rawCategory : 'Others';

            if ($fromAccountId <= 0 || $toAccountNumber === '') {
                throw new FinSmartTransactionException(
                    'Source account and destination account number are required.',
                    422,
                    'VALIDATION_ERROR'
                );
            }

            // Resolve destination account ID from existing accounts table
            $destLookup = $pdo->prepare('SELECT id FROM accounts WHERE account_number = ? LIMIT 1');
            $destLookup->execute([$toAccountNumber]);
            $destRow = $destLookup->fetch();
            if (!$destRow) {
                throw new FinSmartTransactionException(
                    "Destination account {$toAccountNumber} was not found.",
                    404,
                    'RECIPIENT_NOT_FOUND'
                );
            }
            $toAccountId = (int)$destRow['id'];

            if ($fromAccountId === $toAccountId) {
                throw new FinSmartTransactionException(
                    'Self-transfer is not allowed. Source and destination accounts must be different.',
                    422,
                    'SELF_TRANSFER_NOT_ALLOWED'
                );
            }

            // Lock both accounts in deterministic ascending ID order to prevent deadlocks
            $lockIds = [$fromAccountId, $toAccountId];
            sort($lockIds);
            $lockStmt = $pdo->prepare(
                'SELECT a.*, u.full_name, u.approval_status AS user_approval, u.account_status AS user_state
                 FROM accounts a
                 JOIN users u ON u.id = a.user_id
                 WHERE a.id = ?
                 FOR UPDATE'
            );
            $accountsMap = [];
            foreach ($lockIds as $id) {
                $lockStmt->execute([$id]);
                if ($row = $lockStmt->fetch()) {
                    $accountsMap[$id] = $row;
                }
            }

            $fromAcc = $accountsMap[$fromAccountId] ?? null;
            $toAcc   = $accountsMap[$toAccountId] ?? null;

            if (!$fromAcc || (int)$fromAcc['user_id'] !== $userId) {
                throw new FinSmartTransactionException(
                    'Unauthorized source account selected.',
                    404,
                    'ACCOUNT_NOT_FOUND'
                );
            }
            if ($fromAcc['approval_status'] !== 'approved' || $fromAcc['status'] !== 'active') {
                throw new FinSmartTransactionException(
                    'Your source account is currently ' . $fromAcc['status'] . ' and cannot send funds.',
                    409,
                    'ACCOUNT_UNAVAILABLE'
                );
            }
            if (
                !$toAcc
                || $toAcc['approval_status'] !== 'approved'
                || $toAcc['status'] !== 'active'
                || $toAcc['user_approval'] !== 'approved'
                || $toAcc['user_state'] !== 'active'
            ) {
                throw new FinSmartTransactionException(
                    'Recipient account is not approved/active and cannot receive funds.',
                    409,
                    'RECIPIENT_UNAVAILABLE'
                );
            }

            // Enforce daily transfer limit using transactions.account_id
            $limitStmt = $pdo->prepare(
                "SELECT COALESCE(SUM(amount), 0) FROM transactions
                 WHERE account_id = ? AND transaction_type = 'transfer'
                   AND status = 'completed' AND DATE(created_at) = CURDATE()"
            );
            $limitStmt->execute([$fromAccountId]);
            $usedToday = (float)$limitStmt->fetchColumn();
            if (($usedToday + $amount) > (float)$fromAcc['daily_transfer_limit']) {
                $remaining = max(0, (float)$fromAcc['daily_transfer_limit'] - $usedToday);
                throw new FinSmartTransactionException(
                    'Daily transfer limit exceeded. Remaining limit today: ' . format_bdt($remaining),
                    422,
                    'DAILY_LIMIT_EXCEEDED'
                );
            }

            if ((float)$fromAcc['balance'] < $amount) {
                throw new FinSmartTransactionException(
                    'Insufficient balance in account ' . $fromAcc['account_number'] . '.',
                    422,
                    'INSUFFICIENT_BALANCE'
                );
            }

            $senderBefore = round((float)$fromAcc['balance'], 2);
            $senderAfter  = round($senderBefore - $amount, 2);
            $recvBefore   = round((float)$toAcc['balance'], 2);
            $recvAfter    = round($recvBefore + $amount, 2);

            $updBal = $pdo->prepare('UPDATE accounts SET balance = ? WHERE id = ?');
            $updBal->execute([$senderAfter, $fromAccountId]);
            $updBal->execute([$recvAfter, $toAccountId]);

            $cleanDesc = $description !== '' ? mb_substr($description, 0, 255) : 'FinSmart Fund Transfer';

            // Insert sender debit ledger entry (transaction_type = 'transfer')
            $insTxn = $pdo->prepare(
                'INSERT INTO transactions (
                    reference_no, account_id, related_account_id, user_id,
                    transaction_type, category, amount, fee,
                    balance_before, balance_after, description,
                    fraud_risk_status, status, created_at
                 ) VALUES (?, ?, ?, ?, ?, ?, ?, 0.00, ?, ?, ?, ?, ?, NOW())'
            );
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

            // Insert recipient credit ledger entry (transaction_type = 'received')
            $recvRef = generate_reference('RCV');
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
                'Received from ' . $fromAcc['full_name'] . ($description !== '' ? ' — ' . mb_substr($description, 0, 180) : ''),
                'low',
                'completed',
            ]);
            $recvTxnId = (int)$pdo->lastInsertId();

            $notifStmt = $pdo->prepare(
                'INSERT INTO notifications (user_id, related_transaction_id, title, message, type) VALUES (?, ?, ?, ?, ?)'
            );
            $notifStmt->execute([
                $userId,
                $senderTxnId,
                'Transfer Sent',
                format_bdt($amount) . " sent to {$toAcc['full_name']} ({$toAcc['account_number']}). Ref: {$ref}",
                'info',
            ]);
            if ((int)$toAcc['user_id'] !== $userId) {
                $notifStmt->execute([
                    (int)$toAcc['user_id'],
                    $recvTxnId,
                    'Funds Received',
                    'You received ' . format_bdt($amount) . " from {$userFullName}. Ref: {$recvRef}",
                    'success',
                ]);
            }

            log_audit(
                $pdo,
                $userId,
                'TRANSFER_COMPLETED',
                "Ref {$ref}: {$fromAcc['account_number']} -> {$toAcc['account_number']} (" . format_bdt($amount) . ')'
            );

            if (evaluate_low_balance_alert($pdo, (int)$fromAcc['user_id'], $fromAcc['account_number'], $senderAfter, $senderTxnId)) {
                $lowBalanceNotice = ' Warning: Your account balance is below 500 BDT. Available balance: ' . format_bdt($senderAfter);
            }
            evaluate_low_balance_alert($pdo, (int)$toAcc['user_id'], $toAcc['account_number'], $recvAfter, $recvTxnId);

            // Auto Fraud Flagging (never blocks or deletes transactions)
            $fraudResult = evaluate_transaction_fraud(
                $pdo,
                $senderTxnId,
                (int)$fromAcc['user_id'],
                $fromAccountId,
                $toAccountId,
                $amount,
                $ref
            );

            $result = [
                'action'                 => 'transfer',
                'reference_no'           => $ref,
                'related_reference_no'   => $recvRef,
                'transaction_id'         => $senderTxnId,
                'related_transaction_id' => $recvTxnId,
                'account_id'             => $fromAccountId,
                'account_number'         => (string)$fromAcc['account_number'],
                'to_account_number'      => (string)$toAcc['account_number'],
                'recipient_name'         => (string)$toAcc['full_name'],
                'category'               => $category,
                'description'            => $cleanDesc,
                'amount'                 => $amount,
                'formatted_amount'       => format_bdt($amount),
                'balance_before'         => $senderBefore,
                'balance_after'          => $senderAfter,
                'formatted_balance_after'=> format_bdt($senderAfter),
                'low_balance_warning'    => $lowBalanceNotice !== '',
                'low_balance_notice'     => $lowBalanceNotice,
                'fraud'                  => $fraudResult,
                'redirect_to_receipt'    => true,
            ];

        } elseif ($action === 'deposit') {
            $toAccountId = (int)($input['account_id'] ?? 0);
            $description = trim((string)($input['description'] ?? 'Online Deposit'));
            $rawCategory = trim((string)($input['category'] ?? 'Others'));
            $category    = in_array($rawCategory, $allowedCategories, true) ? $rawCategory : 'Others';

            $lockStmt = $pdo->prepare('SELECT * FROM accounts WHERE id = ? FOR UPDATE');
            $lockStmt->execute([$toAccountId]);
            $acc = $lockStmt->fetch();

            if (!$acc || (int)$acc['user_id'] !== $userId) {
                throw new FinSmartTransactionException(
                    'Unauthorized account selected.',
                    404,
                    'ACCOUNT_NOT_FOUND'
                );
            }
            if ($acc['approval_status'] !== 'approved' || $acc['status'] !== 'active') {
                throw new FinSmartTransactionException(
                    'This account is currently ' . $acc['status'] . ' and cannot accept deposits.',
                    409,
                    'ACCOUNT_UNAVAILABLE'
                );
            }

            $before    = round((float)$acc['balance'], 2);
            $after     = round($before + $amount, 2);
            $cleanDesc = $description !== '' ? mb_substr($description, 0, 255) : 'Online Deposit';

            $pdo->prepare('UPDATE accounts SET balance = ? WHERE id = ?')->execute([$after, $toAccountId]);

            $pdo->prepare(
                'INSERT INTO transactions (
                    reference_no, account_id, related_account_id, user_id,
                    transaction_type, category, amount, fee,
                    balance_before, balance_after, description,
                    fraud_risk_status, status, created_at
                 ) VALUES (?, ?, NULL, ?, ?, ?, ?, 0.00, ?, ?, ?, ?, ?, NOW())'
            )->execute([
                $ref,
                $toAccountId,
                $userId,
                'deposit',
                $category,
                $amount,
                $before,
                $after,
                $cleanDesc,
                'low',
                'completed',
            ]);

            $depTxnId = (int)$pdo->lastInsertId();

            create_notification($pdo, $userId, 'Deposit Credited', format_bdt($amount) . " deposited into {$acc['account_number']}.", 'success');
            log_audit($pdo, $userId, 'DEPOSIT_COMPLETED', "Ref {$ref}: +" . format_bdt($amount) . " to {$acc['account_number']}");

            if (evaluate_low_balance_alert($pdo, $userId, $acc['account_number'], $after, $depTxnId)) {
                $lowBalanceNotice = ' Warning: Your account balance is below 500 BDT. Available balance: ' . format_bdt($after);
            }

            $result = [
                'action'                  => 'deposit',
                'reference_no'            => $ref,
                'transaction_id'          => $depTxnId,
                'account_id'              => $toAccountId,
                'account_number'          => (string)$acc['account_number'],
                'category'                => $category,
                'description'             => $cleanDesc,
                'amount'                  => $amount,
                'formatted_amount'        => format_bdt($amount),
                'balance_before'          => $before,
                'balance_after'           => $after,
                'formatted_balance_after' => format_bdt($after),
                'low_balance_warning'     => $lowBalanceNotice !== '',
                'low_balance_notice'      => $lowBalanceNotice,
                'redirect_to_receipt'     => true,
            ];

        } elseif ($action === 'withdrawal' || $action === 'bill_payment') {
            $fromAccountId = (int)($input['account_id'] ?? 0);
            $billerName    = trim((string)($input['biller_name'] ?? ''));
            $rawCategory   = trim((string)($input['category'] ?? ($action === 'bill_payment' ? 'Bills' : 'Others')));
            $category      = in_array($rawCategory, $allowedCategories, true)
                ? $rawCategory
                : ($action === 'bill_payment' ? 'Bills' : 'Others');
            $description   = trim((string)($input['description'] ?? ''));

            if ($action === 'bill_payment' && $billerName !== '') {
                $description = $billerName . ($description !== '' ? ' - ' . $description : ' Bill Payment');
            } elseif ($description === '') {
                $description = $action === 'bill_payment' ? 'Utility Bill Payment' : 'Cash Withdrawal';
            }

            $lockStmt = $pdo->prepare('SELECT * FROM accounts WHERE id = ? FOR UPDATE');
            $lockStmt->execute([$fromAccountId]);
            $acc = $lockStmt->fetch();

            if (!$acc || (int)$acc['user_id'] !== $userId) {
                throw new FinSmartTransactionException(
                    'Unauthorized account selected.',
                    404,
                    'ACCOUNT_NOT_FOUND'
                );
            }
            if ($acc['approval_status'] !== 'approved' || $acc['status'] !== 'active') {
                throw new FinSmartTransactionException(
                    'This account is currently ' . $acc['status'] . '.',
                    409,
                    'ACCOUNT_UNAVAILABLE'
                );
            }
            if ((float)$acc['balance'] < $amount) {
                throw new FinSmartTransactionException(
                    'Insufficient funds in account ' . $acc['account_number'] . '.',
                    422,
                    'INSUFFICIENT_BALANCE'
                );
            }

            $before    = round((float)$acc['balance'], 2);
            $after     = round($before - $amount, 2);
            $cleanDesc = mb_substr($description, 0, 255);

            $pdo->prepare('UPDATE accounts SET balance = ? WHERE id = ?')->execute([$after, $fromAccountId]);

            $pdo->prepare(
                'INSERT INTO transactions (
                    reference_no, account_id, related_account_id, user_id,
                    transaction_type, category, amount, fee,
                    balance_before, balance_after, description,
                    fraud_risk_status, status, created_at
                 ) VALUES (?, ?, NULL, ?, ?, ?, ?, 0.00, ?, ?, ?, ?, ?, NOW())'
            )->execute([
                $ref,
                $fromAccountId,
                $userId,
                'transfer',
                $category,
                $amount,
                $before,
                $after,
                $cleanDesc,
                'low',
                'completed',
            ]);

            $wTxnId = (int)$pdo->lastInsertId();

            $title = $action === 'bill_payment' ? 'Bill Payment Completed' : 'Withdrawal Processed';
            create_notification($pdo, $userId, $title, format_bdt($amount) . " debited from {$acc['account_number']} ({$description}).", 'info');
            log_audit($pdo, $userId, strtoupper($action), "Ref {$ref}: -" . format_bdt($amount) . " from {$acc['account_number']}");

            if (evaluate_low_balance_alert($pdo, $userId, $acc['account_number'], $after, $wTxnId)) {
                $lowBalanceNotice = ' Warning: Your account balance is below 500 BDT. Available balance: ' . format_bdt($after);
            }

            // Auto Fraud Flagging for outgoing withdrawal/bill transfers
            $fraudResult = evaluate_transaction_fraud(
                $pdo,
                $wTxnId,
                $userId,
                $fromAccountId,
                null,
                $amount,
                $ref
            );

            $result = [
                'action'                  => $action,
                'reference_no'            => $ref,
                'transaction_id'          => $wTxnId,
                'account_id'              => $fromAccountId,
                'account_number'          => (string)$acc['account_number'],
                'category'                => $category,
                'description'             => $cleanDesc,
                'amount'                  => $amount,
                'formatted_amount'        => format_bdt($amount),
                'balance_before'          => $before,
                'balance_after'           => $after,
                'formatted_balance_after' => format_bdt($after),
                'low_balance_warning'     => $lowBalanceNotice !== '',
                'low_balance_notice'      => $lowBalanceNotice,
                'fraud'                   => $fraudResult,
                'redirect_to_receipt'     => true,
            ];

        } elseif ($action === 'goal_contribution') {
            $goalId        = (int)($input['goal_id'] ?? 0);
            $fromAccountId = (int)($input['account_id'] ?? 0);

            $goalStmt = $pdo->prepare('SELECT * FROM savings_goals WHERE id = ? AND user_id = ? FOR UPDATE');
            $goalStmt->execute([$goalId, $userId]);
            $goal = $goalStmt->fetch();
            if (!$goal) {
                throw new FinSmartTransactionException('Savings goal not found.', 404, 'GOAL_NOT_FOUND');
            }

            $lockIds = array_unique([$fromAccountId, (int)$goal['account_id']]);
            sort($lockIds);
            $accStmt = $pdo->prepare('SELECT * FROM accounts WHERE id = ? AND user_id = ? FOR UPDATE');
            $accs = [];
            foreach ($lockIds as $id) {
                $accStmt->execute([$id, $userId]);
                if ($row = $accStmt->fetch()) {
                    $accs[$id] = $row;
                }
            }

            $srcAcc  = $accs[$fromAccountId] ?? null;
            $destAcc = $accs[(int)$goal['account_id']] ?? null;
            if (!$srcAcc || $srcAcc['status'] !== 'active') {
                throw new FinSmartTransactionException('Source account is invalid or inactive.', 409, 'ACCOUNT_UNAVAILABLE');
            }
            if (!$destAcc || $destAcc['status'] !== 'active') {
                throw new FinSmartTransactionException('Linked goal savings account is inactive.', 409, 'ACCOUNT_UNAVAILABLE');
            }
            if ((float)$srcAcc['balance'] < $amount) {
                throw new FinSmartTransactionException('Insufficient funds in source account.', 422, 'INSUFFICIENT_BALANCE');
            }

            if ($fromAccountId !== (int)$goal['account_id']) {
                $srcBefore  = round((float)$srcAcc['balance'], 2);
                $srcAfter   = round($srcBefore - $amount, 2);
                $destBefore = round((float)$destAcc['balance'], 2);
                $destAfter  = round($destBefore + $amount, 2);

                $pdo->prepare('UPDATE accounts SET balance = ? WHERE id = ?')->execute([$srcAfter, $fromAccountId]);
                $pdo->prepare('UPDATE accounts SET balance = ? WHERE id = ?')->execute([$destAfter, (int)$goal['account_id']]);

                $ins = $pdo->prepare(
                    'INSERT INTO transactions (
                        reference_no, account_id, related_account_id, user_id,
                        transaction_type, category, amount, fee,
                        balance_before, balance_after, description,
                        fraud_risk_status, status, created_at
                     ) VALUES (?, ?, ?, ?, ?, ?, ?, 0.00, ?, ?, ?, ?, ?, NOW())'
                );
                $ins->execute([
                    $ref, $fromAccountId, (int)$goal['account_id'], $userId,
                    'transfer', 'Others', $amount, $srcBefore, $srcAfter,
                    "Savings Goal Contribution: {$goal['goal_name']}", 'low', 'completed',
                ]);
                $ins->execute([
                    generate_reference('RCV'), (int)$goal['account_id'], $fromAccountId, $userId,
                    'received', 'Others', $amount, $destBefore, $destAfter,
                    "Savings Goal Allocation: {$goal['goal_name']}", 'low', 'completed',
                ]);
            } else {
                $ref = '';
            }

            $newGoalAmt = round((float)$goal['current_amount'] + $amount, 2);
            $goalStatus = $newGoalAmt >= (float)$goal['target_amount'] ? 'completed' : 'active';
            $pdo->prepare('UPDATE savings_goals SET current_amount = ?, status = ? WHERE id = ?')
                ->execute([$newGoalAmt, $goalStatus, $goalId]);

            create_notification(
                $pdo,
                $userId,
                $goalStatus === 'completed' ? 'Savings Goal Reached!' : 'Savings Goal Updated',
                'Added ' . format_bdt($amount) . " toward '{$goal['goal_name']}'.",
                'success'
            );

            $result = [
                'action'              => 'goal_contribution',
                'reference_no'        => $ref,
                'goal_id'             => $goalId,
                'goal_status'         => $goalStatus,
                'current_amount'      => $newGoalAmt,
                'amount'              => $amount,
                'formatted_amount'    => format_bdt($amount),
                'low_balance_warning' => false,
                'low_balance_notice'  => '',
                'redirect_to_receipt' => false,
                'flash_message'       => 'Savings goal updated with ' . format_bdt($amount) . ($ref !== '' ? " (Ref: {$ref})." : '.'),
            ];

        } elseif ($action === 'loan_repayment') {
            if (!finsmart_table_exists($pdo, 'loans')) {
                throw new FinSmartTransactionException(
                    'Smart Loans table is not initialized yet. Please run database/migrate.php.',
                    503,
                    'LOANS_UNAVAILABLE'
                );
            }
            $loanId        = (int)($input['loan_id'] ?? 0);
            $fromAccountId = (int)($input['account_id'] ?? 0);

            $loanStmt = $pdo->prepare('SELECT * FROM loans WHERE id = ? AND user_id = ? FOR UPDATE');
            $loanStmt->execute([$loanId, $userId]);
            $loan = $loanStmt->fetch();

            if (!$loan || $loan['status'] !== 'approved' || (float)$loan['remaining_balance'] <= 0) {
                throw new FinSmartTransactionException('Selected loan is not eligible for repayment.', 409, 'LOAN_NOT_ELIGIBLE');
            }

            $accStmt = $pdo->prepare('SELECT * FROM accounts WHERE id = ? AND user_id = ? FOR UPDATE');
            $accStmt->execute([$fromAccountId, $userId]);
            $acc = $accStmt->fetch();

            if (!$acc || $acc['approval_status'] !== 'approved' || $acc['status'] !== 'active') {
                throw new FinSmartTransactionException('Selected repayment account is invalid or inactive.', 409, 'ACCOUNT_UNAVAILABLE');
            }

            $remaining = round((float)$loan['remaining_balance'], 2);
            $payAmount = min($amount, $remaining);
            if ((float)$acc['balance'] < $payAmount) {
                throw new FinSmartTransactionException(
                    'Insufficient funds in account ' . $acc['account_number'] . '.',
                    422,
                    'INSUFFICIENT_BALANCE'
                );
            }

            $before       = round((float)$acc['balance'], 2);
            $after        = round($before - $payAmount, 2);
            $newRemaining = round($remaining - $payAmount, 2);
            $newLoanState = $newRemaining <= 0.00 ? 'paid_off' : 'approved';

            $pdo->prepare('UPDATE accounts SET balance = ? WHERE id = ?')->execute([$after, $fromAccountId]);
            $pdo->prepare('UPDATE loans SET remaining_balance = ?, status = ? WHERE id = ?')
                ->execute([$newRemaining, $newLoanState, $loanId]);

            $pdo->prepare(
                'INSERT INTO transactions (
                    reference_no, account_id, related_account_id, user_id,
                    transaction_type, category, amount, fee,
                    balance_before, balance_after, description,
                    fraud_risk_status, status, created_at
                 ) VALUES (?, ?, NULL, ?, ?, ?, ?, 0.00, ?, ?, ?, ?, ?, NOW())'
            )->execute([
                $ref,
                $fromAccountId,
                $userId,
                'transfer',
                'Bills',
                $payAmount,
                $before,
                $after,
                mb_substr("Loan Repayment ({$loan['loan_reference']})", 0, 255),
                'low',
                'completed',
            ]);
            $payTxnId = (int)$pdo->lastInsertId();

            create_notification(
                $pdo,
                $userId,
                $newLoanState === 'paid_off' ? 'Loan Paid Off!' : 'Loan Payment Processed',
                format_bdt($payAmount) . " applied to loan {$loan['loan_reference']}. Remaining: " . format_bdt($newRemaining) . '.',
                'success'
            );
            log_audit($pdo, $userId, 'LOAN_REPAYMENT', "Ref {$ref}: Paid " . format_bdt($payAmount) . " toward {$loan['loan_reference']}");

            if (evaluate_low_balance_alert($pdo, $userId, $acc['account_number'], $after, $payTxnId)) {
                $lowBalanceNotice = ' Warning: Your account balance is below 500 BDT. Available balance: ' . format_bdt($after);
            }

            $result = [
                'action'                  => 'loan_repayment',
                'reference_no'            => $ref,
                'transaction_id'          => $payTxnId,
                'account_id'              => $fromAccountId,
                'account_number'          => (string)$acc['account_number'],
                'loan_id'                 => $loanId,
                'loan_status'             => $newLoanState,
                'remaining_balance'       => $newRemaining,
                'amount'                  => $payAmount,
                'formatted_amount'        => format_bdt($payAmount),
                'balance_before'          => $before,
                'balance_after'           => $after,
                'formatted_balance_after' => format_bdt($after),
                'low_balance_warning'     => $lowBalanceNotice !== '',
                'low_balance_notice'      => $lowBalanceNotice,
                'redirect_to_receipt'     => true,
            ];

        } else {
            throw new FinSmartTransactionException('Unsupported transaction action.', 400, 'UNSUPPORTED_ACTION');
        }

        if ($ownsTransaction && $pdo->inTransaction()) {
            $pdo->commit();
        }

        return $result;
    } catch (Throwable $e) {
        if ($ownsTransaction && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}
