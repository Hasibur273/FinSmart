<?php
/**
 * FinSmart - Official Printable Transaction Receipt
 * Protected by strict ownership/admin check on finsmart_db.transactions.
 */

declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';

$user = require_login();
$ref  = trim((string)($_GET['ref'] ?? ''));
$id   = (int)($_GET['id'] ?? 0);

if ($ref === '' && $id <= 0) {
    set_flash('warning', 'No transaction ID or reference specified.');
    redirect($user['role'] === 'admin' ? 'admin/dashboard.php' : 'customer/transactions.php');
}

$pdo = getDB();
$whereCol = $ref !== '' ? 't.reference_no = ?' : 't.id = ?';
$whereVal = $ref !== '' ? $ref : $id;

$stmt = $pdo->prepare(
    "SELECT t.*,
            a.account_number AS primary_account_number, a.account_type AS primary_account_type, a.balance AS primary_current_balance, a.user_id AS primary_user_id, pu.full_name AS primary_user_name,
            ra.account_number AS related_account_number, ra.account_type AS related_account_type, ra.user_id AS related_user_id, ru.full_name AS related_user_name
     FROM transactions t
     JOIN accounts a ON a.id = t.account_id
     JOIN users pu ON pu.id = a.user_id
     LEFT JOIN accounts ra ON ra.id = t.related_account_id
     LEFT JOIN users ru ON ru.id = ra.user_id
     WHERE {$whereCol} LIMIT 1"
);
$stmt->execute([$whereVal]);
$txn = $stmt->fetch();

if (!$txn) {
    set_flash('danger', 'Transaction receipt not found.');
    redirect($user['role'] === 'admin' ? 'admin/dashboard.php' : 'customer/transactions.php');
}

// Strictly authorize only the transaction owner (or Admin) so private records are never exposed
$isOwner = ($user['role'] === 'admin')
    || ((int)$txn['user_id'] === (int)$user['id'] && (int)$txn['primary_user_id'] === (int)$user['id']);

if (!$isOwner) {
    set_flash('danger', 'Access denied. You are not authorized to view another customer\'s transaction receipt.');
    redirect('customer/transactions.php');
}

$pageTitle  = 'Receipt ' . $txn['reference_no'];
$layoutMode = 'portal';
$activeNav  = 'transactions';
require_once __DIR__ . '/../includes/header.php';

if ($txn['transaction_type'] === 'deposit') {
    $senderName    = 'FinSmart / Branch & Online Deposit';
    $senderAccount = 'System Credit';
    $recvName      = $txn['primary_user_name'];
    $recvAccount   = $txn['primary_account_number'] . ' (' . ucfirst($txn['primary_account_type']) . ')';
} elseif ($txn['transaction_type'] === 'received') {
    $senderName    = $txn['related_user_name'] ?: 'External Sender';
    $senderAccount = $txn['related_account_number']
        ? (mask_account_number($txn['related_account_number']) . ' (' . ucfirst((string)$txn['related_account_type']) . ')')
        : 'External Account';
    $recvName      = $txn['primary_user_name'];
    $recvAccount   = $txn['primary_account_number'] . ' (' . ucfirst($txn['primary_account_type']) . ')';
} else {
    $senderName    = $txn['primary_user_name'];
    $senderAccount = $txn['primary_account_number'] . ' (' . ucfirst($txn['primary_account_type']) . ')';
    $recvName      = $txn['related_user_name'] ?: 'External / Withdrawal';
    $recvAccount   = $txn['related_account_number']
        ? (($user['role'] === 'admin' || (int)$txn['related_user_id'] === (int)$user['id']
            ? $txn['related_account_number']
            : mask_account_number($txn['related_account_number'])) . ' (' . ucfirst((string)$txn['related_account_type']) . ')')
        : 'External Settlement';
}
?>

