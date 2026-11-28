<?php
/**
 * FinSmart - Customer Bank Accounts Management
 */

declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
$user = require_role('customer');
$pdo  = getDB();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_csrf();
    $action = (string)($_POST['action'] ?? '');

    if ($action === 'open_account') {
        $type = (string)($_POST['account_type'] ?? 'savings');
        if (!array_key_exists($type, INTEREST_RATES)) {
            set_flash('danger', 'Invalid account type selected.');
            redirect('customer/accounts.php');
        }

        // Cap customer accounts at 5 to keep portfolio tidy
        $cntStmt = $pdo->prepare("SELECT COUNT(*) FROM accounts WHERE user_id = ? AND status != 'closed'");
        $cntStmt->execute([$user['id']]);
        if ((int)$cntStmt->fetchColumn() >= 5) {
            set_flash('warning', 'You have reached the maximum of 5 open accounts.');
            redirect('customer/accounts.php');
        }

        $accNum = generate_account_number($pdo);
        $rate   = INTEREST_RATES[$type];
        $limit  = $type === 'business' ? 25000.00 : 10000.00;

        $pdo->prepare(
            'INSERT INTO accounts (user_id, account_number, account_type, balance, currency, interest_rate, daily_transfer_limit, approval_status, status)
             VALUES (?, ?, ?, 0.00, ?, ?, ?, ?, ?)'
        )->execute([$user['id'], $accNum, $type, APP_CURRENCY, $rate, $limit, 'approved', 'active']);

        create_notification($pdo, (int)$user['id'], 'New Account Opened', "Your new {$type} account ({$accNum}) is ready.", 'success');
        log_audit($pdo, (int)$user['id'], 'ACCOUNT_OPENED', "Opened {$type} account {$accNum}");
        set_flash('success', "New {$type} account opened: {$accNum}");
        redirect('customer/accounts.php');
    } elseif ($action === 'update_limit') {
        $accountId = (int)($_POST['account_id'] ?? 0);
        $newLimit  = round((float)($_POST['daily_transfer_limit'] ?? 0), 2);

        if ($newLimit < 100 || $newLimit > 50000) {
            set_flash('danger', 'Daily transfer limit must be between $100.00 and $50,000.00.');
            redirect('customer/accounts.php');
        }

        $upd = $pdo->prepare('UPDATE accounts SET daily_transfer_limit = ? WHERE id = ? AND user_id = ?');
        $upd->execute([$newLimit, $accountId, $user['id']]);
        if ($upd->rowCount() > 0) {
            log_audit($pdo, (int)$user['id'], 'LIMIT_UPDATED', "Updated daily limit on account #{$accountId} to $" . number_format($newLimit, 2));
            set_flash('success', 'Daily transfer limit updated to ' . format_currency($newLimit) . '.');
        }
        redirect('customer/accounts.php');
    }
}

$stmt = $pdo->prepare('SELECT * FROM accounts WHERE user_id = ? ORDER BY created_at ASC');
$stmt->execute([$user['id']]);
$accounts = $stmt->fetchAll();

$pageTitle  = 'My Accounts';
$layoutMode = 'portal';
$activeNav  = 'accounts';
require_once __DIR__ . '/../includes/header.php';
?>

<div class="row g-4">
    <div class="col-lg-8">
        <div class="row g-4">
            <?php foreach ($accounts as $acc): ?>
                <div class="col-md-6">
                    <div class="card border-0 shadow-sm rounded-4 p-4 h-100">
                        <div class="d-flex justify-content-between align-items-start mb-3">
                            <div>
                                <span class="badge bg-primary-subtle text-primary text-uppercase fw-semibold"><?= e($acc['account_type']) ?></span>
                                <h5 class="font-mono fw-bold mt-2 mb-0 d-flex align-items-center gap-2">
                                    <span><?= e($acc['account_number']) ?></span>
                                    <button type="button" class="btn btn-sm btn-light border copy-btn py-0 px-2" data-copy="<?= e($acc['account_number']) ?>" title="Copy">
                                        <i class="bi bi-copy"></i>
                                    </button>
                                </h5>
                            </div>
                            <?= status_badge($acc['status']) ?>
                        </div>

                        <div class="my-3">
                            <div class="small text-muted">Available Balance</div>
                            <div class="h2 fw-extrabold text-dark mb-0"><?= e(format_currency($acc['balance'])) ?></div>
                        </div>

                        <div class="row g-2 small text-muted border-top pt-3 mb-3">
                            <div class="col-6">
                                <div>Interest Rate</div>
                                <strong class="text-dark"><?= e($acc['interest_rate']) ?>% APY</strong>
                            </div>
                            <div class="col-6">
                                <div>Opened On</div>
                                <strong class="text-dark"><?= e(date('M d, Y', strtotime($acc['created_at']))) ?></strong>
                            </div>
                        </div>

                        <form method="POST" class="mt-auto pt-3 border-top">
                            <?= csrf_field() ?>
                            <input type="hidden" name="action" value="update_limit">
                            <input type="hidden" name="account_id" value="<?= (int)$acc['id'] ?>">
                            <label class="form-label small fw-semibold mb-1">Daily Transfer Limit ($)</label>
                            <div class="input-group input-group-sm">
                                <input type="number" name="daily_transfer_limit" class="form-control" min="100" max="50000" step="100" value="<?= e((string)$acc['daily_transfer_limit']) ?>">
                                <button type="submit" class="btn btn-outline-primary">Save</button>
                            </div>
                        </form>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>
    </div>

    <div class="col-lg-4">
        <div class="card border-0 shadow-sm rounded-4 p-4">
            <h5 class="fw-bold mb-2">Open Additional Account</h5>
            <p class="text-muted small">Separate everyday spending from high-yield savings or business cashflow.</p>
            <form method="POST">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="open_account">
                <div class="mb-3">
                    <label for="account_type" class="form-label fw-semibold small">Account Type</label>
                    <select class="form-select" id="account_type" name="account_type">
                        <option value="savings">High-Yield Savings (4.25% APY)</option>
                        <option value="checking">Smart Checking (0.50% APY)</option>
                        <option value="business">Business Account (1.50% APY)</option>
                    </select>
                </div>
                <button type="submit" class="btn btn-primary w-100 rounded-pill fw-semibold">
                    <i class="bi bi-plus-circle me-1"></i> Open Account Instantly
                </button>
            </form>
        </div>
    </div>
</div>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
