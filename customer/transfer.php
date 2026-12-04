<?php
/**
 * FinSmart - Customer Fund Transfer (ACID P2P & Internal Transfers)
 */

declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
$user = require_role('customer');
$pdo  = getDB();

// Load approved & active accounts owned by this customer
$acctStmt = $pdo->prepare(
    "SELECT * FROM accounts
     WHERE user_id = ? AND approval_status = 'approved' AND status = 'active'
     ORDER BY id ASC"
);
$acctStmt->execute([$user['id']]);
$accounts = $acctStmt->fetchAll();

// Load recent recipients from the customer's past transfers using existing users/accounts/transactions tables
$recStmt = $pdo->prepare(
    "SELECT DISTINCT a.account_number, a.account_type, u.full_name
     FROM transactions t
     JOIN accounts a ON a.id = t.related_account_id
     JOIN users u ON u.id = a.user_id
     WHERE t.user_id = ?
       AND t.transaction_type = 'transfer'
       AND t.related_account_id IS NOT NULL
       AND a.user_id != ?
       AND a.approval_status = 'approved'
       AND a.status = 'active'
       AND u.approval_status = 'approved'
       AND u.account_status = 'active'
     ORDER BY a.account_number ASC
     LIMIT 6"
);
$recStmt->execute([$user['id'], $user['id']]);
$recentRecipients = $recStmt->fetchAll();

$prefillTo = trim((string)($_GET['to'] ?? ''));

$pageTitle  = 'Fund Transfer';
$layoutMode = 'portal';
$activeNav  = 'transfer';
require_once __DIR__ . '/../includes/header.php';
?>

<div id="transferSectionRoot">
<div class="row g-4">
    <div class="col-lg-7">
        <div class="card border-0 shadow-sm rounded-4 p-4">
            <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-1">
                <h5 class="fw-bold mb-0">Send Money</h5>
                <a href="<?= e(base_url('customer/scheduled.php')) ?>" class="btn btn-sm btn-outline-primary rounded-pill px-3">
                    <i class="bi bi-calendar2-check me-1"></i> Schedule Future Transfer
                </a>
            </div>
            <p class="text-muted small mb-4">Instant zero-fee atomic transfers to your own accounts or any approved FinSmart customer.</p>

            <?php if (empty($accounts)): ?>
                <div class="alert alert-warning border-0 mb-0">You have no approved active accounts available for transfers.</div>
            <?php else: ?>
                <div id="transferApiFeedback" class="d-none" role="status" aria-live="polite"></div>
                <form method="POST" action="<?= e(base_url('transactions/process.php')) ?>" id="transferForm" class="needs-confirm" data-confirm="Confirm sending this fund transfer now?">
                    <?= csrf_field() ?>
                    <input type="hidden" name="action" value="transfer">
                    <input type="hidden" name="return_to" value="customer/transfer.php">

                    <div class="mb-3">
                        <label for="from_account_id" class="form-label fw-semibold small">From Account</label>
                        <select class="form-select" id="from_account_id" name="from_account_id" required>
                            <?php foreach ($accounts as $acc): ?>
                                <option value="<?= (int)$acc['id'] ?>">
                                    <?= e(ucfirst($acc['account_type'])) ?> (<?= e($acc['account_number']) ?>) — Balance: <?= e(format_bdt($acc['balance'])) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <div class="mb-3">
                        <label for="to_account_number" class="form-label fw-semibold small">Destination Account Number</label>
                        <div class="input-group">
                            <input type="text" class="form-control font-mono text-uppercase" id="to_account_number" name="to_account_number"
                                   value="<?= e($prefillTo) ?>" placeholder="e.g. FS1000002001" required>
                            <button type="button" class="btn btn-outline-secondary" id="verifyAccountBtn">Verify</button>
                        </div>
                        <div id="accountLookupResult" class="small mt-2"></div>
                    </div>

                    <div class="row g-3 mb-3">
                        <div class="col-md-6">
                            <label for="amount" class="form-label fw-semibold small">Amount (BDT)</label>
                            <div class="input-group">
                                <span class="input-group-text bg-light fw-semibold">BDT &#2547;</span>
                                <input type="number" class="form-control" id="amount" name="amount" min="0.01" max="1000000" step="0.01" placeholder="0.00" required>
                            </div>
                        </div>
                        <div class="col-md-6">
                            <label for="category" class="form-label fw-semibold small">Category</label>
                            <select class="form-select" id="category" name="category" required>
                                <option value="Food">Food</option>
                                <option value="Bills">Bills</option>
                                <option value="Education">Education</option>
                                <option value="Shopping">Shopping</option>
                                <option value="Others" selected>Others</option>
                            </select>
                        </div>
                    </div>

                    <div class="mb-4">
                        <label for="description" class="form-label fw-semibold small">Reference Note / Description</label>
                        <input type="text" class="form-control" id="description" name="description" maxlength="255" placeholder="e.g. Monthly dinner split">
                    </div>

                    <button type="submit" class="btn btn-primary w-100 py-2 rounded-pill fw-semibold" id="transferSubmitBtn">
                        <i class="bi bi-send-fill me-1"></i> Send Transfer Now
                    </button>
                </form>
            <?php endif; ?>
        </div>
    </div>

    <div class="col-lg-5">
        <div class="card border-0 shadow-sm rounded-4 p-4 mb-4">
            <h6 class="fw-bold mb-3">Quick Select: Own Accounts</h6>
            <?php if (empty($accounts)): ?>
                <p class="small text-muted mb-0">No active accounts available.</p>
            <?php else: ?>
                <div class="d-grid gap-2">
                    <?php foreach ($accounts as $acc): ?>
                        <button type="button" class="btn btn-light border text-start d-flex justify-content-between align-items-center quick-fill-account"
                                data-account="<?= e($acc['account_number']) ?>">
                            <div>
                                <div class="fw-semibold small"><?= e(ucfirst($acc['account_type'])) ?> Account</div>
                                <div class="font-mono text-muted" style="font-size: 0.78rem;"><?= e($acc['account_number']) ?></div>
                            </div>
                            <span class="fw-bold small text-primary" data-own-account-balance-id="<?= (int)$acc['id'] ?>"><?= e(format_bdt($acc['balance'])) ?></span>
                        </button>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </div>

        <div class="card border-0 shadow-sm rounded-4 p-4">
            <div class="d-flex justify-content-between align-items-center mb-3">
                <h6 class="fw-bold mb-0">Recent Transfer Recipients</h6>
                <span class="badge bg-light text-muted border">Verified Accounts</span>
            </div>
            <?php if (empty($recentRecipients)): ?>
                <p class="small text-muted mb-0">Enter any approved FinSmart recipient account number and click <strong>Verify</strong> to validate before transferring.</p>
            <?php else: ?>
                <div class="d-grid gap-2">
                    <?php foreach ($recentRecipients as $r): ?>
                        <button type="button" class="btn btn-light border text-start d-flex justify-content-between align-items-center quick-fill-account"
                                data-account="<?= e($r['account_number']) ?>">
                            <div>
                                <div class="fw-semibold small"><?= e($r['full_name']) ?></div>
                                <div class="text-muted" style="font-size: 0.78rem;">
                                    <span class="font-mono"><?= e($r['account_number']) ?></span> &bull; <?= e(ucfirst($r['account_type'])) ?>
                                </div>
                            </div>
                            <i class="bi bi-arrow-up-right-circle text-primary"></i>
                        </button>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </div>
    </div>
</div>
</div>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
