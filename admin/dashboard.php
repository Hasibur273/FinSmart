<?php
/**
 * FinSmart - Admin Executive Dashboard & Admin Deposit System
 * Protected by role-based authentication (admin + approved + active).
 */

declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
$admin = require_role('admin');
$pdo   = getDB();

// ---------------------------------------------------------------------------
// Handle Admin Fraud Monitoring Actions (Mark Reviewed / Run Fraud Scan)
// ---------------------------------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'review_fraud_alert') {
    require_csrf();
    $alertId = (int)($_POST['alert_id'] ?? 0);
    $notes   = trim((string)($_POST['resolution_notes'] ?? 'Reviewed by Administrator'));

    $aStmt = $pdo->prepare('SELECT id, user_id, transaction_id, fraud_status FROM fraud_alerts WHERE id = ? LIMIT 1');
    $aStmt->execute([$alertId]);
    $alertRow = $aStmt->fetch();

    if (!$alertRow) {
        set_flash('danger', 'Fraud alert record not found.');
    } else {
        $pdo->prepare(
            "UPDATE fraud_alerts
             SET fraud_status = 'resolved', reviewed_by = ?, reviewed_at = NOW(), resolution_notes = ?
             WHERE id = ?"
        )->execute([$admin['id'], mb_substr($notes ?: 'Reviewed by Administrator', 0, 255), $alertId]);

        $pdo->prepare(
            "UPDATE notifications
             SET is_read = 1, read_at = NOW()
             WHERE related_fraud_alert_id = ? AND is_read = 0"
        )->execute([$alertId]);

        log_audit($pdo, (int)$admin['id'], 'FRAUD_ALERT_REVIEWED', "Marked fraud_alert #{$alertId} (txn #{$alertRow['transaction_id']}) as Reviewed");
        set_flash('success', "Fraud alert #{$alertId} marked as Reviewed.");
    }
    redirect('admin/dashboard.php#fraud-monitoring');
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'scan_fraud') {
    require_csrf();
    $newlyFlagged = scan_transactions_for_fraud($pdo);
    log_audit($pdo, (int)$admin['id'], 'FRAUD_SCAN_EXECUTED', "Manual scan flagged {$newlyFlagged} transaction(s)");
    set_flash('info', "Fraud scan complete: {$newlyFlagged} new suspicious/high-risk transaction(s) flagged.");
    redirect('admin/dashboard.php#fraud-monitoring');
}

