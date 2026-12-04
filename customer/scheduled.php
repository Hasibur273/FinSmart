<?php
/**
 * FinSmart - Scheduled Bank Transfers (Customer Portal)
 * Stores scheduled transfers in `scheduled_transfers` using existing `accounts` and `users` tables.
 * Transfers are executed strictly via `cron/process_scheduled_transfers.php` (never on dashboard/page loads).
 */

declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
$user = require_role('customer');
$pdo  = getDB();

$allowedCategories  = ['Food', 'Bills', 'Education', 'Shopping', 'Others'];
$allowedFrequencies = ['once', 'daily', 'weekly', 'monthly', 'yearly'];
$today              = date('Y-m-d');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_csrf();
    $action = (string)($_POST['action'] ?? '');

    if ($action === 'create_schedule') {
        $fromAccountId   = (int)($_POST['from_account_id'] ?? 0);
        $toAccountNumber = strtoupper(trim((string)($_POST['to_account_number'] ?? '')));
        $amount          = round((float)($_POST['amount'] ?? 0), 2);
        $rawCategory     = trim((string)($_POST['category'] ?? 'Bills'));
        $category        = in_array($rawCategory, $allowedCategories, true) ? $rawCategory : 'Bills';
        $frequency       = trim((string)($_POST['frequency'] ?? 'once'));
        $nextRunDate     = trim((string)($_POST['next_run_date'] ?? $today));
        $description     = mb_substr(trim((string)($_POST['description'] ?? '')), 0, 255);
        $cleanDesc       = $description !== '' ? $description : 'Scheduled Bank Transfer';

        $validDate = false;
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $nextRunDate, $dm)) {
            $validDate = checkdate((int)$dm[2], (int)$dm[3], (int)$dm[1]);
        }

        // Verify source account ownership, approval, and active status
        $srcCheck = $pdo->prepare(
            "SELECT a.id, a.account_number, a.balance
             FROM accounts a
             JOIN users u ON u.id = a.user_id
             WHERE a.id = ? AND a.user_id = ?
               AND a.approval_status = 'approved' AND a.status = 'active'
               AND u.approval_status = 'approved' AND u.account_status = 'active'
             LIMIT 1"
        );
        $srcCheck->execute([$fromAccountId, $user['id']]);
        $srcAcc = $srcCheck->fetch();

        // Verify recipient account exists and belongs to an approved active customer
        $dstCheck = $pdo->prepare(
            "SELECT a.id, a.account_number, u.full_name
             FROM accounts a
             JOIN users u ON u.id = a.user_id
             WHERE a.account_number = ?
               AND a.approval_status = 'approved' AND a.status = 'active'
               AND u.approval_status = 'approved' AND u.account_status = 'active'
             LIMIT 1"
        );
        $dstCheck->execute([$toAccountNumber]);
        $dstAcc = $dstCheck->fetch();

        if (!$srcAcc) {
            set_flash('danger', 'Unauthorized or inactive source account selected.');
        } elseif (!$dstAcc) {
            set_flash('danger', 'Recipient account was not found or is not approved and active.');
        } elseif ((int)$srcAcc['id'] === (int)$dstAcc['id']) {
            set_flash('danger', 'Self-transfer to the same account is not allowed. Source and recipient accounts must be different.');
        } elseif ($amount <= 0 || $amount > 1000000) {
            set_flash('danger', 'Transfer amount must be greater than 0 BDT (up to 1,000,000.00 BDT).');
        } elseif (!in_array($frequency, $allowedFrequencies, true)) {
            set_flash('danger', 'Invalid schedule frequency selected.');
        } elseif (!$validDate || $nextRunDate < $today) {
            set_flash('danger', 'Please choose today or a valid future transfer date.');
        } else {
            $pdo->prepare(
                'INSERT INTO scheduled_transfers (user_id, from_account_id, to_account_id, amount, category, frequency, description, next_run_date, status)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
            )->execute([
                (int)$user['id'],
                (int)$srcAcc['id'],
                (int)$dstAcc['id'],
                $amount,
                $category,
                $frequency,
                $cleanDesc,
                $nextRunDate,
                'active',
            ]);

            log_audit(
                $pdo,
                (int)$user['id'],
                'SCHEDULE_CREATED',
                "Scheduled {$frequency} transfer of " . format_bdt($amount) . " to {$dstAcc['account_number']} for {$nextRunDate}"
            );

            $balNote = ((float)$srcAcc['balance'] < $amount)
                ? ' Note: Your current balance (' . format_bdt($srcAcc['balance']) . ') is below the scheduled amount; sufficient funds will be required at execution time.'
                : '';
            set_flash(
                'success',
                'Transfer of ' . format_bdt($amount) . " to {$dstAcc['full_name']} ({$dstAcc['account_number']}) scheduled for {$nextRunDate}.{$balNote}"
            );
        }
        redirect('customer/scheduled.php');

    } elseif ($action === 'cancel_schedule') {
        $schedId = (int)($_POST['schedule_id'] ?? 0);
        $upd = $pdo->prepare(
            "UPDATE scheduled_transfers
             SET status = 'cancelled'
             WHERE id = ? AND user_id = ? AND status IN ('active', 'paused')"
        );
        $upd->execute([$schedId, $user['id']]);
        if ($upd->rowCount() > 0) {
            log_audit($pdo, (int)$user['id'], 'SCHEDULE_CANCELLED', "Cancelled scheduled transfer #{$schedId}");
            set_flash('info', 'Scheduled transfer cancelled.');
        } else {
            set_flash('warning', 'Only pending scheduled transfers you own can be cancelled.');
        }
        redirect('customer/scheduled.php');

    } elseif ($action === 'toggle_schedule') {
        $schedId   = (int)($_POST['schedule_id'] ?? 0);
        $newStatus = (string)($_POST['new_status'] ?? 'paused');
        if (in_array($newStatus, ['active', 'paused'], true)) {
            $upd = $pdo->prepare(
                "UPDATE scheduled_transfers
                 SET status = ?
                 WHERE id = ? AND user_id = ? AND frequency <> 'once' AND status IN ('active', 'paused')"
            );
            $upd->execute([$newStatus, $schedId, $user['id']]);
            if ($upd->rowCount() > 0) {
                set_flash('info', 'Recurring transfer status updated to ' . $newStatus . '.');
            } else {
                set_flash('warning', 'Unable to update status for that scheduled transfer.');
            }
        }
        redirect('customer/scheduled.php');

    } elseif ($action === 'delete_schedule') {
        $schedId = (int)($_POST['schedule_id'] ?? 0);
        $del = $pdo->prepare(
            "DELETE FROM scheduled_transfers
             WHERE id = ? AND user_id = ? AND status IN ('cancelled', 'failed', 'completed')"
        );
        $del->execute([$schedId, $user['id']]);
        if ($del->rowCount() > 0) {
            set_flash('info', 'Completed/cancelled scheduled transfer record removed.');
        } else {
            set_flash('warning', 'Cancel a pending scheduled transfer before removing it from history.');
        }
        redirect('customer/scheduled.php');
    }
}

