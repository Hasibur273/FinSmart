<?php
/**
 * FinSmart - Admin Bank Accounts Control & Balance Adjustments
 */

declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
$admin = require_role('admin');
$pdo   = getDB();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_csrf();
    $action = (string)($_POST['action'] ?? '');

    if ($action === 'update_account_status') {
        $accId     = (int)($_POST['account_id'] ?? 0);
        $newStatus = (string)($_POST['status'] ?? 'active');
        if (in_array($newStatus, ['active', 'frozen', 'closed'], true)) {
            $pdo->prepare('UPDATE accounts SET status = ? WHERE id = ?')->execute([$newStatus, $accId]);
            log_audit($pdo, (int)$admin['id'], 'ACCOUNT_STATUS_CHANGED', "Account #{$accId} set to {$newStatus}");
            set_flash('success', "Account status updated to {$newStatus}.");
        }
        redirect('admin/accounts.php');
    } elseif ($action === 'admin_adjustment') {
        $accId  = (int)($_POST['account_id'] ?? 0);
        $type   = (string)($_POST['adjust_type'] ?? 'deposit');
        $amount = round((float)($_POST['amount'] ?? 0), 2);
        $memo   = trim((string)($_POST['description'] ?? 'Admin Adjustment'));

        if ($amount <= 0 || !in_array($type, ['deposit', 'withdrawal'], true)) {
            set_flash('danger', 'Invalid adjustment amount or type.');
            redirect('admin/accounts.php');
        }

        try {
            $pdo->beginTransaction();
            $lock = $pdo->prepare('SELECT * FROM accounts WHERE id = ? FOR UPDATE');
            $lock->execute([$accId]);
            $acc = $lock->fetch();
            if (!$acc) {
                throw new RuntimeException('Account not found.');
            }
            if ($type === 'withdrawal' && (float)$acc['balance'] < $amount) {
                throw new RuntimeException('Insufficient account balance for debit adjustment.');
            }

            $balanceBefore = round((float)$acc['balance'], 2);
            $newBal        = $type === 'deposit'
                ? round($balanceBefore + $amount, 2)
                : round($balanceBefore - $amount, 2);

            $pdo->prepare('UPDATE accounts SET balance = ? WHERE id = ?')->execute([$newBal, $accId]);
            $ref     = generate_reference('ADJ');
            $txnType = $type === 'deposit' ? 'deposit' : 'transfer';
            $adjDesc = mb_substr($memo ?: 'Administrative Balance Adjustment', 0, 255);

            $pdo->prepare(
                'INSERT INTO transactions (
                    reference_no, account_id, related_account_id, user_id,
                    transaction_type, category, amount, fee,
                    balance_before, balance_after, description,
                    fraud_risk_status, status, created_at
                 ) VALUES (?, ?, NULL, ?, ?, ?, ?, 0.00, ?, ?, ?, ?, ?, NOW())'
            )->execute([
                $ref,
                $accId,
                (int)$acc['user_id'],
                $txnType,
                'Others',
                $amount,
                $balanceBefore,
                $newBal,
                $adjDesc,
                'low',
                'completed',
            ]);
            $adjTxnId = (int)$pdo->lastInsertId();

            create_notification(
                $pdo,
                (int)$acc['user_id'],
                'Account Adjustment Posted',
                ($type === 'deposit' ? 'Credit of ' : 'Debit of ') . format_bdt($amount) . " on {$acc['account_number']} (Ref: {$ref}).",
                $type === 'deposit' ? 'success' : 'warning'
            );
            evaluate_low_balance_alert($pdo, (int)$acc['user_id'], $acc['account_number'], $newBal, $adjTxnId);
            log_audit($pdo, (int)$admin['id'], 'ADMIN_ADJUSTMENT', "Ref {$ref}: {$type} " . format_bdt($amount) . " on {$acc['account_number']}");
            $pdo->commit();
            set_flash('success', "Adjustment posted ({$ref}).");
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            set_flash('danger', $e->getMessage());
        }
        redirect('admin/accounts.php');
    }
}