// ---------------------------------------------------------------------------
// Handle Admin Deposit POST Request (Admin-Only, Atomic, Row-Locked, Idempotent)
// ---------------------------------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'admin_deposit') {
    require_csrf();

    if (($admin['role'] ?? '') !== 'admin') {
        set_flash('danger', 'Unauthorized: Only Admin users can perform deposits.');
        redirect('login.php');
    }

    $depositToken = trim((string)($_POST['deposit_token'] ?? ''));
    if ($depositToken === '' || empty($_SESSION['deposit_tokens'][$depositToken])) {
        set_flash('warning', 'Duplicate or expired deposit submission blocked. Please verify Deposit History before retrying.');
        redirect('admin/dashboard.php#admin-deposit');
    }
    // Consume single-use idempotency token immediately before processing
    unset($_SESSION['deposit_tokens'][$depositToken]);

    $accountId   = (int)($_POST['account_id'] ?? 0);
    $rawAmount   = trim((string)($_POST['amount'] ?? ''));
    $description = trim((string)($_POST['description'] ?? ''));

    if ($accountId <= 0) {
        set_flash('danger', 'Please select a valid approved customer account.');
        redirect('admin/dashboard.php#admin-deposit');
    }

    if ($rawAmount === '' || !is_numeric($rawAmount)) {
        set_flash('danger', 'Please enter a valid numeric deposit amount in BDT.');
        redirect('admin/dashboard.php#admin-deposit');
    }

    $amount = round((float)$rawAmount, 2);
    if ($amount <= 0.00) {
        set_flash('danger', 'Deposit amount must be greater than zero (0.00 BDT).');
        redirect('admin/dashboard.php#admin-deposit');
    }
    if ($amount > 100000000.00) {
        set_flash('danger', 'Deposit amount exceeds the single-transaction ceiling.');
        redirect('admin/dashboard.php#admin-deposit');
    }

    $finalDescription = $description !== ''
        ? mb_substr($description, 0, 255)
        : 'Admin Deposit (BDT)';

    try {
        $pdo->beginTransaction();

        // Lock selected customer account row to prevent concurrent deposit race conditions
        $lockStmt = $pdo->prepare(
            'SELECT a.id, a.user_id, a.account_number, a.account_type, a.balance, a.currency,
                    a.approval_status AS account_approval, a.status AS account_state,
                    u.full_name, u.email, u.role, u.approval_status AS user_approval, u.account_status AS user_state
             FROM accounts a
             JOIN users u ON u.id = a.user_id
             WHERE a.id = ?
             FOR UPDATE'
        );
        $lockStmt->execute([$accountId]);
        $targetAccount = $lockStmt->fetch();

        if (!$targetAccount) {
            throw new RuntimeException('Selected customer account was not found.');
        }
        if ($targetAccount['role'] !== 'customer' || $targetAccount['user_approval'] !== 'approved' || $targetAccount['user_state'] !== 'active') {
            throw new RuntimeException('Deposits are allowed only for approved, active customer accounts.');
        }
        if ($targetAccount['account_approval'] !== 'approved' || $targetAccount['account_state'] !== 'active') {
            throw new RuntimeException("Account {$targetAccount['account_number']} is not approved and active.");
        }

        $balanceBefore = round((float)$targetAccount['balance'], 2);
        $balanceAfter  = round($balanceBefore + $amount, 2);

        // Update customer account balance
        $updStmt = $pdo->prepare('UPDATE accounts SET balance = ? WHERE id = ?');
        $updStmt->execute([$balanceAfter, $accountId]);

        // Generate guaranteed-unique transaction reference ID
        $refCheckStmt = $pdo->prepare('SELECT id FROM transactions WHERE reference_no = ? LIMIT 1');
        do {
            $referenceNo = 'DEP' . date('YmdHis') . strtoupper(bin2hex(random_bytes(3)));
            $refCheckStmt->execute([$referenceNo]);
        } while ($refCheckStmt->fetch());

        // Record deposit transaction (transaction_type = DEPOSIT, explicit NOW() timestamp)
        $txnStmt = $pdo->prepare(
            'INSERT INTO transactions (
                reference_no, account_id, related_account_id, user_id,
                transaction_type, category, amount, fee,
                balance_before, balance_after, description,
                fraud_risk_status, status, created_at
             ) VALUES (?, ?, NULL, ?, ?, ?, ?, 0.00, ?, ?, ?, ?, ?, NOW())'
        );
        $txnStmt->execute([
            $referenceNo,
            $accountId,
            (int)$targetAccount['user_id'],
            'DEPOSIT',
            'Others',
            $amount,
            $balanceBefore,
            $balanceAfter,
            $finalDescription,
            'low',
            'completed',
        ]);
        $txnId = (int)$pdo->lastInsertId();

        // Notify customer about the credited deposit
        $notifStmt = $pdo->prepare(
            'INSERT INTO notifications (user_id, related_transaction_id, title, message, type)
             VALUES (?, ?, ?, ?, ?)'
        );
        $notifStmt->execute([
            (int)$targetAccount['user_id'],
            $txnId,
            'Admin Deposit Credited',
            format_bdt($amount) . " was deposited into your {$targetAccount['account_type']} account ({$targetAccount['account_number']}). Ref: {$referenceNo}.",
            'success',
        ]);

        // Check updated balance immediately against 500 BDT threshold (clears prior alert if >= 500 BDT)
        evaluate_low_balance_alert($pdo, (int)$targetAccount['user_id'], $targetAccount['account_number'], $balanceAfter, $txnId);

        log_audit(
            $pdo,
            (int)$admin['id'],
            'ADMIN_DEPOSIT',
            "Ref {$referenceNo}: Deposited " . format_bdt($amount) . " to {$targetAccount['account_number']} (User #{$targetAccount['user_id']}). Balance: {$balanceBefore} -> {$balanceAfter}"
        );

        $pdo->commit();

        $_SESSION['last_deposit_summary'] = [
            'reference_no'   => $referenceNo,
            'customer_name'  => $targetAccount['full_name'],
            'customer_email' => $targetAccount['email'],
            'account_number' => $targetAccount['account_number'],
            'account_type'   => $targetAccount['account_type'],
            'amount'         => $amount,
            'balance_before' => $balanceBefore,
            'balance_after'  => $balanceAfter,
            'description'    => $finalDescription,
            'created_at'     => date('Y-m-d H:i:s'),
        ];

        set_flash(
            'success',
            'Deposit completed! Credited ' . format_bdt($amount) . " to {$targetAccount['full_name']} ({$targetAccount['account_number']}). Updated Balance: " . format_bdt($balanceAfter) . " (Ref: {$referenceNo})."
        );
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('Admin Deposit Error: ' . $e->getMessage());
        set_flash('danger', 'Deposit failed: ' . $e->getMessage());
    }

    redirect('admin/dashboard.php#admin-deposit');
}

// Retrieve one-time updated balance receipt banner if present
$lastDepositSummary = $_SESSION['last_deposit_summary'] ?? null;
unset($_SESSION['last_deposit_summary']);

// Issue a fresh single-use idempotency token for the Admin Deposit form
if (empty($_SESSION['deposit_tokens']) || !is_array($_SESSION['deposit_tokens'])) {
    $_SESSION['deposit_tokens'] = [];
}
if (count($_SESSION['deposit_tokens']) >= 10) {
    $_SESSION['deposit_tokens'] = array_slice($_SESSION['deposit_tokens'], -9, null, true);
}
$depositToken = bin2hex(random_bytes(16));
$_SESSION['deposit_tokens'][$depositToken] = time();

// ---------------------------------------------------------------------------
// Dashboard Metrics & Charts
// ---------------------------------------------------------------------------
$totalDeposits     = (float)$pdo->query("SELECT COALESCE(SUM(balance), 0) FROM accounts WHERE status != 'closed'")->fetchColumn();
$approvedCustomers = (int)$pdo->query("SELECT COUNT(*) FROM users WHERE role = 'customer' AND approval_status = 'approved'")->fetchColumn();
$pendingCustomers  = (int)$pdo->query("SELECT COUNT(*) FROM users WHERE role = 'customer' AND approval_status = 'pending'")->fetchColumn();
$flaggedAlerts     = (int)$pdo->query("SELECT COUNT(*) FROM fraud_alerts WHERE fraud_status IN ('flagged', 'under_review')")->fetchColumn();
$todayVolume       = (float)$pdo->query("SELECT COALESCE(SUM(amount), 0) FROM transactions WHERE DATE(created_at) = CURDATE() AND status = 'completed'")->fetchColumn();

