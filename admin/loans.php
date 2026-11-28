<?php
/**
 * FinSmart - Admin Loan Underwriting & Disbursement
 */

declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
$admin = require_role('admin');
$pdo   = getDB();

$loansAvailable = finsmart_table_exists($pdo, 'loans');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_csrf();
    if (!$loansAvailable) {
        set_flash('warning', 'The loans table is not initialized yet. Please run database/migrate.php.');
        redirect('admin/loans.php');
    }
    $loanId   = (int)($_POST['loan_id'] ?? 0);
    $decision = (string)($_POST['decision'] ?? '');

    if (!in_array($decision, ['approve', 'reject'], true)) {
        set_flash('danger', 'Invalid decision.');
        redirect('admin/loans.php');
    }

    try {
        $pdo->beginTransaction();

        $loanStmt = $pdo->prepare('SELECT * FROM loans WHERE id = ? FOR UPDATE');
        $loanStmt->execute([$loanId]);
        $loan = $loanStmt->fetch();

        if (!$loan || $loan['status'] !== 'pending') {
            throw new RuntimeException('Only pending loan applications can be reviewed.');
        }

        if ($decision === 'approve') {
            $accStmt = $pdo->prepare('SELECT * FROM accounts WHERE id = ? FOR UPDATE');
            $accStmt->execute([(int)$loan['account_id']]);
            $acc = $accStmt->fetch();
            if (!$acc || $acc['status'] !== 'active') {
                throw new RuntimeException('Customer disbursement account is not active.');
            }

            $principal     = round((float)$loan['principal_amount'], 2);
            $balanceBefore = round((float)$acc['balance'], 2);
            $newBal        = round($balanceBefore + $principal, 2);

            $pdo->prepare('UPDATE accounts SET balance = ? WHERE id = ?')->execute([$newBal, (int)$acc['id']]);
            $pdo->prepare("UPDATE loans SET status = 'approved', reviewed_by = ?, reviewed_at = NOW() WHERE id = ?")
                ->execute([$admin['id'], $loanId]);

            $ref = generate_reference('LND');
            $pdo->prepare(
                'INSERT INTO transactions (
                    reference_no, account_id, related_account_id, user_id,
                    transaction_type, category, amount, fee,
                    balance_before, balance_after, description,
                    fraud_risk_status, status, created_at
                 ) VALUES (?, ?, NULL, ?, ?, ?, ?, 0.00, ?, ?, ?, ?, ?, NOW())'
            )->execute([
                $ref,
                (int)$acc['id'],
                (int)$loan['user_id'],
                'deposit',
                'Others',
                $principal,
                $balanceBefore,
                $newBal,
                mb_substr("Loan Disbursement ({$loan['loan_reference']})", 0, 255),
                'low',
                'completed',
            ]);
            $disbTxnId = (int)$pdo->lastInsertId();

            create_notification(
                $pdo,
                (int)$loan['user_id'],
                'Loan Approved & Disbursed!',
                "Your {$loan['loan_type']} loan ({$loan['loan_reference']}) for " . format_bdt($principal) . " has been credited to {$acc['account_number']}.",
                'success'
            );
            evaluate_low_balance_alert($pdo, (int)$loan['user_id'], $acc['account_number'], $newBal, $disbTxnId);
            log_audit($pdo, (int)$admin['id'], 'LOAN_APPROVED', "Approved & disbursed {$loan['loan_reference']} (" . format_bdt($principal) . ')');
            set_flash('success', "Loan {$loan['loan_reference']} approved and disbursed ({$ref}).");
        } else {
            $pdo->prepare("UPDATE loans SET status = 'rejected', reviewed_by = ?, reviewed_at = NOW() WHERE id = ?")
                ->execute([$admin['id'], $loanId]);

            create_notification(
                $pdo,
                (int)$loan['user_id'],
                'Loan Application Declined',
                "Your loan application {$loan['loan_reference']} could not be approved at this time.",
                'danger'
            );
            log_audit($pdo, (int)$admin['id'], 'LOAN_REJECTED', "Rejected loan {$loan['loan_reference']}");
            set_flash('info', "Loan {$loan['loan_reference']} rejected.");
        }

        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        set_flash('danger', $e->getMessage());
    }
    redirect('admin/loans.php');
}