<div class="row justify-content-center">
    <div class="col-lg-8">
        <?php if ((int)$txn['primary_user_id'] === (int)$user['id'] && is_low_balance($txn['primary_current_balance'])): ?>
            <div class="alert alert-danger border border-danger border-start border-4 shadow-sm rounded-4 mb-3 no-print" role="alert" id="receiptLowBalanceAlert">
                <div class="d-flex align-items-center justify-content-between flex-wrap gap-2">
                    <div>
                        <i class="bi bi-exclamation-triangle-fill me-2"></i>
                        <strong>Warning: Your account balance is below 500 BDT.</strong>
                        <span class="ms-2">Available Balance (<?= e($txn['primary_account_number']) ?>): <strong><?= e(format_bdt($txn['primary_current_balance'])) ?></strong></span>
                    </div>
                    <a href="<?= e(base_url('customer/dashboard.php')) ?>" class="btn btn-sm btn-danger rounded-pill px-3">Dashboard</a>
                </div>
            </div>
        <?php endif; ?>

        <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3 no-print">
            <a href="<?= e(base_url($user['role'] === 'admin' ? 'admin/dashboard.php' : 'customer/transactions.php')) ?>" class="btn btn-light border rounded-pill px-3">
                <i class="bi bi-arrow-left me-1"></i> Back to History
            </a>
            <div class="d-flex gap-2">
                <?php if ($user['role'] === 'customer'): ?>
                    <a href="<?= e(base_url('customer/transfer.php')) ?>" class="btn btn-outline-primary rounded-pill px-3">New Transfer</a>
                <?php endif; ?>
                <button type="button" id="printReceiptBtn" onclick="window.print()" class="btn btn-primary rounded-pill px-4">
                    <i class="bi bi-printer me-1"></i> Print Receipt
                </button>
            </div>
        </div>

        <div class="card border-0 shadow-sm rounded-4 p-4 p-md-5 receipt-sheet" id="printableReceipt">
            <div class="d-flex flex-wrap justify-content-between align-items-start gap-3 pb-4 border-bottom">
                <div class="d-flex align-items-center gap-2">
                    <img src="<?= e(base_url('assets/images/logo.svg')) ?>" alt="FinSmart" width="42" height="42">
                    <div>
                        <h4 class="fw-bold mb-0"><?= e(APP_NAME) ?> Official Transaction Receipt</h4>
                        <div class="text-muted small">Smart Digital Banking &amp; Core Ledger</div>
                    </div>
                </div>
                <div class="text-md-end">
                    <div class="small text-muted">Transaction ID</div>
                    <div class="font-mono fw-bold text-dark">#<?= (int)$txn['id'] ?> &bull; <?= e($txn['reference_no']) ?></div>
                    <div class="mt-1"><?= status_badge($txn['status']) ?></div>
                </div>
            </div>

            <div class="text-center py-4 border-bottom">
                <div class="text-muted small text-uppercase fw-semibold mb-1"><?= e(format_txn_type($txn['transaction_type'])) ?> Amount</div>
                <div class="display-5 fw-extrabold text-dark mb-1"><?= e(format_bdt($txn['amount'])) ?></div>
                <div class="text-muted small"><?= e(date('F j, Y \a\t g:i:s A T', strtotime($txn['created_at']))) ?></div>
            </div>

            <div class="row g-3 py-4 border-bottom small">
                <div class="col-sm-6">
                    <div class="text-muted">Transaction Type</div>
                    <div class="fw-semibold text-dark"><?= e(format_txn_type($txn['transaction_type'])) ?></div>
                </div>
                <div class="col-sm-6">
                    <div class="text-muted">Category</div>
                    <div class="fw-semibold text-dark"><?= e($txn['category']) ?></div>
                </div>

                <div class="col-sm-6">
                    <div class="text-muted">Sender</div>
                    <div class="fw-semibold text-dark"><?= e($senderName) ?></div>
                    <div class="font-mono text-muted"><?= e($senderAccount) ?></div>
                </div>

                <div class="col-sm-6">
                    <div class="text-muted">Receiver</div>
                    <div class="fw-semibold text-dark"><?= e($recvName) ?></div>
                    <div class="font-mono text-muted"><?= e($recvAccount) ?></div>
                </div>

                <div class="col-sm-6">
                    <div class="text-muted">Status</div>
                    <div><?= status_badge($txn['status']) ?></div>
                </div>
                <div class="col-sm-6">
                    <div class="text-muted">Fraud Status</div>
                    <div><?= fraud_status_badge($txn['fraud_risk_status']) ?></div>
                </div>

                <div class="col-12">
                    <div class="text-muted">Description / Memo</div>
                    <div class="fw-semibold text-dark"><?= e($txn['description'] ?: '—') ?></div>
                </div>

                <div class="col-sm-6">
                    <div class="text-muted">Balance Before</div>
                    <div class="fw-semibold text-dark"><?= e(format_bdt($txn['balance_before'])) ?></div>
                </div>
                <div class="col-sm-6">
                    <div class="text-muted">Balance After</div>
                    <div class="fw-semibold text-success"><?= e(format_bdt($txn['balance_after'])) ?></div>
                </div>
            </div>

            <div class="pt-4 text-center text-muted small">
                Generated by <strong><?= e(APP_NAME) ?></strong> &bull; Transaction ID: <span class="font-mono"><?= e($txn['reference_no']) ?></span>
            </div>
        </div>
    </div>
</div>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