$accounts = $pdo->query(
    'SELECT a.*, u.full_name, u.email
     FROM accounts a
     JOIN users u ON u.id = a.user_id
     ORDER BY a.created_at DESC'
)->fetchAll();

$pageTitle  = 'Bank Accounts Control';
$layoutMode = 'portal';
$activeNav  = 'accounts';
require_once __DIR__ . '/../includes/header.php';
?>

<div class="row g-4">
    <div class="col-lg-8">
        <div class="card border-0 shadow-sm rounded-4 p-4">
            <h5 class="fw-bold mb-3">All Customer Accounts (<?= count($accounts) ?>)</h5>
            <div class="table-responsive">
                <table class="table table-hover align-middle mb-0 small">
                    <thead class="table-light text-muted text-uppercase">
                        <tr>
                            <th>Account</th>
                            <th>Owner</th>
                            <th>Type</th>
                            <th class="text-end">Balance</th>
                            <th>Status</th>
                            <th class="text-end">Control</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($accounts as $a): ?>
                            <tr>
                                <td class="font-mono fw-semibold"><?= e($a['account_number']) ?></td>
                                <td>
                                    <div class="fw-semibold text-dark"><?= e($a['full_name']) ?></div>
                                    <div class="text-muted" style="font-size: 0.75rem;"><?= e($a['email']) ?></div>
                                </td>
                                <td class="text-capitalize"><?= e($a['account_type']) ?></td>
                                <td class="text-end fw-bold"><?= e(format_currency($a['balance'])) ?></td>
                                <td><?= status_badge($a['status']) ?></td>
                                <td class="text-end">
                                    <form method="POST" class="d-inline-flex gap-1">
                                        <?= csrf_field() ?>
                                        <input type="hidden" name="action" value="update_account_status">
                                        <input type="hidden" name="account_id" value="<?= (int)$a['id'] ?>">
                                        <select name="status" class="form-select form-select-sm" style="width: 100px;">
                                            <option value="active" <?= $a['status'] === 'active' ? 'selected' : '' ?>>Active</option>
                                            <option value="frozen" <?= $a['status'] === 'frozen' ? 'selected' : '' ?>>Frozen</option>
                                            <option value="closed" <?= $a['status'] === 'closed' ? 'selected' : '' ?>>Closed</option>
                                        </select>
                                        <button type="submit" class="btn btn-sm btn-light border">Apply</button>
                                    </form>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>

    <div class="col-lg-4">
        <div class="card border-0 shadow-sm rounded-4 p-4">
            <h5 class="fw-bold mb-1">Admin Credit / Debit</h5>
            <p class="text-muted small mb-3">Post an audited adjustment directly to any account.</p>
            <form method="POST" class="needs-confirm" data-confirm="Post this administrative balance adjustment?">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="admin_adjustment">
                <div class="mb-3">
                    <label class="form-label small fw-semibold">Target Account</label>
                    <select class="form-select" name="account_id" required>
                        <?php foreach ($accounts as $a): ?>
                            <option value="<?= (int)$a['id'] ?>">
                                <?= e($a['account_number']) ?> — <?= e($a['full_name']) ?> (<?= e(format_currency($a['balance'])) ?>)
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="row g-2 mb-3">
                    <div class="col-6">
                        <label class="form-label small fw-semibold">Operation</label>
                        <select class="form-select" name="adjust_type">
                            <option value="deposit">Credit (+)</option>
                            <option value="withdrawal">Debit (-)</option>
                        </select>
                    </div>
                    <div class="col-6">
                        <label class="form-label small fw-semibold">Amount ($)</label>
                        <input type="number" class="form-control" name="amount" min="0.01" step="0.01" required>
                    </div>
                </div>
                <div class="mb-4">
                    <label class="form-label small fw-semibold">Audit Reason / Memo</label>
                    <input type="text" class="form-control" name="description" placeholder="e.g. Fee waiver or teller deposit" required>
                </div>
                <button type="submit" class="btn btn-primary w-100 rounded-pill fw-semibold">Post Adjustment</button>
            </form>
        </div>
    </div>
</div>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