$acctStmt = $pdo->prepare(
    "SELECT * FROM accounts
     WHERE user_id = ? AND approval_status = 'approved' AND status = 'active'
     ORDER BY id ASC"
);
$acctStmt->execute([$user['id']]);
$accounts = $acctStmt->fetchAll();

// Recent verified recipients (from accounts & users tables via customer's transfers)
$recStmt = $pdo->prepare(
    "SELECT DISTINCT ra.account_number, ra.account_type, ru.full_name
     FROM transactions t
     JOIN accounts ra ON ra.id = t.related_account_id
     JOIN users ru ON ru.id = ra.user_id
     WHERE t.user_id = ?
       AND t.transaction_type = 'transfer'
       AND ra.approval_status = 'approved' AND ra.status = 'active'
       AND ru.approval_status = 'approved' AND ru.account_status = 'active'
     ORDER BY t.created_at DESC
     LIMIT 6"
);
$recStmt->execute([$user['id']]);
$recentRecipients = $recStmt->fetchAll();

$filterStatus = trim((string)($_GET['status'] ?? 'all'));
$validFilters = ['all', 'active', 'paused', 'completed', 'cancelled', 'failed'];
if (!in_array($filterStatus, $validFilters, true)) {
    $filterStatus = 'all';
}

$whereSql = 'WHERE s.user_id = ?';
$params   = [(int)$user['id']];
if ($filterStatus !== 'all') {
    $whereSql .= ' AND s.status = ?';
    $params[]  = $filterStatus;
}