// Approved customers & active accounts for Admin Deposit selector
$approvedAccStmt = $pdo->prepare(
    "SELECT a.id, a.account_number, a.account_type, a.balance, a.currency,
            u.id AS user_id, u.full_name, u.email
     FROM accounts a
     JOIN users u ON u.id = a.user_id
     WHERE u.role = ?
       AND u.approval_status = ?
       AND u.account_status = ?
       AND a.approval_status = ?
       AND a.status = ?
     ORDER BY u.full_name ASC, a.account_number ASC"
);
$approvedAccStmt->execute(['customer', 'approved', 'active', 'approved', 'active']);
$approvedAccounts = $approvedAccStmt->fetchAll();

// Deposit History Search & Filtering (Prepared Statements)
$depSearch    = trim((string)($_GET['deposit_q'] ?? ''));
$depAccountId = (int)($_GET['deposit_account_id'] ?? 0);
$depDateFrom  = trim((string)($_GET['deposit_from'] ?? ''));
$depDateTo    = trim((string)($_GET['deposit_to'] ?? ''));

$depWhere  = ["t.transaction_type = 'deposit'"];
$depParams = [];

if ($depSearch !== '') {
    $depWhere[] = '(t.reference_no LIKE ? OR u.full_name LIKE ? OR u.email LIKE ? OR a.account_number LIKE ? OR t.description LIKE ?)';
    $like = '%' . $depSearch . '%';
    array_push($depParams, $like, $like, $like, $like, $like);
}
if ($depAccountId > 0) {
    $depWhere[]  = 't.account_id = ?';
    $depParams[] = $depAccountId;
}
if ($depDateFrom !== '') {
    $depWhere[]  = 'DATE(t.created_at) >= ?';
    $depParams[] = $depDateFrom;
}
if ($depDateTo !== '') {
    $depWhere[]  = 'DATE(t.created_at) <= ?';
    $depParams[] = $depDateTo;
}

$depWhereSql = 'WHERE ' . implode(' AND ', $depWhere);
$depHistStmt = $pdo->prepare(
    "SELECT t.*, a.account_number, a.account_type, a.balance AS current_account_balance,
            u.full_name, u.email
     FROM transactions t
     JOIN accounts a ON a.id = t.account_id
     JOIN users u ON u.id = t.user_id
     {$depWhereSql}
     ORDER BY t.created_at DESC, t.id DESC
     LIMIT 50"
);
$depHistStmt->execute($depParams);
$depositHistory = $depHistStmt->fetchAll();

// Account type distribution for Chart.js
$distStmt = $pdo->query("SELECT account_type, COALESCE(SUM(balance), 0) AS total_bal FROM accounts WHERE status != 'closed' GROUP BY account_type");
$distLabels   = [];
$distBalances = [];
foreach ($distStmt->fetchAll() as $r) {
    $distLabels[]   = ucfirst($r['account_type']);
    $distBalances[] = (float)$r['total_bal'];
}

// 6-month platform transaction volume
$monthMap = [];
for ($i = 5; $i >= 0; $i--) {
    $ym = date('Y-m', strtotime("-{$i} months"));
    $monthMap[$ym] = ['label' => date('M Y', strtotime($ym . '-01')), 'volume' => 0.0];
}
$volStmt = $pdo->query(
    "SELECT DATE_FORMAT(created_at, '%Y-%m') AS ym, SUM(amount) AS vol
     FROM transactions
     WHERE status = 'completed' AND created_at >= DATE_SUB(DATE_FORMAT(CURDATE(), '%Y-%m-01'), INTERVAL 5 MONTH)
     GROUP BY ym ORDER BY ym ASC"
);
foreach ($volStmt->fetchAll() as $r) {
    if (isset($monthMap[$r['ym']])) {
        $monthMap[$r['ym']]['volume'] = (float)$r['vol'];
    }
}
$volLabels = array_column($monthMap, 'label');
$volValues = array_column($monthMap, 'volume');

// Pending customer registrations awaiting approval
$pendingStmt = $pdo->query(
    "SELECT u.id, u.full_name, u.email, u.phone, u.address, u.created_at,
            MIN(a.account_number) AS account_number, MIN(a.account_type) AS account_type
     FROM users u
     LEFT JOIN accounts a ON a.user_id = u.id
     WHERE u.role = 'customer' AND u.approval_status = 'pending'
     GROUP BY u.id
     ORDER BY u.created_at ASC
     LIMIT 6"
);
$pendingList = $pendingStmt->fetchAll();

// Recent global transactions
$recentTxns = $pdo->query(
    'SELECT t.*, a.account_number AS primary_acc, ra.account_number AS related_acc
     FROM transactions t
     JOIN accounts a ON a.id = t.account_id
     LEFT JOIN accounts ra ON ra.id = t.related_account_id
     ORDER BY t.created_at DESC LIMIT 8'
)->fetchAll();

// Fraud Monitoring List (actual transactions + fraud_alerts from MySQL)
$fraudFilter = (string)($_GET['fraud_filter'] ?? 'all');
$fraudWhere  = '';
$fraudParams = [];
if ($fraudFilter === 'flagged') {
    $fraudWhere = "WHERE fa.fraud_status IN ('flagged', 'under_review')";
} elseif ($fraudFilter === 'resolved') {
    $fraudWhere = "WHERE fa.fraud_status = 'resolved'";
}

