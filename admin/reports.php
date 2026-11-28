<?php
/**
 * FinSmart - Admin Cron Operations & System Audit Logs
 */

declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../cron/process_scheduled_transfers.php';
require_once __DIR__ . '/../cron/calculate_interest.php';

$admin = require_role('admin');
$pdo   = getDB();

$cronOutput = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_csrf();
    $action = (string)($_POST['action'] ?? '');

    if ($action === 'run_scheduled') {
        $res = run_scheduled_transfers($pdo, (int)$admin['id']);
        $cronOutput = [
            'title' => 'Scheduled Transfers Batch Run',
            'summary' => "Processed: {$res['processed']} | Succeeded: {$res['succeeded']} | Failed: {$res['failed']}",
            'messages' => $res['messages'],
        ];
    } elseif ($action === 'run_interest') {
        $res = run_monthly_interest($pdo, (int)$admin['id']);
        $cronOutput = [
            'title' => 'Monthly Interest Accrual Run',
            'summary' => "Credited Accounts: {$res['credited_accounts']} | Total Interest Paid: " . format_currency($res['total_interest']),
            'messages' => $res['messages'],
        ];
    }
}

$dueScheduledCount = (int)$pdo->query("SELECT COUNT(*) FROM scheduled_transfers WHERE status = 'active' AND next_run_date <= CURDATE()")->fetchColumn();
$eligibleInterestCount = (int)$pdo->query(
    "SELECT COUNT(*) FROM accounts
     WHERE status = 'active' AND balance > 0 AND interest_rate > 0
       AND (last_interest_date IS NULL OR DATE_FORMAT(last_interest_date, '%Y-%m') < DATE_FORMAT(CURDATE(), '%Y-%m'))"
)->fetchColumn();

$auditAvailable = finsmart_table_exists($pdo, 'audit_logs');
$logs = [];
if ($auditAvailable) {
    $logs = $pdo->query(
        'SELECT l.*, u.full_name, u.email
         FROM audit_logs l
         LEFT JOIN users u ON u.id = l.user_id
         ORDER BY l.created_at DESC LIMIT 40'
    )->fetchAll();
}

$pageTitle  = 'Cron Operations & Audit Logs';
$layoutMode = 'portal';
$activeNav  = 'reports';
require_once __DIR__ . '/../includes/header.php';
?>

<?php if ($cronOutput): ?>
    <div class="alert alert-info border-0 shadow-sm rounded-4 p-4 mb-4">
        <h6 class="fw-bold mb-1"><?= e($cronOutput['title']) ?></h6>
        <div class="small fw-semibold mb-2"><?= e($cronOutput['summary']) ?></div>
        <?php if (!empty($cronOutput['messages'])): ?>
            <ul class="small mb-0">
                <?php foreach ($cronOutput['messages'] as $m): ?>
                    <li><?= e($m) ?></li>
                <?php endforeach; ?>
            </ul>
        <?php else: ?>
            <div class="small text-muted">No eligible records required processing at this time.</div>
        <?php endif; ?>
    </div>
<?php endif; ?>

<div class="row g-4 mb-4">
    <div class="col-md-6">
        <div class="card border-0 shadow-sm rounded-4 p-4 h-100">
            <div class="d-flex justify-content-between align-items-start mb-2">
                <h5 class="fw-bold mb-0">Scheduled Transfers Processor</h5>
                <span class="badge bg-primary-subtle text-primary rounded-pill"><?= $dueScheduledCount ?> due today</span>
            </div>
            <p class="small text-muted">Executes due active standing orders atomically and advances their next scheduled execution date.</p>
            <div class="bg-light rounded-3 p-2 font-mono small text-muted mb-3">
                php C:\xampp\htdocs\FinSmart\cron\process_scheduled_transfers.php
            </div>
            <form method="POST" class="mt-auto">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="run_scheduled">
                <button type="submit" class="btn btn-primary rounded-pill px-4 fw-semibold">
                    <i class="bi bi-play-fill me-1"></i> Run Due Transfers Now
                </button>
            </form>
        </div>
    </div>

    <div class="col-md-6">
        <div class="card border-0 shadow-sm rounded-4 p-4 h-100">
            <div class="d-flex justify-content-between align-items-start mb-2">
                <h5 class="fw-bold mb-0">Monthly Interest Engine</h5>
                <span class="badge bg-success-subtle text-success rounded-pill"><?= $eligibleInterestCount ?> eligible this month</span>
            </div>
            <p class="small text-muted">Credits monthly APY interest to active accounts not yet credited in the current calendar month.</p>
            <div class="bg-light rounded-3 p-2 font-mono small text-muted mb-3">
                php C:\xampp\htdocs\FinSmart\cron\calculate_interest.php
            </div>
            <form method="POST" class="mt-auto">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="run_interest">
                <button type="submit" class="btn btn-success rounded-pill px-4 fw-semibold">
                    <i class="bi bi-percent me-1"></i> Run Interest Accrual Now
                </button>
            </form>
        </div>
    </div>
</div>

<div class="card border-0 shadow-sm rounded-4 p-4">
    <h5 class="fw-bold mb-3">System Security &amp; Audit Trail</h5>
    <?php if (!$auditAvailable): ?>
        <div class="alert alert-warning border-0 small mb-0">
            The <code>audit_logs</code> table is not present yet. Events are still recorded in the PHP error log. Run <code>database/migrate.php</code> to enable database audit trail history.
        </div>
    <?php else: ?>
    <div class="table-responsive">
        <table class="table table-sm table-hover align-middle mb-0 small">
            <thead class="table-light text-muted text-uppercase">
                <tr>
                    <th>Action</th>
                    <th>Actor</th>
                    <th>Details</th>
                    <th>IP</th>
                    <th>Timestamp</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($logs as $log): ?>
                    <tr>
                        <td class="font-mono fw-semibold text-primary"><?= e($log['action']) ?></td>
                        <td><?= e($log['full_name'] ?? 'System / Guest') ?></td>
                        <td><?= e($log['details']) ?></td>
                        <td class="font-mono text-muted"><?= e($log['ip_address']) ?></td>
                        <td class="text-muted"><?= e(date('M d, Y H:i:s', strtotime($log['created_at']))) ?></td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <?php endif; ?>
</div>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