$schedStmt = $pdo->prepare(
    "SELECT s.*,
            fa.account_number AS from_account_number,
            fa.balance AS from_account_balance,
            ta.account_number AS to_account_number,
            ta.account_type AS to_account_type,
            ru.full_name AS recipient_name
     FROM scheduled_transfers s
     JOIN accounts fa ON fa.id = s.from_account_id
     JOIN accounts ta ON ta.id = s.to_account_id
     JOIN users ru ON ru.id = ta.user_id
     {$whereSql}
     ORDER BY
       CASE WHEN s.status = 'active' THEN 0 WHEN s.status = 'paused' THEN 1 ELSE 2 END,
       s.next_run_date ASC,
       s.id DESC"
);
$schedStmt->execute($params);
$schedules = $schedStmt->fetchAll();

// Compute summary counts across all statuses for this customer
$summaryStmt = $pdo->prepare(
    'SELECT status, COUNT(*) AS cnt, COALESCE(SUM(amount), 0) AS total_amt
     FROM scheduled_transfers
     WHERE user_id = ?
     GROUP BY status'
);
$summaryStmt->execute([$user['id']]);
$statusCounts = ['active' => 0, 'paused' => 0, 'completed' => 0, 'cancelled' => 0, 'failed' => 0];
$pendingAmount = 0.0;
foreach ($summaryStmt->fetchAll() as $sr) {
    $st = (string)$sr['status'];
    if (array_key_exists($st, $statusCounts)) {
        $statusCounts[$st] = (int)$sr['cnt'];
    }
    if ($st === 'active') {
        $pendingAmount = (float)$sr['total_amt'];
    }
}

$pageTitle  = 'Scheduled Transfers';
$layoutMode = 'portal';
$activeNav  = 'scheduled';
require_once __DIR__ . '/../includes/header.php';
?>

<div id="scheduledSectionRoot" data-filter-status="<?= e($filterStatus) ?>">
<div id="scheduledApiFeedback" class="d-none" role="status" aria-live="polite"></div>

<!-- Summary Metrics -->
<div class="row g-3 g-lg-4 mb-4">
    <div class="col-sm-6 col-xl-3">
        <div class="card border-0 shadow-sm rounded-4 p-4 h-100">
            <div class="small text-muted fw-semibold">Pending Scheduled</div>
            <div class="h3 fw-bold text-primary mt-1 mb-0" id="scheduledActiveCount"><?= $statusCounts['active'] ?></div>
            <div class="small text-muted mt-1" id="scheduledPendingAmount">Total queued: <?= e(format_bdt($pendingAmount)) ?></div>
        </div>
    </div>
    <div class="col-sm-6 col-xl-3">
        <div class="card border-0 shadow-sm rounded-4 p-4 h-100">
            <div class="small text-muted fw-semibold">Executed / Completed</div>
            <div class="h3 fw-bold text-success mt-1 mb-0" id="scheduledCompletedCount"><?= $statusCounts['completed'] ?></div>
            <div class="small text-muted mt-1">Atomic settled transfers</div>
        </div>
    </div>
    <div class="col-sm-6 col-xl-3">
        <div class="card border-0 shadow-sm rounded-4 p-4 h-100">
            <div class="small text-muted fw-semibold">Cancelled</div>
            <div class="h3 fw-bold text-secondary mt-1 mb-0" id="scheduledCancelledCount"><?= $statusCounts['cancelled'] ?></div>
            <div class="small text-muted mt-1">Stopped before execution</div>
        </div>
    </div>
    <div class="col-sm-6 col-xl-3">
        <div class="card border-0 shadow-sm rounded-4 p-4 h-100">
            <div class="small text-muted fw-semibold">Failed Attempts</div>
            <div class="h3 fw-bold <?= $statusCounts['failed'] > 0 ? 'text-danger' : 'text-dark' ?> mt-1 mb-0" id="scheduledFailedCount"><?= $statusCounts['failed'] ?></div>
            <div class="small text-muted mt-1">e.g. insufficient balance</div>
        </div>
    </div>
