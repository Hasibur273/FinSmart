<?php
/**
 * FinSmart - Customer Smart Loans Application & Repayments
 */

declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
$user = require_role('customer');
$pdo  = getDB();

$loansAvailable = finsmart_table_exists($pdo, 'loans');

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'apply_loan') {
    require_csrf();
    if (!$loansAvailable) {
        set_flash('warning', 'Smart Loans module is not initialized yet. Please run database/migrate.php.');
        redirect('customer/loans.php');
    }

    $loanType  = (string)($_POST['loan_type'] ?? 'personal');
    $accountId = (int)($_POST['account_id'] ?? 0);
    $principal = round((float)($_POST['principal_amount'] ?? 0), 2);
    $term      = (int)($_POST['term_months'] ?? 12);
    $purpose   = trim((string)($_POST['purpose'] ?? ''));

    $accCheck = $pdo->prepare("SELECT id FROM accounts WHERE id = ? AND user_id = ? AND status = 'active' LIMIT 1");
    $accCheck->execute([$accountId, $user['id']]);

    if (!array_key_exists($loanType, LOAN_RATES) || !$accCheck->fetch()) {
        set_flash('danger', 'Please select a valid loan type and active disbursement account.');
    } elseif ($principal < 500 || $principal > 250000) {
        set_flash('danger', 'Loan amount must be between $500.00 and $250,000.00.');
    } elseif ($term < 6 || $term > 120) {
        set_flash('danger', 'Loan term must be between 6 and 120 months.');
    } elseif ($purpose === '') {
        set_flash('danger', 'Please state the purpose of the loan.');
    } else {
        $rate = LOAN_RATES[$loanType];
        $emi  = calculate_monthly_emi($principal, $rate, $term);
        $ref  = generate_reference('LN');

        $pdo->prepare(
            'INSERT INTO loans (user_id, account_id, loan_reference, loan_type, principal_amount, interest_rate, term_months, monthly_payment, remaining_balance, purpose, status)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        )->execute([$user['id'], $accountId, $ref, $loanType, $principal, $rate, $term, $emi, $principal, $purpose, 'pending']);

        create_notification($pdo, (int)$user['id'], 'Loan Application Submitted', "Loan {$ref} for " . format_currency($principal) . ' is pending underwriting review.', 'info');
        log_audit($pdo, (int)$user['id'], 'LOAN_APPLIED', "Applied for {$loanType} loan {$ref} ($" . number_format($principal, 2) . ')');
        set_flash('success', "Loan application {$ref} submitted! Estimated EMI: " . format_currency($emi) . '/mo.');
    }
    redirect('customer/loans.php');
}

$acctStmt = $pdo->prepare("SELECT * FROM accounts WHERE user_id = ? AND status = 'active' ORDER BY id ASC");
$acctStmt->execute([$user['id']]);
$accounts = $acctStmt->fetchAll();

$loans = [];
if ($loansAvailable) {
    $loanStmt = $pdo->prepare(
        'SELECT l.*, a.account_number
         FROM loans l
         JOIN accounts a ON a.id = l.account_id
         WHERE l.user_id = ?
         ORDER BY l.created_at DESC'
    );
    $loanStmt->execute([$user['id']]);
    $loans = $loanStmt->fetchAll();
}

$pageTitle  = 'Smart Loans';
$layoutMode = 'portal';
$activeNav  = 'loans';
require_once __DIR__ . '/../includes/header.php';
?>

<div id="loansSectionRoot" data-loans-available="<?= $loansAvailable ? '1' : '0' ?>">
<div id="loansApiFeedback" class="d-none" role="status" aria-live="polite"></div>

<div class="row g-4">
    <div class="col-lg-8">
        <div class="card border-0 shadow-sm rounded-4 p-4">
            <h5 class="fw-bold mb-3">My Loan Portfolio</h5>
            <div id="loansPortfolioWrapper">
            <?php if (!$loansAvailable): ?>
                <div class="alert alert-warning border-0 small mb-0">The <code>loans</code> table is not initialized yet. Run <code>database/migrate.php</code> to enable Smart Loans.</div>
            <?php elseif (empty($loans)): ?>
                <div class="text-center text-muted py-5 small" id="loansEmptyState">You have no loan applications yet. Use the form on the right to apply.</div>
            <?php else: ?>
                <div class="d-grid gap-3" id="loansPortfolioList">
                    <?php foreach ($loans as $l): ?>
                        <?php
                        $repaid = max(0, (float)$l['principal_amount'] - (float)$l['remaining_balance']);
                        $pct = (float)$l['principal_amount'] > 0 ? round(($repaid / (float)$l['principal_amount']) * 100, 1) : 0;
                        ?>
                        <div class="p-4 rounded-4 border bg-light" data-loan-id="<?= (int)$l['id'] ?>" data-loan-status="<?= e($l['status']) ?>">
                            <div class="d-flex flex-wrap justify-content-between align-items-start gap-2 mb-3">
                                <div>
                                    <span class="font-mono fw-bold text-primary"><?= e($l['loan_reference']) ?></span>
                                    <h6 class="fw-bold mb-0 mt-1 text-capitalize"><?= e($l['loan_type']) ?> Loan &mdash; <?= e($l['purpose']) ?></h6>
                                    <div class="small text-muted">Disbursement Account: <span class="font-mono"><?= e($l['account_number']) ?></span></div>
                                </div>
                                <?= status_badge($l['status']) ?>
                            </div>

                            <div class="row g-3 small mb-3">
                                <div class="col-6 col-md-3">
                                    <div class="text-muted">Principal</div>
                                    <div class="fw-bold"><?= e(format_currency($l['principal_amount'])) ?></div>
                                </div>
                                <div class="col-6 col-md-3">
                                    <div class="text-muted">Remaining</div>
                                    <div class="fw-bold text-danger"><?= e(format_currency($l['remaining_balance'])) ?></div>
                                </div>
                                <div class="col-6 col-md-3">
                                    <div class="text-muted">Monthly EMI</div>
                                    <div class="fw-bold"><?= e(format_currency($l['monthly_payment'])) ?></div>
                                </div>
                                <div class="col-6 col-md-3">
                                    <div class="text-muted">Rate / Term</div>
                                    <div class="fw-bold"><?= e($l['interest_rate']) ?>% &bull; <?= (int)$l['term_months'] ?> mo</div>
                                </div>
                            </div>

                            <?php if ($l['status'] === 'approved' && (float)$l['remaining_balance'] > 0): ?>
                                <div class="progress mb-3" style="height: 8px;">
                                    <div class="progress-bar bg-success rounded-pill" style="width: <?= $pct ?>%"></div>
                                </div>
                                <form method="POST" action="<?= e(base_url('transactions/process.php')) ?>" class="row g-2 align-items-center border-top pt-3">
                                    <?= csrf_field() ?>
                                    <input type="hidden" name="action" value="loan_repayment">
                                    <input type="hidden" name="loan_id" value="<?= (int)$l['id'] ?>">
                                    <input type="hidden" name="return_to" value="customer/loans.php">
                                    <div class="col-md-5">
                                        <select class="form-select form-select-sm" name="account_id" required>
                                            <?php foreach ($accounts as $acc): ?>
                                                <option value="<?= (int)$acc['id'] ?>"><?= e($acc['account_number']) ?> (<?= e(format_currency($acc['balance'])) ?>)</option>
                                            <?php endforeach; ?>
                                        </select>
                                    </div>
                                    <div class="col-md-4">
                                        <input type="number" class="form-control form-control-sm" name="amount" min="1" max="<?= e((string)$l['remaining_balance']) ?>" step="0.01" value="<?= e((string)min((float)$l['monthly_payment'], (float)$l['remaining_balance'])) ?>" required>
                                    </div>
                                    <div class="col-md-3 d-grid">
                                        <button type="submit" class="btn btn-sm btn-primary rounded-pill">Make Payment</button>
                                    </div>
                                </form>
                            <?php endif; ?>
                        </div>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
            </div>
        </div>
    </div>

    <div class="col-lg-4">
        <div class="card border-0 shadow-sm rounded-4 p-4">
            <h5 class="fw-bold mb-1">Apply for a Smart Loan</h5>
            <p class="text-muted small mb-3">Competitive fixed APR rates reviewed by FinSmart underwriting.</p>
            <form method="POST" id="loanApplyForm">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="apply_loan">
                <div class="mb-3">
                    <label class="form-label small fw-semibold">Loan Product</label>
                    <select class="form-select" name="loan_type" id="loanTypeSelect">
                        <?php foreach (LOAN_RATES as $type => $rate): ?>
                            <option value="<?= e($type) ?>" data-rate="<?= e((string)$rate) ?>">
                                <?= e(ucfirst($type)) ?> Loan (<?= e((string)$rate) ?>% APR)
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="mb-3">
                    <label class="form-label small fw-semibold">Disbursement Account</label>
                    <select class="form-select" name="account_id" id="loanAccountId" required>
                        <?php foreach ($accounts as $acc): ?>
                            <option value="<?= (int)$acc['id'] ?>"><?= e(ucfirst($acc['account_type'])) ?> (<?= e($acc['account_number']) ?>)</option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="row g-2 mb-3">
                    <div class="col-6">
                        <label class="form-label small fw-semibold">Amount ($)</label>
                        <input type="number" class="form-control" name="principal_amount" id="loanPrincipalInput" min="500" max="250000" step="100" value="10000" required>
                    </div>
                    <div class="col-6">
                        <label class="form-label small fw-semibold">Term (Months)</label>
                        <input type="number" class="form-control" name="term_months" id="loanTermInput" min="6" max="120" step="6" value="24" required>
                    </div>
                </div>
                <div class="p-3 rounded-3 bg-light border mb-3 d-flex justify-content-between align-items-center">
                    <span class="small text-muted">Estimated Monthly EMI:</span>
                    <strong class="text-primary" id="loanEmiPreview">$454.56</strong>
                </div>
                <div class="mb-4">
                    <label class="form-label small fw-semibold">Loan Purpose</label>
                    <input type="text" class="form-control" name="purpose" id="loanPurposeInput" placeholder="e.g. Home solar installation" required>
                </div>
                <button type="submit" class="btn btn-primary w-100 rounded-pill fw-semibold">Submit Application</button>
            </form>
        </div>
    </div>
</div>
</div>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
