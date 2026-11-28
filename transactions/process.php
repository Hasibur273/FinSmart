<?php
/**
 * FinSmart - Atomic Transaction Processing Engine
 * Uses the 8-table finsmart_db schema (users, accounts, transactions, savings_goals, notifications).
 */

declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    redirect('customer/dashboard.php');
}

$user = require_login();
require_csrf();

$pdo        = getDB();
$action     = (string)($_POST['action'] ?? '');
$returnPath = (string)($_POST['return_to'] ?? 'customer/dashboard.php');
if (str_contains($returnPath, '://') || str_starts_with($returnPath, '//')) {
    $returnPath = 'customer/dashboard.php';
}

$fail = static function (string $message) use ($returnPath): never {
    set_flash('danger', $message);
    redirect($returnPath);
};

$allowedCategories = ['Food', 'Bills', 'Education', 'Shopping', 'Others'];
$amount = round((float)($_POST['amount'] ?? 0), 2);
if ($amount <= 0 || $amount > 1000000) {
    $fail('Please enter a valid positive transaction amount (up to 1,000,000.00).');
}

try {
    $pdo->beginTransaction();

    $ref = generate_reference('TXN');
    $lowBalanceNotice = '';

    if ($action === 'transfer') {
        $fromAccountId   = (int)($_POST['from_account_id'] ?? 0);
        $toAccountNumber = strtoupper(trim((string)($_POST['to_account_number'] ?? '')));
        $description     = trim((string)($_POST['description'] ?? 'Fund Transfer'));
        $rawCategory     = trim((string)($_POST['category'] ?? 'Others'));
        $category        = in_array($rawCategory, $allowedCategories, true) ? $rawCategory : 'Others';

        if ($fromAccountId <= 0 || $toAccountNumber === '') {
            throw new RuntimeException('Source account and destination account number are required.');
        }

        // Resolve destination account ID from existing accounts table
        $destLookup = $pdo->prepare('SELECT id FROM accounts WHERE account_number = ? LIMIT 1');
        $destLookup->execute([$toAccountNumber]);
        $destRow = $destLookup->fetch();
        if (!$destRow) {
            throw new RuntimeException("Destination account {$toAccountNumber} was not found.");
        }
        $toAccountId = (int)$destRow['id'];

        if ($fromAccountId === $toAccountId) {
            throw new RuntimeException('Self-transfer is not allowed. Source and destination accounts must be different.');
        }

        // Lock both accounts in deterministic ID order to prevent deadlocks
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

        if (!$fromAcc || (int)$fromAcc['user_id'] !== (int)$user['id']) {
            throw new RuntimeException('Unauthorized source account selected.');
        }
        if ($fromAcc['approval_status'] !== 'approved' || $fromAcc['status'] !== 'active') {
            throw new RuntimeException('Your source account is currently ' . $fromAcc['status'] . ' and cannot send funds.');
        }
        if (!$toAcc || $toAcc['approval_status'] !== 'approved' || $toAcc['status'] !== 'active' || $toAcc['user_approval'] !== 'approved' || $toAcc['user_state'] !== 'active') {
            throw new RuntimeException('Recipient account is not approved/active and cannot receive funds.');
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
            throw new RuntimeException('Daily transfer limit exceeded. Remaining limit today: ' . format_bdt($remaining));
        }

        if ((float)$fromAcc['balance'] < $amount) {
            throw new RuntimeException('Insufficient balance in account ' . $fromAcc['account_number'] . '.');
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
            (int)$user['id'],
            $senderTxnId,
            'Transfer Sent',
            format_bdt($amount) . " sent to {$toAcc['full_name']} ({$toAcc['account_number']}). Ref: {$ref}",
            'info',
        ]);
        if ((int)$toAcc['user_id'] !== (int)$user['id']) {
            $notifStmt->execute([
                (int)$toAcc['user_id'],
                $recvTxnId,
                'Funds Received',
                'You received ' . format_bdt($amount) . " from {$user['full_name']}. Ref: {$recvRef}",
                'success',
            ]);
        }

        log_audit($pdo, (int)$user['id'], 'TRANSFER_COMPLETED', "Ref {$ref}: {$fromAcc['account_number']} -> {$toAcc['account_number']} (" . format_bdt($amount) . ')');

        if (evaluate_low_balance_alert($pdo, (int)$fromAcc['user_id'], $fromAcc['account_number'], $senderAfter, $senderTxnId)) {
            $lowBalanceNotice = ' Warning: Your account balance is below 500 BDT. Available balance: ' . format_bdt($senderAfter);
        }
        evaluate_low_balance_alert($pdo, (int)$toAcc['user_id'], $toAcc['account_number'], $recvAfter, $recvTxnId);

        // Auto Fraud Flagging (never blocks or deletes transactions)
        evaluate_transaction_fraud(
            $pdo,
            $senderTxnId,
            (int)$fromAcc['user_id'],
            $fromAccountId,
            $toAccountId,
            $amount,
            $ref
        );

    } elseif ($action === 'deposit') {
        $toAccountId = (int)($_POST['account_id'] ?? 0);
        $description = trim((string)($_POST['description'] ?? 'Online Deposit'));
        $rawCategory = trim((string)($_POST['category'] ?? 'Others'));
        $category    = in_array($rawCategory, $allowedCategories, true) ? $rawCategory : 'Others';

        $lockStmt = $pdo->prepare('SELECT * FROM accounts WHERE id = ? FOR UPDATE');
        $lockStmt->execute([$toAccountId]);
        $acc = $lockStmt->fetch();

        if (!$acc || (int)$acc['user_id'] !== (int)$user['id']) {
            throw new RuntimeException('Unauthorized account selected.');
        }
        if ($acc['approval_status'] !== 'approved' || $acc['status'] !== 'active') {
            throw new RuntimeException('This account is currently ' . $acc['status'] . ' and cannot accept deposits.');
        }

        $before = round((float)$acc['balance'], 2);
        $after  = round($before + $amount, 2);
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
            (int)$user['id'],
            'deposit',
            $category,
            $amount,
            $before,
            $after,
            $description !== '' ? mb_substr($description, 0, 255) : 'Online Deposit',
            'low',
            'completed',
        ]);

        $depTxnId = (int)$pdo->lastInsertId();

        create_notification($pdo, (int)$user['id'], 'Deposit Credited', format_bdt($amount) . " deposited into {$acc['account_number']}.", 'success');
        log_audit($pdo, (int)$user['id'], 'DEPOSIT_COMPLETED', "Ref {$ref}: +" . format_bdt($amount) . " to {$acc['account_number']}");

        if (evaluate_low_balance_alert($pdo, (int)$user['id'], $acc['account_number'], $after, $depTxnId)) {
            $lowBalanceNotice = ' Warning: Your account balance is below 500 BDT. Available balance: ' . format_bdt($after);
        }

    } elseif ($action === 'withdrawal' || $action === 'bill_payment') {
        $fromAccountId = (int)($_POST['account_id'] ?? 0);
        $billerName    = trim((string)($_POST['biller_name'] ?? ''));
        $rawCategory   = trim((string)($_POST['category'] ?? ($action === 'bill_payment' ? 'Bills' : 'Others')));
        $category      = in_array($rawCategory, $allowedCategories, true) ? $rawCategory : ($action === 'bill_payment' ? 'Bills' : 'Others');
        $description   = trim((string)($_POST['description'] ?? ''));

        if ($action === 'bill_payment' && $billerName !== '') {
            $description = $billerName . ($description !== '' ? ' - ' . $description : ' Bill Payment');
        } elseif ($description === '') {
            $description = $action === 'bill_payment' ? 'Utility Bill Payment' : 'Cash Withdrawal';
        }

        $lockStmt = $pdo->prepare('SELECT * FROM accounts WHERE id = ? FOR UPDATE');
        $lockStmt->execute([$fromAccountId]);
        $acc = $lockStmt->fetch();

        if (!$acc || (int)$acc['user_id'] !== (int)$user['id']) {
            throw new RuntimeException('Unauthorized account selected.');
        }
        if ($acc['approval_status'] !== 'approved' || $acc['status'] !== 'active') {
            throw new RuntimeException('This account is currently ' . $acc['status'] . '.');
        }
        if ((float)$acc['balance'] < $amount) {
            throw new RuntimeException('Insufficient funds in account ' . $acc['account_number'] . '.');
        }

        $before = round((float)$acc['balance'], 2);
        $after  = round($before - $amount, 2);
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
            (int)$user['id'],
            'transfer',
            $category,
            $amount,
            $before,
            $after,
            mb_substr($description, 0, 255),
            'low',
            'completed',
        ]);

        $wTxnId = (int)$pdo->lastInsertId();

        $title = $action === 'bill_payment' ? 'Bill Payment Completed' : 'Withdrawal Processed';
        create_notification($pdo, (int)$user['id'], $title, format_bdt($amount) . " debited from {$acc['account_number']} ({$description}).", 'info');
        log_audit($pdo, (int)$user['id'], strtoupper($action), "Ref {$ref}: -" . format_bdt($amount) . " from {$acc['account_number']}");

        if (evaluate_low_balance_alert($pdo, (int)$user['id'], $acc['account_number'], $after, $wTxnId)) {
            $lowBalanceNotice = ' Warning: Your account balance is below 500 BDT. Available balance: ' . format_bdt($after);
        }

        // Auto Fraud Flagging for outgoing withdrawal/bill transfers
        evaluate_transaction_fraud(
            $pdo,
            $wTxnId,
            (int)$user['id'],
            $fromAccountId,
            null,
            $amount,
            $ref
        );

    } elseif ($action === 'goal_contribution') {
        $goalId        = (int)($_POST['goal_id'] ?? 0);
        $fromAccountId = (int)($_POST['account_id'] ?? 0);

        $goalStmt = $pdo->prepare('SELECT * FROM savings_goals WHERE id = ? AND user_id = ? FOR UPDATE');
        $goalStmt->execute([$goalId, $user['id']]);
        $goal = $goalStmt->fetch();
        if (!$goal) {
            throw new RuntimeException('Savings goal not found.');
        }

        $lockIds = array_unique([$fromAccountId, (int)$goal['account_id']]);
        sort($lockIds);
        $accStmt = $pdo->prepare('SELECT * FROM accounts WHERE id = ? AND user_id = ? FOR UPDATE');
        $accs = [];
        foreach ($lockIds as $id) {
            $accStmt->execute([$id, $user['id']]);
            if ($row = $accStmt->fetch()) {
                $accs[$id] = $row;
            }
        }

        $srcAcc  = $accs[$fromAccountId] ?? null;
        $destAcc = $accs[(int)$goal['account_id']] ?? null;
        if (!$srcAcc || $srcAcc['status'] !== 'active') {
            throw new RuntimeException('Source account is invalid or inactive.');
        }
        if (!$destAcc || $destAcc['status'] !== 'active') {
            throw new RuntimeException('Linked goal savings account is inactive.');
        }
        if ((float)$srcAcc['balance'] < $amount) {
            throw new RuntimeException('Insufficient funds in source account.');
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
                $ref, $fromAccountId, (int)$goal['account_id'], (int)$user['id'],
                'transfer', 'Others', $amount, $srcBefore, $srcAfter,
                "Savings Goal Contribution: {$goal['goal_name']}", 'low', 'completed',
            ]);
            $ins->execute([
                generate_reference('RCV'), (int)$goal['account_id'], $fromAccountId, (int)$user['id'],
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
            (int)$user['id'],
            $goalStatus === 'completed' ? 'Savings Goal Reached!' : 'Savings Goal Updated',
            'Added ' . format_bdt($amount) . " toward '{$goal['goal_name']}'.",
            'success'
        );

        $pdo->commit();
        set_flash('success', 'Savings goal updated with ' . format_bdt($amount) . ($ref !== '' ? " (Ref: {$ref})." : '.'));
        redirect($returnPath);

    } elseif ($action === 'loan_repayment') {
        if (!finsmart_table_exists($pdo, 'loans')) {
            throw new RuntimeException('Smart Loans table is not initialized yet. Please run database/migrate.php.');
        }
        $loanId        = (int)($_POST['loan_id'] ?? 0);
        $fromAccountId = (int)($_POST['account_id'] ?? 0);

        $loanStmt = $pdo->prepare('SELECT * FROM loans WHERE id = ? AND user_id = ? FOR UPDATE');
        $loanStmt->execute([$loanId, $user['id']]);
        $loan = $loanStmt->fetch();

        if (!$loan || $loan['status'] !== 'approved' || (float)$loan['remaining_balance'] <= 0) {
            throw new RuntimeException('Selected loan is not eligible for repayment.');
        }

        $accStmt = $pdo->prepare('SELECT * FROM accounts WHERE id = ? AND user_id = ? FOR UPDATE');
        $accStmt->execute([$fromAccountId, $user['id']]);
        $acc = $accStmt->fetch();

        if (!$acc || $acc['approval_status'] !== 'approved' || $acc['status'] !== 'active') {
            throw new RuntimeException('Selected repayment account is invalid or inactive.');
        }

        $remaining = round((float)$loan['remaining_balance'], 2);
        $payAmount = min($amount, $remaining);
        if ((float)$acc['balance'] < $payAmount) {
            throw new RuntimeException('Insufficient funds in account ' . $acc['account_number'] . '.');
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
            (int)$user['id'],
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
            (int)$user['id'],
            $newLoanState === 'paid_off' ? 'Loan Paid Off!' : 'Loan Payment Processed',
            format_bdt($payAmount) . " applied to loan {$loan['loan_reference']}. Remaining: " . format_bdt($newRemaining) . '.',
            'success'
        );
        log_audit($pdo, (int)$user['id'], 'LOAN_REPAYMENT', "Ref {$ref}: Paid " . format_bdt($payAmount) . " toward {$loan['loan_reference']}");

        if (evaluate_low_balance_alert($pdo, (int)$user['id'], $acc['account_number'], $after, $payTxnId)) {
            $lowBalanceNotice = ' Warning: Your account balance is below 500 BDT. Available balance: ' . format_bdt($after);
        }
    } else {
        throw new RuntimeException('Unsupported transaction action.');
    }

    $pdo->commit();
    if ($lowBalanceNotice !== '') {
        set_flash('danger', "Transaction completed (Ref: {$ref})." . $lowBalanceNotice);
    } else {
        set_flash('success', "Transaction completed successfully! Reference: {$ref}");
    }
    redirect('receipts/view.php?ref=' . urlencode($ref));
} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    $fail($e->getMessage());
}