$loans = [];
if ($loansAvailable) {
    $loans = $pdo->query(
        'SELECT l.*, u.full_name, u.email, a.account_number
         FROM loans l
         JOIN users u ON u.id = l.user_id
         JOIN accounts a ON a.id = l.account_id
         ORDER BY FIELD(l.status, "pending", "approved", "paid_off", "rejected"), l.created_at DESC'
    )->fetchAll();
}

$pageTitle  = 'Loan Underwriting';
$layoutMode = 'portal';
$activeNav  = 'loans';
require_once __DIR__ . '/../includes/header.php';
?>

<div class="card border-0 shadow-sm rounded-4 p-4">
    <h5 class="fw-bold mb-3">Loan Applications &amp; Active Portfolio</h5>
    <?php if (!$loansAvailable): ?>
        <div class="alert alert-warning border-0 small mb-0">
            The <code>loans</code> table is not initialized yet. Run <code>database/migrate.php</code> to enable loan underwriting.
        </div>
    <?php else: ?>
    <div class="table-responsive">
        <table class="table table-hover align-middle mb-0 small">
            <thead class="table-light text-muted text-uppercase">
                <tr>
                    <th>Reference</th>
                    <th>Applicant</th>
                    <th>Product &amp; Purpose</th>
                    <th class="text-end">Principal</th>
                    <th class="text-end">Remaining</th>
                    <th>Terms</th>
                    <th>Status</th>
                    <th class="text-end">Underwriting</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($loans as $l): ?>
                    <tr>
                        <td class="font-mono fw-semibold"><?= e($l['loan_reference']) ?></td>
                        <td>
                            <div class="fw-semibold"><?= e($l['full_name']) ?></div>
                            <div class="font-mono text-muted" style="font-size: 0.75rem;"><?= e($l['account_number']) ?></div>
                        </td>
                        <td>
                            <span class="text-capitalize fw-semibold"><?= e($l['loan_type']) ?></span>
                            <div class="text-muted" style="font-size: 0.78rem;"><?= e($l['purpose']) ?></div>
                        </td>
                        <td class="text-end fw-bold"><?= e(format_currency($l['principal_amount'])) ?></td>
                        <td class="text-end"><?= e(format_currency($l['remaining_balance'])) ?></td>
                        <td><?= e($l['interest_rate']) ?>% &bull; <?= (int)$l['term_months'] ?>m</td>
                        <td><?= status_badge($l['status']) ?></td>
                        <td class="text-end">
                            <?php if ($l['status'] === 'pending'): ?>
                                <div class="d-inline-flex gap-1">
                                    <form method="POST" class="m-0 needs-confirm" data-confirm="Approve and disburse <?= e(format_currency($l['principal_amount'])) ?> to <?= e($l['account_number']) ?>?">
                                        <?= csrf_field() ?>
                                        <input type="hidden" name="loan_id" value="<?= (int)$l['id'] ?>">
                                        <input type="hidden" name="decision" value="approve">
                                        <button type="submit" class="btn btn-sm btn-success">Approve</button>
                                    </form>
                                    <form method="POST" class="m-0 needs-confirm" data-confirm="Reject loan <?= e($l['loan_reference']) ?>?">
                                        <?= csrf_field() ?>
                                        <input type="hidden" name="loan_id" value="<?= (int)$l['id'] ?>">
                                        <input type="hidden" name="decision" value="reject">
                                        <button type="submit" class="btn btn-sm btn-outline-danger">Reject</button>
                                    </form>
                                </div>
                            <?php else: ?>
                                <span class="text-muted">Reviewed</span>
                            <?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <?php endif; ?>
</div>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