$fraudStmt = $pdo->prepare(
    "SELECT fa.id AS alert_id, fa.user_id AS customer_id, fa.account_id, fa.transaction_id,
            fa.alert_type, fa.risk_score, fa.risk_level, fa.fraud_status, fa.description AS reason,
            fa.reviewed_by, fa.reviewed_at, fa.resolution_notes, fa.created_at AS alert_created_at,
            t.reference_no, t.amount, t.created_at AS txn_date, t.fraud_risk_status,
            u.full_name AS customer_name, u.email AS customer_email,
            a.account_number,
            rev.full_name AS reviewer_name
     FROM fraud_alerts fa
     JOIN users u ON u.id = fa.user_id
     JOIN accounts a ON a.id = fa.account_id
     LEFT JOIN transactions t ON t.id = fa.transaction_id
     LEFT JOIN users rev ON rev.id = fa.reviewed_by
     {$fraudWhere}
     ORDER BY FIELD(fa.fraud_status, 'flagged', 'under_review', 'confirmed_fraud', 'false_positive', 'resolved'), fa.created_at DESC
     LIMIT 50"
);
$fraudStmt->execute($fraudParams);
$fraudAlertsList = $fraudStmt->fetchAll();

$pageTitle  = 'Admin Overview';
$layoutMode = 'portal';
$activeNav  = 'dashboard';
require_once __DIR__ . '/../includes/header.php';
?>

<div class="row g-3 g-lg-4 mb-4">
    <div class="col-sm-6 col-xl-3">
        <div class="card border-0 shadow-sm rounded-4 p-4 kpi-card kpi-primary text-white h-100">
            <div class="d-flex justify-content-between align-items-start">
                <div>
                    <div class="small text-white-50">Total Deposits Held</div>
                    <div class="h3 fw-extrabold mt-1 mb-0"><?= e(format_bdt($totalDeposits)) ?></div>
                </div>
                <span class="kpi-icon bg-white bg-opacity-20"><i class="bi bi-bank"></i></span>
            </div>
            <div class="small text-white-50 mt-3"><a href="#admin-deposit" class="text-white text-decoration-none fw-semibold">Credit customer account &rarr;</a></div>
        </div>
    </div>
    <div class="col-sm-6 col-xl-3">
        <div class="card border-0 shadow-sm rounded-4 p-4 h-100">
            <div class="d-flex justify-content-between align-items-start">
                <div>
                    <div class="small text-muted">Pending Customer Approvals</div>
                    <div class="h3 fw-bold text-warning-emphasis mt-1 mb-0"><?= $pendingCustomers ?></div>
                </div>
                <span class="kpi-icon bg-warning-subtle text-warning-emphasis"><i class="bi bi-person-check"></i></span>
            </div>
            <div class="small mt-3">
                <a href="<?= e(base_url('admin/users.php?status=pending')) ?>" class="text-decoration-none fw-semibold">
                    Review queue (<?= $approvedCustomers ?> approved) &rarr;
                </a>
            </div>
        </div>
    </div>
    <div class="col-sm-6 col-xl-3">
        <div class="card border-0 shadow-sm rounded-4 p-4 h-100">
            <div class="d-flex justify-content-between align-items-start">
                <div>
                    <div class="small text-muted">Flagged Fraud Alerts</div>
                    <div class="h3 fw-bold text-danger mt-1 mb-0"><?= $flaggedAlerts ?></div>
                </div>
                <span class="kpi-icon bg-danger-subtle text-danger"><i class="bi bi-shield-exclamation"></i></span>
            </div>
            <div class="small text-muted mt-3">Active compliance monitoring</div>
        </div>
    </div>
    <div class="col-sm-6 col-xl-3">
        <div class="card border-0 shadow-sm rounded-4 p-4 h-100">
            <div class="d-flex justify-content-between align-items-start">
                <div>
                    <div class="small text-muted">Today's Ledger Volume</div>
                    <div class="h3 fw-bold text-success mt-1 mb-0"><?= e(format_bdt($todayVolume)) ?></div>
                </div>
                <span class="kpi-icon bg-success-subtle text-success"><i class="bi bi-activity"></i></span>
            </div>
            <div class="small text-muted mt-3">Completed transactions today</div>
        </div>
    </div>
</div>

<!-- =========================================================================
     Step 5: Admin Deposit System (Deposit Form + Updated Balance + History)
     ========================================================================= -->