</div>

<div class="row g-4">
    <div class="col-lg-8">
        <div class="card border-0 shadow-sm rounded-4 p-4 h-100">
            <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
                <div>
                    <h5 class="fw-bold mb-1">Scheduled Bank Transfers</h5>
                    <p class="text-muted small mb-0">Due transfers are processed securely by FinSmart&rsquo;s background cron processor.</p>
                </div>
                <div class="btn-group btn-group-sm" role="group" aria-label="Filter scheduled transfers" id="scheduledFilterGroup">
                    <?php
                    $filterLabels = [
                        'all'       => 'All',
                        'active'    => 'Pending',
                        'completed' => 'Completed',
                        'cancelled' => 'Cancelled',
                        'failed'    => 'Failed',
                    ];
                    foreach ($filterLabels as $fKey => $fLabel):
                        $isCur = ($filterStatus === $fKey);
                    ?>
                        <a href="<?= e(base_url('customer/scheduled.php' . ($fKey === 'all' ? '' : '?status=' . $fKey))) ?>"
                           data-filter-status="<?= e($fKey) ?>"
                           class="btn <?= $isCur ? 'btn-primary' : 'btn-outline-secondary' ?>">
                            <?= e($fLabel) ?>
                        </a>
                    <?php endforeach; ?>
                </div>
            </div>

            <div class="table-responsive">
                <table class="table table-hover align-middle mb-0 small" id="scheduledTransfersTable">
                    <thead class="table-light text-muted text-uppercase">
                        <tr>
                            <th>Scheduled Date</th>
                            <th>Recipient</th>
                            <th>Amount</th>
                            <th>Status</th>
                            <th class="text-end">Actions</th>
                        </tr>
                    </thead>
                    <tbody id="scheduledTransfersTbody">
                        <?php if (empty($schedules)): ?>
                            <tr>
                                <td colspan="5" class="text-center text-muted py-5">
                                    No scheduled transfers found for this filter.
                                </td>
                            </tr>
                        <?php else: ?>
                            <?php foreach ($schedules as $s): ?>
                                <?php
                                $isLowForSchedule = ($s['status'] === 'active') && ((float)$s['from_account_balance'] < (float)$s['amount']);
                                $freqLabel = $s['frequency'] === 'once' ? 'One-Time' : ucfirst((string)$s['frequency']);
                                $statusDisplay = match ($s['status']) {
                                    'active' => ($s['frequency'] === 'once' ? 'pending' : 'active'),
                                    default  => (string)$s['status'],
                                };
                                ?>
                                <tr data-schedule-id="<?= (int)$s['id'] ?>">
                                    <td>
                                        <div class="fw-semibold text-dark"><?= e(date('M d, Y', strtotime((string)$s['next_run_date']))) ?></div>
                                        <div class="text-muted" style="font-size: 0.76rem;">
                                            <span class="badge bg-light text-dark border"><?= e($freqLabel) ?></span>
                                            <?php if (!empty($s['last_run_at'])): ?>
                                                &bull; Last run: <?= e(date('M d, H:i', strtotime((string)$s['last_run_at']))) ?>
                                            <?php endif; ?>
                                        </div>
                                    </td>
                                    <td>
                                        <div class="fw-semibold text-dark"><?= e($s['recipient_name']) ?></div>
                                        <div class="font-mono text-muted" style="font-size: 0.76rem;">
                                            From <?= e($s['from_account_number']) ?> &rarr; <strong><?= e($s['to_account_number']) ?></strong>
                                        </div>
                                        <div class="text-muted" style="font-size: 0.76rem;">
                                            <?= e($s['description'] ?: 'Scheduled Bank Transfer') ?>
                                        </div>
                                        <?php if ($s['status'] === 'failed' && !empty($s['failure_reason'])): ?>
                                            <div class="text-danger mt-1" style="font-size: 0.75rem;">
                                                <i class="bi bi-exclamation-circle me-1"></i><?= e($s['failure_reason']) ?>
                                            </div>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <div class="fw-bold text-dark"><?= e(format_bdt($s['amount'])) ?></div>
                                        <div><span class="badge bg-light text-dark border"><?= e($s['category']) ?></span></div>
                                        <?php if ($isLowForSchedule): ?>
                                            <div class="text-warning-emphasis mt-1" style="font-size: 0.72rem;" title="Source account balance is currently below this scheduled amount">
                                                <i class="bi bi-exclamation-triangle me-1"></i>Low balance now
                                            </div>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <?= status_badge($statusDisplay) ?>
                                    </td>
                                    <td class="text-end">
                                        <div class="d-inline-flex gap-1 flex-wrap justify-content-end">
                                            <?php if (in_array($s['status'], ['active', 'paused'], true)): ?>
                                                <?php if ($s['frequency'] !== 'once'): ?>
                                                    <form method="POST" class="m-0 schedule-toggle-form" data-schedule-id="<?= (int)$s['id'] ?>" data-new-status="<?= $s['status'] === 'active' ? 'paused' : 'active' ?>">
                                                        <?= csrf_field() ?>
                                                        <input type="hidden" name="action" value="toggle_schedule">
                                                        <input type="hidden" name="schedule_id" value="<?= (int)$s['id'] ?>">
                                                        <input type="hidden" name="new_status" value="<?= $s['status'] === 'active' ? 'paused' : 'active' ?>">
                                                        <button type="submit" class="btn btn-sm btn-light border">
                                                            <?= $s['status'] === 'active' ? 'Pause' : 'Resume' ?>
                                                        </button>
                                                    </form>
                                                <?php endif; ?>
                                                <form method="POST" class="m-0 needs-confirm schedule-cancel-form" data-schedule-id="<?= (int)$s['id'] ?>" data-confirm="Cancel this pending scheduled transfer?">
                                                    <?= csrf_field() ?>
                                                    <input type="hidden" name="action" value="cancel_schedule">
                                                    <input type="hidden" name="schedule_id" value="<?= (int)$s['id'] ?>">
                                                    <button type="submit" class="btn btn-sm btn-outline-danger">Cancel</button>
                                                </form>
                                            <?php else: ?>
                                                <form method="POST" class="m-0 needs-confirm schedule-delete-form" data-schedule-id="<?= (int)$s['id'] ?>" data-confirm="Remove this historical schedule record?">
                                                    <?= csrf_field() ?>
                                                    <input type="hidden" name="action" value="delete_schedule">
                                                    <input type="hidden" name="schedule_id" value="<?= (int)$s['id'] ?>">
                                                    <button type="submit" class="btn btn-sm btn-outline-secondary" title="Remove from history">
                                                        <i class="bi bi-trash"></i>
                                                    </button>
                                                </form>
                                            <?php endif; ?>
                                        </div>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>

            <div class="alert alert-light border rounded-4 mt-4 mb-0 small">
                <div class="fw-semibold mb-1"><i class="bi bi-cpu me-1 text-primary"></i> Scheduled Execution Mechanism (Cron CLI)</div>
                <div class="text-muted mb-1">Due transfers never run silently on dashboard visits. Execute due schedules manually or via Windows Task Scheduler / cron:</div>
                <code class="d-block bg-white border rounded px-2 py-1 text-dark">C:\xampp\php\php.exe C:\xampp\htdocs\FinSmart\cron\process_scheduled_transfers.php</code>
            </div>
        </div>
    </div>

    <div class="col-lg-4">
        <div class="card border-0 shadow-sm rounded-4 p-4 mb-4">
            <h5 class="fw-bold mb-1">Schedule a Transfer</h5>
            <p class="small text-muted mb-3">Set a future execution date. Balances are locked and validated atomically at execution time.</p>

            <?php if (empty($accounts)): ?>
                <div class="alert alert-warning border-0 mb-0 small">
                    You need at least one approved active bank account to schedule transfers.
                </div>
            <?php else: ?>
                <form method="POST" id="scheduleTransferForm">
                    <?= csrf_field() ?>
                    <input type="hidden" name="action" value="create_schedule">

                    <div class="mb-3">
                        <label for="from_account_id" class="form-label small fw-semibold">From Account</label>
                        <select class="form-select" id="from_account_id" name="from_account_id" required>
                            <?php foreach ($accounts as $acc): ?>
                                <option value="<?= (int)$acc['id'] ?>" data-balance="<?= e(number_format((float)$acc['balance'], 2, '.', '')) ?>">
                                    <?= e(ucfirst($acc['account_type'])) ?> (<?= e($acc['account_number']) ?>) &mdash; <?= e(format_bdt($acc['balance'])) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <div class="mb-3">
                        <label for="to_account_number" class="form-label small fw-semibold">Recipient Account Number</label>
                        <div class="input-group">
                            <input type="text" class="form-control font-mono text-uppercase" id="to_account_number" name="to_account_number"
                                   placeholder="e.g. FS1000002001" required>
                            <button type="button" class="btn btn-outline-secondary" id="verifyAccountBtn">Verify</button>
                        </div>
                        <div id="accountLookupResult" class="small mt-2"></div>
                    </div>

                    <div class="row g-2 mb-3">
                        <div class="col-6">
                            <label for="sched_amount" class="form-label small fw-semibold">Amount (BDT)</label>
                            <input type="number" class="form-control" id="sched_amount" name="amount" min="0.01" max="1000000" step="0.01" placeholder="500.00" required>
                        </div>
                        <div class="col-6">
                            <label for="sched_category" class="form-label small fw-semibold">Category</label>
                            <select class="form-select" id="sched_category" name="category">
                                <?php foreach ($allowedCategories as $cat): ?>
                                    <option value="<?= e($cat) ?>" <?= $cat === 'Bills' ? 'selected' : '' ?>><?= e($cat) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                    </div>

                    <div class="row g-2 mb-3">
                        <div class="col-6">
                            <label for="next_run_date" class="form-label small fw-semibold">Transfer Date</label>
                            <input type="date" class="form-control" id="next_run_date" name="next_run_date" min="<?= e($today) ?>" value="<?= e($today) ?>" required>
                        </div>
                        <div class="col-6">
                            <label for="sched_frequency" class="form-label small fw-semibold">Schedule Type</label>
                            <select class="form-select" id="sched_frequency" name="frequency">
                                <option value="once" selected>One-Time</option>
                                <option value="daily">Daily</option>
                                <option value="weekly">Weekly</option>
                                <option value="monthly">Monthly</option>
                                <option value="yearly">Yearly</option>
                            </select>
                        </div>
                    </div>

                    <div class="mb-4">
                        <label for="sched_description" class="form-label small fw-semibold">Description / Reference Note</label>
                        <input type="text" class="form-control" id="sched_description" name="description" maxlength="255" placeholder="e.g. Monthly Apartment Rent">
                    </div>

                    <button type="submit" class="btn btn-primary w-100 rounded-pill fw-semibold">
                        <i class="bi bi-calendar2-plus me-1"></i> Schedule Transfer
                    </button>
                </form>
            <?php endif; ?>
        </div>

        <?php if (!empty($recentRecipients)): ?>
        <div class="card border-0 shadow-sm rounded-4 p-4">
            <h6 class="fw-bold mb-3">Quick-Fill Verified Recipients</h6>
            <div class="d-grid gap-2">
                <?php foreach ($recentRecipients as $r): ?>
                    <button type="button" class="btn btn-light border text-start d-flex justify-content-between align-items-center quick-fill-account"
                            data-account="<?= e($r['account_number']) ?>">
                        <div>
                            <div class="fw-semibold small"><?= e($r['full_name']) ?></div>
                            <div class="font-mono text-muted" style="font-size: 0.76rem;"><?= e($r['account_number']) ?> &bull; <?= e(ucfirst($r['account_type'])) ?></div>
                        </div>
                        <i class="bi bi-arrow-up-right-circle text-primary"></i>
                    </button>
                <?php endforeach; ?>
            </div>
        </div>
        <?php endif; ?>
    </div>
</div>
</div>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
