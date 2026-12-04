<?php
/**
 * FinSmart - Customer Deposits, Withdrawals & Bill Payments (BDT)
 */

declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
$user = require_role('customer');
$pdo  = getDB();

$stmt = $pdo->prepare(
    "SELECT * FROM accounts
     WHERE user_id = ? AND approval_status = 'approved' AND status = 'active'
     ORDER BY id ASC"
);
$stmt->execute([$user['id']]);
$accounts = $stmt->fetchAll();

$pageTitle  = 'Deposit, Withdraw & Bills';
$layoutMode = 'portal';
$activeNav  = 'deposit';
require_once __DIR__ . '/../includes/header.php';
?>

<div class="row g-4">
    <!-- Deposit Funds -->
    <div class="col-lg-4" id="depositSectionRoot">
        <div class="card border-0 shadow-sm rounded-4 p-4 h-100">
            <div class="d-flex align-items-center gap-2 mb-3">
                <span class="kpi-icon bg-success-subtle text-success"><i class="bi bi-arrow-down-circle"></i></span>
                <div>
                    <h5 class="fw-bold mb-0">Deposit Funds</h5>
                    <div class="small text-muted">Instant credit in BDT</div>
                </div>
            </div>
            <div id="depositApiFeedback" class="d-none" role="status" aria-live="polite"></div>
            <form method="POST" action="<?= e(base_url('transactions/process.php')) ?>" id="depositForm">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="deposit">
                <input type="hidden" name="return_to" value="customer/deposit_withdraw.php">
                <div class="mb-3">
                    <label class="form-label small fw-semibold">Target Account</label>
                    <select class="form-select" name="account_id" id="depositAccountId" required>
                        <?php foreach ($accounts as $acc): ?>
                            <option value="<?= (int)$acc['id'] ?>"><?= e(ucfirst($acc['account_type'])) ?> (<?= e($acc['account_number']) ?> &bull; <?= e(format_bdt($acc['balance'])) ?>)</option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="mb-3">
                    <label class="form-label small fw-semibold">Amount (BDT)</label>
                    <input type="number" class="form-control" name="amount" id="depositAmountInput" min="0.01" max="500000" step="0.01" placeholder="500.00" required>
                </div>
                <div class="mb-3">
                    <label class="form-label small fw-semibold">Category</label>
                    <select class="form-select" name="category" id="depositCategorySelect">
                        <option value="Others">Others / Salary / Savings</option>
                        <option value="Food">Food</option>
                        <option value="Bills">Bills</option>
                        <option value="Education">Education</option>
                        <option value="Shopping">Shopping</option>
                    </select>
                </div>
                <div class="mb-4">
                    <label class="form-label small fw-semibold">Memo</label>
                    <input type="text" class="form-control" name="description" id="depositDescriptionInput" placeholder="e.g. Cash Deposit">
                </div>
                <button type="submit" class="btn btn-success w-100 rounded-pill fw-semibold" id="depositSubmitBtn">Credit Account</button>
            </form>
        </div>
    </div>

    <!-- Withdraw Funds -->
    <div class="col-lg-4" id="withdrawSectionRoot">
        <div class="card border-0 shadow-sm rounded-4 p-4 h-100">
            <div class="d-flex align-items-center gap-2 mb-3">
                <span class="kpi-icon bg-danger-subtle text-danger"><i class="bi bi-arrow-up-circle"></i></span>
                <div>
                    <h5 class="fw-bold mb-0">Withdraw Funds</h5>
                    <div class="small text-muted">Debit cash or card spend</div>
                </div>
            </div>
            <div id="withdrawApiFeedback" class="d-none" role="status" aria-live="polite"></div>
            <form method="POST" action="<?= e(base_url('transactions/process.php')) ?>" id="withdrawForm" class="needs-confirm" data-confirm="Confirm withdrawal from your account?">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="withdrawal">
                <input type="hidden" name="return_to" value="customer/deposit_withdraw.php">
                <div class="mb-3">
                    <label class="form-label small fw-semibold">From Account</label>
                    <select class="form-select" name="account_id" id="withdrawAccountId" required>
                        <?php foreach ($accounts as $acc): ?>
                            <option value="<?= (int)$acc['id'] ?>"><?= e(ucfirst($acc['account_type'])) ?> (<?= e(format_bdt($acc['balance'])) ?>)</option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="mb-3">
                    <label class="form-label small fw-semibold">Amount (BDT)</label>
                    <input type="number" class="form-control" name="amount" id="withdrawAmountInput" min="0.01" max="100000" step="0.01" placeholder="100.00" required>
                </div>
                <div class="mb-3">
                    <label class="form-label small fw-semibold">Category</label>
                    <select class="form-select" name="category" id="withdrawCategorySelect">
                        <option value="Food">Food</option>
                        <option value="Bills">Bills</option>
                        <option value="Education">Education</option>
                        <option value="Shopping">Shopping</option>
                        <option value="Others" selected>Others</option>
                    </select>
                </div>
                <div class="mb-4">
                    <label class="form-label small fw-semibold">Note</label>
                    <input type="text" class="form-control" name="description" id="withdrawDescriptionInput" placeholder="e.g. ATM Cash Withdrawal">
                </div>
                <button type="submit" class="btn btn-outline-danger w-100 rounded-pill fw-semibold" id="withdrawSubmitBtn">Process Withdrawal</button>
            </form>
        </div>
    </div>

    <!-- Pay Utility Bills -->
    <div class="col-lg-4" id="billSectionRoot">
        <div class="card border-0 shadow-sm rounded-4 p-4 h-100">
            <div class="d-flex align-items-center gap-2 mb-3">
                <span class="kpi-icon bg-primary-subtle text-primary"><i class="bi bi-receipt-cutoff"></i></span>
                <div>
                    <h5 class="fw-bold mb-0">Pay Utility Bills</h5>
                    <div class="small text-muted">Instant biller settlement</div>
                </div>
            </div>
            <div id="billApiFeedback" class="d-none" role="status" aria-live="polite"></div>
            <form method="POST" action="<?= e(base_url('transactions/process.php')) ?>" id="billPaymentForm" class="needs-confirm" data-confirm="Confirm bill payment?">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="bill_payment">
                <input type="hidden" name="return_to" value="customer/deposit_withdraw.php">
                <div class="mb-3">
                    <label class="form-label small fw-semibold">Pay From Account</label>
                    <select class="form-select" name="account_id" id="billAccountId" required>
                        <?php foreach ($accounts as $acc): ?>
                            <option value="<?= (int)$acc['id'] ?>"><?= e(ucfirst($acc['account_type'])) ?> (<?= e(format_bdt($acc['balance'])) ?>)</option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="mb-3">
                    <label class="form-label small fw-semibold">Biller / Provider</label>
                    <input type="text" class="form-control" name="biller_name" id="billBillerNameInput" maxlength="120" placeholder="e.g. DESCO Electricity" required>
                </div>
                <div class="row g-2 mb-3">
                    <div class="col-6">
                        <label class="form-label small fw-semibold">Amount (BDT)</label>
                        <input type="number" class="form-control" name="amount" id="billAmountInput" min="0.01" max="50000" step="0.01" placeholder="85.50" required>
                    </div>
                    <div class="col-6">
                        <label class="form-label small fw-semibold">Category</label>
                        <select class="form-select" name="category" id="billCategorySelect">
                            <option value="Bills" selected>Bills</option>
                            <option value="Education">Education</option>
                            <option value="Food">Food</option>
                            <option value="Shopping">Shopping</option>
                            <option value="Others">Others</option>
                        </select>
                    </div>
                </div>
                <div class="mb-4">
                    <label class="form-label small fw-semibold">Bill Account / Reference</label>
                    <input type="text" class="form-control" name="description" id="billDescriptionInput" maxlength="180" placeholder="e.g. Invoice #8821">
                </div>
                <button type="submit" class="btn btn-primary w-100 rounded-pill fw-semibold" id="billSubmitBtn">Pay Bill Now</button>
            </form>
        </div>
    </div>
</div>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