<section id="admin-deposit" class="mb-4">
    <?php if ($lastDepositSummary): ?>
        <div class="card border-success border-2 shadow-sm rounded-4 p-4 mb-4 bg-success-subtle bg-opacity-10">
            <div class="d-flex flex-wrap justify-content-between align-items-start gap-3">
                <div>
                    <span class="badge bg-success rounded-pill px-3 py-1 mb-2"><i class="bi bi-check-circle-fill me-1"></i> Deposit Recorded</span>
                    <h5 class="fw-bold text-dark mb-1">
                        <?= e($lastDepositSummary['customer_name']) ?> (<?= e($lastDepositSummary['account_number']) ?>)
                    </h5>
                    <div class="small text-muted">
                        Ref: <span class="font-mono fw-semibold text-dark"><?= e($lastDepositSummary['reference_no']) ?></span>
                        &bull; <?= e($lastDepositSummary['created_at']) ?>
                        &bull; Memo: <?= e($lastDepositSummary['description']) ?>
                    </div>
                </div>
                <div class="text-md-end">
                    <div class="small text-muted">Updated Customer Balance</div>
                    <div class="h3 fw-extrabold text-success mb-0"><?= e(format_bdt($lastDepositSummary['balance_after'])) ?></div>
                    <div class="small text-muted">
                        Previous: <?= e(format_bdt($lastDepositSummary['balance_before'])) ?> + <?= e(format_bdt($lastDepositSummary['amount'])) ?>
                    </div>
                </div>
            </div>
        </div>
    <?php endif; ?>

    <div class="row g-4">
        <!-- Admin Deposit Form -->
        <div class="col-lg-5">
            <div class="card border-0 shadow-sm rounded-4 p-4 h-100">
                <div class="d-flex align-items-center gap-2 mb-2">
                    <span class="kpi-icon bg-primary-subtle text-primary"><i class="bi bi-cash-stack"></i></span>
                    <div>
                        <h5 class="fw-bold mb-0">Admin Deposit Funds (BDT)</h5>
                        <div class="small text-muted">Credit an approved customer bank account atomically</div>
                    </div>
                </div>

                <?php if (empty($approvedAccounts)): ?>
                    <div class="alert alert-warning border-0 small mt-3 mb-0">
                        No approved active customer accounts are currently available for deposit.
                    </div>
                <?php else: ?>
                    <form method="POST" action="<?= e(base_url('admin/dashboard.php')) ?>" id="adminDepositForm" class="mt-3 needs-confirm" data-confirm="Confirm depositing these funds into the selected customer account?">
                        <?= csrf_field() ?>
                        <input type="hidden" name="action" value="admin_deposit">
                        <input type="hidden" name="deposit_token" value="<?= e($depositToken) ?>">

                        <div class="mb-3">
                            <label for="deposit_account_id" class="form-label small fw-semibold">Approved Customer Account <span class="text-danger">*</span></label>
                            <select class="form-select" id="deposit_account_id" name="account_id" required>
                                <option value="">-- Select Approved Customer Account --</option>
                                <?php foreach ($approvedAccounts as $acc): ?>
                                    <option value="<?= (int)$acc['id'] ?>"
                                            data-balance="<?= e(number_format((float)$acc['balance'], 2)) ?>"
                                            data-owner="<?= e($acc['full_name']) ?>"
                                            data-accnum="<?= e($acc['account_number']) ?>">
                                        <?= e($acc['full_name']) ?> &mdash; <?= e($acc['account_number']) ?> (<?= e(ucfirst($acc['account_type'])) ?> | Bal: &#2547;<?= e(number_format((float)$acc['balance'], 2)) ?>)
                                    </option>
                                <?php endforeach; ?>
                            </select>
                            <div id="selectedAccountBalanceInfo" class="small text-muted mt-1">Select an account to view its current balance.</div>
                        </div>

                        <div class="mb-3">
                            <label for="deposit_amount" class="form-label small fw-semibold">Deposit Amount (BDT) <span class="text-danger">*</span></label>
                            <div class="input-group">
                                <span class="input-group-text bg-light fw-bold">BDT &#2547;</span>
                                <input type="number" class="form-control" id="deposit_amount" name="amount" min="0.01" max="100000000" step="0.01" placeholder="0.00" required>
                            </div>
                        </div>

                        <div class="mb-4">
                            <label for="deposit_description" class="form-label small fw-semibold">Deposit Description (Optional)</label>
                            <input type="text" class="form-control" id="deposit_description" name="description" maxlength="255" placeholder="e.g. Branch Cash Deposit / Opening Balance">
                        </div>

                        <button type="submit" id="adminDepositSubmitBtn" class="btn btn-primary w-100 py-2 rounded-pill fw-semibold">
                            <i class="bi bi-plus-circle-fill me-1"></i> Credit Account (BDT)
                        </button>
                    </form>
                <?php endif; ?>
            </div>
        </div>

        <!-- Deposit History with Search & Filtering -->
        <div class="col-lg-7">
            <div class="card border-0 shadow-sm rounded-4 p-4 h-100">
                <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
                    <div>
                        <h5 class="fw-bold mb-0">Deposit History</h5>
                        <div class="small text-muted">Search and filter all recorded DEPOSIT transactions</div>
                    </div>
                    <span class="badge bg-primary-subtle text-primary rounded-pill px-3"><?= count($depositHistory) ?> record(s)</span>
                </div>

                <form method="GET" action="<?= e(base_url('admin/dashboard.php')) ?>#admin-deposit" class="row g-2 align-items-end mb-3">
                    <div class="col-md-4">
                        <label class="form-label small fw-semibold mb-1">Search</label>
                        <input type="text" class="form-control form-control-sm" name="deposit_q" value="<?= e($depSearch) ?>" placeholder="Ref, customer, account, memo...">
                    </div>
                    <div class="col-md-3">
                        <label class="form-label small fw-semibold mb-1">Customer Account</label>
                        <select class="form-select form-select-sm" name="deposit_account_id">
                            <option value="">All Accounts</option>
                            <?php foreach ($approvedAccounts as $acc): ?>
                                <option value="<?= (int)$acc['id'] ?>" <?= $depAccountId === (int)$acc['id'] ? 'selected' : '' ?>>
                                    <?= e($acc['full_name']) ?> (<?= e($acc['account_number']) ?>)
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="col-md-2">
                        <label class="form-label small fw-semibold mb-1">From</label>
                        <input type="date" class="form-control form-control-sm" name="deposit_from" value="<?= e($depDateFrom) ?>">
                    </div>
                    <div class="col-md-2">
                        <label class="form-label small fw-semibold mb-1">To</label>
                        <input type="date" class="form-control form-control-sm" name="deposit_to" value="<?= e($depDateTo) ?>">
                    </div>
                    <div class="col-md-1 d-grid">
                        <button type="submit" class="btn btn-sm btn-primary" title="Filter"><i class="bi bi-search"></i></button>
                    </div>
                </form>

                <?php if ($depSearch !== '' || $depAccountId > 0 || $depDateFrom !== '' || $depDateTo !== ''): ?>
                    <div class="mb-2">
                        <a href="<?= e(base_url('admin/dashboard.php#admin-deposit')) ?>" class="btn btn-sm btn-light border rounded-pill px-3">
                            <i class="bi bi-x-circle me-1"></i> Clear Filters
                        </a>
                    </div>
                <?php endif; ?>

                <div class="table-responsive" style="max-height: 350px; overflow-y: auto;">
                    <table class="table table-hover align-middle mb-0 small">
                        <thead class="table-light text-muted text-uppercase">
                            <tr>
                                <th>Transaction ID</th>
                                <th>Customer &amp; Account</th>
                                <th>Description</th>
                                <th class="text-end">Amount (BDT)</th>
                                <th class="text-end">Updated Balance</th>
                                <th>Date &amp; Time</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if (empty($depositHistory)): ?>
                                <tr><td colspan="6" class="text-center text-muted py-4">No matching deposit records found.</td></tr>
                            <?php else: ?>
                                <?php foreach ($depositHistory as $d): ?>
                                    <tr>
                                        <td>
                                            <div class="font-mono fw-semibold text-dark"><?= e($d['reference_no']) ?></div>
                                            <span class="badge bg-success-subtle text-success border border-success-subtle"><?= e(strtoupper($d['transaction_type'])) ?></span>
                                        </td>
                                        <td>
                                            <div class="fw-semibold text-dark"><?= e($d['full_name']) ?></div>
                                            <div class="font-mono text-muted" style="font-size: 0.75rem;"><?= e($d['account_number']) ?></div>
                                        </td>
                                        <td class="text-muted"><?= e($d['description'] ?: '—') ?></td>
                                        <td class="text-end fw-bold text-success">+<?= e(format_bdt($d['amount'])) ?></td>
                                        <td class="text-end fw-semibold text-dark"><?= e(format_bdt($d['balance_after'])) ?></td>
                                        <td class="text-muted text-nowrap"><?= e(date('M d, Y H:i:s', strtotime($d['created_at']))) ?></td>
                                    </tr>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>
</section>

<!-- Pending Customer Approval Queue -->
<div class="card border-0 shadow-sm rounded-4 p-4 mb-4">
    <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
        <div>
            <h5 class="fw-bold mb-0">Pending Customer Registrations</h5>
            <div class="small text-muted">Approve or reject new customers before they can sign in.</div>
        </div>
        <a href="<?= e(base_url('admin/users.php')) ?>" class="btn btn-sm btn-light border rounded-pill px-3">All Users &amp; KYC</a>
    </div>
    <div class="table-responsive">
        <table class="table table-hover align-middle mb-0 small">
            <thead class="table-light text-muted text-uppercase">
                <tr>
                    <th>Customer</th>
                    <th>Phone &amp; Address</th>
                    <th>Requested Account</th>
                    <th>Registered</th>
                    <th class="text-end">Decision</th>
                </tr>
            </thead>
            <tbody>
                <?php if (empty($pendingList)): ?>
                    <tr><td colspan="5" class="text-center text-muted py-4">No pending customer registrations right now.</td></tr>
                <?php else: ?>
                    <?php foreach ($pendingList as $p): ?>
                        <tr>
                            <td>
                                <div class="fw-semibold text-dark"><?= e($p['full_name']) ?></div>
                                <div class="text-muted"><?= e($p['email']) ?></div>
                            </td>
                            <td>
                                <div><?= e($p['phone']) ?></div>
                                <div class="text-muted"><?= e($p['address'] ?: '—') ?></div>
                            </td>
                            <td>
                                <span class="font-mono fw-semibold"><?= e($p['account_number'] ?: '—') ?></span>
                                <div class="text-muted text-capitalize"><?= e($p['account_type'] ?: '') ?></div>
                            </td>
                            <td class="text-muted"><?= e(date('M d, Y H:i', strtotime($p['created_at']))) ?></td>
                            <td class="text-end">
                                <div class="d-inline-flex gap-1">
                                    <form method="POST" action="<?= e(base_url('admin/users.php')) ?>" class="m-0">
                                        <?= csrf_field() ?>
                                        <input type="hidden" name="action" value="approve_customer">
                                        <input type="hidden" name="user_id" value="<?= (int)$p['id'] ?>">
                                        <input type="hidden" name="return_to" value="admin/dashboard.php">
                                        <button type="submit" class="btn btn-sm btn-success rounded-pill px-3">Approve</button>
                                    </form>
                                    <form method="POST" action="<?= e(base_url('admin/users.php')) ?>" class="m-0 needs-confirm" data-confirm="Reject customer <?= e($p['full_name']) ?>?">
                                        <?= csrf_field() ?>
                                        <input type="hidden" name="action" value="reject_customer">
                                        <input type="hidden" name="user_id" value="<?= (int)$p['id'] ?>">
                                        <input type="hidden" name="return_to" value="admin/dashboard.php">
                                        <button type="submit" class="btn btn-sm btn-outline-danger rounded-pill px-3">Reject</button>
                                    </form>
                                </div>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
</div>

<!-- Charts Row -->
<div class="row g-4 mb-4">
    <div class="col-lg-8">
        <div class="card border-0 shadow-sm rounded-4 p-4 h-100">
            <h5 class="fw-bold mb-3">6-Month System Transaction Volume</h5>
            <div style="height: 280px;">
                <canvas id="adminVolumeChart"></canvas>
            </div>
        </div>
    </div>
    <div class="col-lg-4">
        <div class="card border-0 shadow-sm rounded-4 p-4 h-100">
            <h5 class="fw-bold mb-3">Balances by Account Type</h5>
            <div style="height: 250px;">
                <canvas id="adminDistChart"></canvas>
            </div>
        </div>
    </div>
</div>

<!-- =========================================================================
     Step 9: Admin Fraud Monitoring Section
     ========================================================================= -->
<section id="fraud-monitoring" class="card border-0 shadow-sm rounded-4 p-4 mb-4">
    <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
        <div>
            <h5 class="fw-bold mb-0"><i class="bi bi-shield-exclamation text-danger me-2"></i>Fraud Monitoring</h5>
            <div class="small text-muted">
                Automated risk analysis on MySQL transactions (Large &ge; <?= e(format_bdt(FRAUD_LARGE_TRANSFER_SUSPICIOUS)) ?>, Rapid &ge; <?= FRAUD_RAPID_TXN_THRESHOLD ?> in <?= FRAUD_RAPID_WINDOW_MINUTES ?>m, Repeat Recipient &ge; <?= FRAUD_REPEAT_RECIPIENT_THRESHOLD ?> in <?= FRAUD_RAPID_WINDOW_MINUTES ?>m)
            </div>
        </div>
        <div class="d-flex flex-wrap align-items-center gap-2">
            <div class="btn-group btn-group-sm" role="group">
                <a href="<?= e(base_url('admin/dashboard.php?fraud_filter=all#fraud-monitoring')) ?>" class="btn <?= $fraudFilter === 'all' ? 'btn-primary' : 'btn-outline-secondary' ?>">All</a>
                <a href="<?= e(base_url('admin/dashboard.php?fraud_filter=flagged#fraud-monitoring')) ?>" class="btn <?= $fraudFilter === 'flagged' ? 'btn-danger' : 'btn-outline-secondary' ?>">Flagged</a>
                <a href="<?= e(base_url('admin/dashboard.php?fraud_filter=resolved#fraud-monitoring')) ?>" class="btn <?= $fraudFilter === 'resolved' ? 'btn-success' : 'btn-outline-secondary' ?>">Reviewed</a>
            </div>
            <form method="POST" action="<?= e(base_url('admin/dashboard.php')) ?>" class="m-0">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="scan_fraud">
                <button type="submit" class="btn btn-sm btn-outline-dark rounded-pill px-3">
                    <i class="bi bi-radar me-1"></i> Scan Transactions
                </button>
            </form>
        </div>
    </div>

    <div class="table-responsive">
        <table class="table table-hover align-middle mb-0 small">
            <thead class="table-light text-muted text-uppercase">
                <tr>
                    <th>Transaction ID</th>
                    <th>Customer ID</th>
                    <th class="text-end">Amount</th>
                    <th>Date</th>
                    <th>Reason</th>
                    <th>Risk Level</th>
                    <th>Status</th>
                    <th class="text-end">Action</th>
                </tr>
            </thead>
            <tbody>
                <?php if (empty($fraudAlertsList)): ?>
                    <tr><td colspan="8" class="text-center text-muted py-4">No flagged fraud alerts match this filter.</td></tr>
                <?php else: ?>
                    <?php foreach ($fraudAlertsList as $fa): ?>
                        <tr>
                            <td>
                                <div class="font-mono fw-semibold text-dark">#<?= (int)($fa['transaction_id'] ?? 0) ?></div>
                                <div class="font-mono text-muted" style="font-size: 0.72rem;"><?= e($fa['reference_no'] ?: '—') ?></div>
                            </td>
                            <td>
                                <div class="fw-semibold text-dark">ID #<?= (int)$fa['customer_id'] ?> &bull; <?= e($fa['customer_name']) ?></div>
                                <div class="text-muted" style="font-size: 0.72rem;"><?= e($fa['account_number']) ?></div>
                            </td>
                            <td class="text-end fw-bold"><?= $fa['amount'] !== null ? e(format_bdt($fa['amount'])) : '—' ?></td>
                            <td class="text-muted text-nowrap"><?= e(date('M d, Y H:i', strtotime($fa['txn_date'] ?: $fa['alert_created_at']))) ?></td>
                            <td><?= e($fa['reason']) ?></td>
                            <td><?= fraud_status_badge((string)($fa['fraud_risk_status'] ?: $fa['risk_level'])) ?></td>
                            <td>
                                <?php if ($fa['fraud_status'] === 'resolved'): ?>
                                    <span class="badge bg-success-subtle text-success border border-success-subtle rounded-pill px-2 py-1">Reviewed</span>
                                    <?php if (!empty($fa['reviewer_name'])): ?>
                                        <div class="text-muted mt-1" style="font-size: 0.7rem;">by <?= e($fa['reviewer_name']) ?></div>
                                    <?php endif; ?>
                                <?php else: ?>
                                    <span class="badge bg-danger-subtle text-danger border border-danger-subtle rounded-pill px-2 py-1"><?= e(ucwords(str_replace('_', ' ', $fa['fraud_status']))) ?></span>
                                <?php endif; ?>
                            </td>
                            <td class="text-end">
                                <?php if ($fa['fraud_status'] !== 'resolved'): ?>
                                    <form method="POST" action="<?= e(base_url('admin/dashboard.php')) ?>" class="m-0">
                                        <?= csrf_field() ?>
                                        <input type="hidden" name="action" value="review_fraud_alert">
                                        <input type="hidden" name="alert_id" value="<?= (int)$fa['alert_id'] ?>">
                                        <input type="hidden" name="resolution_notes" value="Reviewed and verified by Admin">
                                        <button type="submit" class="btn btn-sm btn-success rounded-pill px-3">Mark Reviewed</button>
                                    </form>
                                <?php else: ?>
                                    <span class="text-muted"><?= $fa['reviewed_at'] ? e(date('M d, H:i', strtotime($fa['reviewed_at']))) : 'Reviewed' ?></span>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
</section>

<!-- Latest Transactions -->
<div class="card border-0 shadow-sm rounded-4 p-4">
    <div class="d-flex justify-content-between align-items-center mb-3">
        <h5 class="fw-bold mb-0">Latest Global Ledger Entries</h5>
    </div>
    <div class="table-responsive">
        <table class="table table-hover align-middle mb-0 small">
            <thead class="table-light text-muted text-uppercase">
                <tr>
                    <th>Reference</th>
                    <th>Type</th>
                    <th>Account</th>
                    <th>Category</th>
                    <th>Date</th>
                    <th class="text-end">Amount</th>
                    <th>Risk</th>
                    <th>Status</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($recentTxns as $t): ?>
                    <tr>
                        <td class="font-mono fw-semibold"><?= e($t['reference_no']) ?></td>
                        <td><?= e(format_txn_type($t['transaction_type'])) ?></td>
                        <td class="font-mono">
                            <?= e($t['primary_acc']) ?>
                            <?= $t['related_acc'] ? ' &harr; ' . e($t['related_acc']) : '' ?>
                        </td>
                        <td><span class="badge bg-light text-dark border"><?= e($t['category']) ?></span></td>
                        <td class="text-muted"><?= e(date('M d, Y H:i', strtotime($t['created_at']))) ?></td>
                        <td class="text-end fw-bold"><?= e(format_bdt($t['amount'])) ?></td>
                        <td><?= fraud_status_badge($t['fraud_risk_status']) ?></td>
                        <td><?= status_badge($t['status']) ?></td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</div>

<script>
document.addEventListener('DOMContentLoaded', () => {
    const depSelect = document.getElementById('deposit_account_id');
    const depInfo = document.getElementById('selectedAccountBalanceInfo');
    if (depSelect && depInfo) {
        const updateBalPreview = () => {
            const opt = depSelect.options[depSelect.selectedIndex];
            const bal = opt?.getAttribute('data-balance');
            const owner = opt?.getAttribute('data-owner');
            const acc = opt?.getAttribute('data-accnum');
            if (bal && owner && acc) {
                depInfo.innerHTML = `<span class="text-primary fw-semibold">${owner} (${acc})</span> &mdash; Current Balance: <strong>৳${bal} BDT</strong>`;
            } else {
                depInfo.textContent = 'Select an account to view its current balance.';
            }
        };
        depSelect.addEventListener('change', updateBalPreview);
        updateBalPreview();
    }

    const depForm = document.getElementById('adminDepositForm');
    const depBtn = document.getElementById('adminDepositSubmitBtn');
    if (depForm && depBtn) {
        depForm.addEventListener('submit', (e) => {
            if (!e.defaultPrevented) {
                depBtn.disabled = true;
                depBtn.innerHTML = '<span class="spinner-border spinner-border-sm me-2"></span>Processing Deposit...';
            }
        });
    }

    const volCtx = document.getElementById('adminVolumeChart');
    if (volCtx && window.Chart) {
        new Chart(volCtx, {
            type: 'line',
            data: {
                labels: <?= json_encode($volLabels) ?>,
                datasets: [{
                    label: 'Transaction Volume (BDT)',
                    data: <?= json_encode($volValues) ?>,
                    borderColor: '#4f46e5',
                    backgroundColor: 'rgba(79, 70, 229, 0.12)',
                    fill: true,
                    tension: 0.35,
                    pointRadius: 4
                }]
            },
            options: {
                responsive: true,
                maintainAspectRatio: false,
                scales: { y: { beginAtZero: true } }
            }
        });
    }

    const distCtx = document.getElementById('adminDistChart');
    if (distCtx && window.Chart) {
        new Chart(distCtx, {
            type: 'doughnut',
            data: {
                labels: <?= json_encode($distLabels) ?>,
                datasets: [{
                    data: <?= json_encode($distBalances) ?>,
                    backgroundColor: ['#4f46e5', '#10b981', '#0f172a'],
                    borderWidth: 0
                }]
            },
            options: {
                responsive: true,
                maintainAspectRatio: false,
                cutout: '65%',
                plugins: { legend: { position: 'bottom' } }
            }
        });
    }
});
</script>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
