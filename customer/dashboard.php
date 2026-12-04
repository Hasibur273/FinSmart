<?php
/**
 * FinSmart - Customer Smart Banking Dashboard
 * Protected by role-based authentication (customer + approved + active).
 */

declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/monthly_budget_module.php';
$user = require_role('customer');

$pdo = getDB();
$budgetGuard = get_monthly_budget_guard_data($pdo, (int)$user['id'], date('Y-m'));

// Fetch customer accounts
$acctStmt = $pdo->prepare('SELECT * FROM accounts WHERE user_id = ? ORDER BY created_at ASC');
$acctStmt->execute([$user['id']]);
$accounts = $acctStmt->fetchAll();

$totalBalance = array_reduce(
    $accounts,
    static fn(float $carry, array $a): float => $carry + (float)$a['balance'],
    0.0
);

// Monitor active/open accounts for balances strictly below 500 BDT
$lowBalanceAccounts = array_values(array_filter(
    $accounts,
    static fn(array $a): bool => $a['status'] !== 'closed' && is_low_balance($a['balance'])
));

// Build last 6 months chart map
$monthMap = [];
for ($i = 5; $i >= 0; $i--) {
    $ym = date('Y-m', strtotime("-{$i} months"));
    $monthMap[$ym] = [
        'label'   => date('M Y', strtotime($ym . '-01')),
        'income'  => 0.0,
        'expense' => 0.0,
    ];
}

// Monthly income (deposit + received) and outflow (transfer) for current month
$incStmt = $pdo->prepare(
    "SELECT COALESCE(SUM(amount), 0) FROM transactions
     WHERE user_id = ? AND status = 'completed'
       AND transaction_type IN ('deposit', 'received')
       AND YEAR(created_at) = YEAR(CURDATE()) AND MONTH(created_at) = MONTH(CURDATE())"
);
$incStmt->execute([$user['id']]);
$monthlyIncome = (float)$incStmt->fetchColumn();

$expStmt = $pdo->prepare(
    "SELECT COALESCE(SUM(amount), 0) FROM transactions
     WHERE user_id = ? AND status = 'completed'
       AND transaction_type = 'transfer'
       AND YEAR(created_at) = YEAR(CURDATE()) AND MONTH(created_at) = MONTH(CURDATE())"
);
$expStmt->execute([$user['id']]);
$monthlyExpense = (float)$expStmt->fetchColumn();

// 6-month cashflow trend
$trendStmt = $pdo->prepare(
    "SELECT DATE_FORMAT(created_at, '%Y-%m') AS ym,
            SUM(CASE WHEN transaction_type IN ('deposit', 'received') THEN amount ELSE 0 END) AS total_in,
            SUM(CASE WHEN transaction_type = 'transfer' THEN amount ELSE 0 END) AS total_out
     FROM transactions
     WHERE user_id = ? AND status = 'completed'
       AND created_at >= DATE_SUB(DATE_FORMAT(CURDATE(), '%Y-%m-01'), INTERVAL 5 MONTH)
     GROUP BY ym
     ORDER BY ym ASC"
);
$trendStmt->execute([$user['id']]);
foreach ($trendStmt->fetchAll() as $row) {
    if (isset($monthMap[$row['ym']])) {
        $monthMap[$row['ym']]['income']  = (float)$row['total_in'];
        $monthMap[$row['ym']]['expense'] = (float)$row['total_out'];
    }
}

$monthLabels   = [];
$incomeSeries  = [];
$expenseSeries = [];
foreach ($monthMap as $m) {
    $monthLabels[]   = $m['label'];
    $incomeSeries[]  = $m['income'];
    $expenseSeries[] = $m['expense'];
}

// Monthly Smart Expense Chart & Summary (excludes deposits & incoming 'received' transfers)
$selectedExpenseMonth = trim((string)($_GET['expense_month'] ?? date('Y-m')));
if (!preg_match('/^\d{4}-\d{2}$/', $selectedExpenseMonth)) {
    $selectedExpenseMonth = date('Y-m');
}
$selectedMonthLabel = date('F Y', strtotime($selectedExpenseMonth . '-01'));

$expenseCategories  = ['Food', 'Bills', 'Education', 'Shopping', 'Others'];
$expenseByCategory  = array_fill_keys($expenseCategories, 0.0);
$expenseCountByCat  = array_fill_keys($expenseCategories, 0);

$catStmt = $pdo->prepare(
    "SELECT category, COALESCE(SUM(amount), 0) AS total, COUNT(*) AS txn_count
     FROM transactions
     WHERE user_id = ?
       AND status = 'completed'
       AND transaction_type = 'transfer'
       AND transaction_type NOT IN ('deposit', 'received')
       AND DATE_FORMAT(created_at, '%Y-%m') = ?
     GROUP BY category"
);
$catStmt->execute([$user['id'], $selectedExpenseMonth]);
foreach ($catStmt->fetchAll() as $row) {
    $catName = (string)$row['category'];
    if (array_key_exists($catName, $expenseByCategory)) {
        $expenseByCategory[$catName] = round((float)$row['total'], 2);
        $expenseCountByCat[$catName] = (int)$row['txn_count'];
    }
}

$monthlyExpenseChartTotal = round(array_sum($expenseByCategory), 2);
$monthlyExpenseTxnCount   = array_sum($expenseCountByCat);

$expenseSummaryRows = [];
$categoryLabels     = [];
$categoryTotals     = [];
$categoryPercents   = [];
$topExpenseCategory = null;
$topExpenseAmount   = 0.0;

foreach ($expenseCategories as $catName) {
    $amt = $expenseByCategory[$catName];
    $pct = $monthlyExpenseChartTotal > 0 ? round(($amt / $monthlyExpenseChartTotal) * 100, 1) : 0.0;
    $cnt = $expenseCountByCat[$catName];

    $expenseSummaryRows[] = [
        'category' => $catName,
        'amount'   => $amt,
        'percent'  => $pct,
        'count'    => $cnt,
    ];
    $categoryLabels[]   = $catName;
    $categoryTotals[]   = $amt;
    $categoryPercents[] = $pct;

    if ($amt > $topExpenseAmount) {
        $topExpenseAmount   = $amt;
        $topExpenseCategory = $catName;
    }
}

// Recent transactions
$txnStmt = $pdo->prepare(
    'SELECT t.*, a.account_number AS primary_acc, ra.account_number AS related_acc
     FROM transactions t
     JOIN accounts a ON a.id = t.account_id
     LEFT JOIN accounts ra ON ra.id = t.related_account_id
     WHERE t.user_id = ?
     ORDER BY t.created_at DESC
     LIMIT 8'
);
$txnStmt->execute([$user['id']]);
$recentTxns = $txnStmt->fetchAll();

// Savings goals & scheduled transfers summary
$goalsStmt = $pdo->prepare('SELECT * FROM savings_goals WHERE user_id = ? ORDER BY status ASC, created_at DESC LIMIT 3');
$goalsStmt->execute([$user['id']]);
$goals = $goalsStmt->fetchAll();

$schedStmt = $pdo->prepare("SELECT COUNT(*) FROM scheduled_transfers WHERE user_id = ? AND status = 'active'");
$schedStmt->execute([$user['id']]);
$activeScheduledCount = (int)$schedStmt->fetchColumn();

// Flagged transactions for this customer (Suspicious / High Risk)
$flaggedStmt = $pdo->prepare(
    "SELECT t.id, t.reference_no, t.amount, t.created_at, t.fraud_risk_status,
            a.account_number,
            fa.description AS reason, fa.fraud_status AS review_status, fa.reviewed_at
     FROM transactions t
     JOIN accounts a ON a.id = t.account_id
     LEFT JOIN fraud_alerts fa ON fa.transaction_id = t.id
     WHERE t.user_id = ?
       AND (t.fraud_risk_status IN ('medium', 'high') OR fa.fraud_status IN ('flagged', 'under_review'))
     ORDER BY t.created_at DESC, t.id DESC
     LIMIT 8"
);
$flaggedStmt->execute([$user['id']]);
$flaggedTransactions = $flaggedStmt->fetchAll();

$pageTitle  = 'Customer Dashboard';
$layoutMode = 'portal';
$activeNav  = 'dashboard';
require_once __DIR__ . '/../includes/header.php';
?>

<div id="dashboardSectionRoot" data-expense-month="<?= e($selectedExpenseMonth) ?>">
<div id="dashboardApiFeedback" class="d-none" role="status" aria-live="polite"></div>

<div id="dashboardLowBalanceWrapper">
<?php if (!empty($lowBalanceAccounts)): ?>
<div class="alert alert-danger border border-danger border-start border-4 shadow-sm rounded-4 p-4 mb-4" role="alert" id="lowBalanceAlertBanner">
    <div class="d-flex flex-wrap align-items-start justify-content-between gap-3">
        <div class="d-flex align-items-start gap-3">
            <span class="kpi-icon bg-danger text-white mt-1"><i class="bi bi-exclamation-triangle-fill"></i></span>
            <div>
                <h6 class="fw-bold text-danger mb-1">Warning: Your account balance is below 500 BDT.</h6>
                <div class="small text-dark mb-2">Please deposit funds to maintain your minimum recommended balance of <?= e(format_bdt(LOW_BALANCE_THRESHOLD)) ?>.</div>
                <div class="d-flex flex-wrap gap-2">
                    <?php foreach ($lowBalanceAccounts as $lowAcc): ?>
                        <span class="badge bg-white text-danger border border-danger-subtle px-3 py-2">
                            <?= e(ucfirst($lowAcc['account_type'])) ?> (<span class="font-mono"><?= e($lowAcc['account_number']) ?></span>) &mdash;
                            Available Balance: <strong><?= e(format_bdt($lowAcc['balance'])) ?></strong>
                        </span>
                    <?php endforeach; ?>
                </div>
            </div>
        </div>
        <a href="<?= e(base_url('customer/deposit_withdraw.php')) ?>" class="btn btn-danger btn-sm rounded-pill px-3 fw-semibold align-self-center">
            <i class="bi bi-plus-circle me-1"></i> Deposit Now
        </a>
    </div>
</div>
<?php endif; ?>
</div>

<div id="dashboardBudgetGuardWrapper">
<?php if (!empty($budgetGuard['exceeded']) || !empty($budgetGuard['warnings'])): ?>
<div class="alert <?= !empty($budgetGuard['exceeded']) ? 'alert-danger border-danger' : 'alert-warning border-warning' ?> border border-start border-4 shadow-sm rounded-4 p-4 mb-4" role="alert" id="dashboardBudgetGuardAlert">
    <div class="d-flex flex-wrap align-items-start justify-content-between gap-3">
        <div class="d-flex align-items-start gap-3">
            <span class="kpi-icon <?= !empty($budgetGuard['exceeded']) ? 'bg-danger text-white' : 'bg-warning text-dark' ?> mt-1">
                <i class="bi bi-shield-exclamation"></i>
            </span>
            <div>
                <h6 class="fw-bold <?= !empty($budgetGuard['exceeded']) ? 'text-danger' : 'text-dark' ?> mb-1">
                    Monthly Budget Guard Alert (<?= e($budgetGuard['month_label']) ?>)
                </h6>
                <div class="small text-dark mb-2">
                    <?php if (!empty($budgetGuard['exceeded'])): ?>
                        <span class="fw-semibold text-danger">Exceeded budget (100%+):</span>
                        <?php foreach ($budgetGuard['exceeded'] as $idx => $ex): ?>
                            <?= $idx > 0 ? ', ' : '' ?><strong><?= e($ex['category']) ?></strong> (<?= number_format($ex['used_pct'], 1) ?>% &mdash; <?= e(format_bdt($ex['spent'])) ?> / <?= e(format_bdt($ex['budget_limit'])) ?>)
                        <?php endforeach; ?>.
                    <?php endif; ?>
                    <?php if (!empty($budgetGuard['warnings'])): ?>
                        <span class="fw-semibold text-dark">Approaching limit (80%+):</span>
                        <?php foreach ($budgetGuard['warnings'] as $idx => $wn): ?>
                            <?= $idx > 0 ? ', ' : '' ?><strong><?= e($wn['category']) ?></strong> (<?= number_format($wn['used_pct'], 1) ?>% &mdash; <?= e(format_bdt($wn['spent'])) ?> / <?= e(format_bdt($wn['budget_limit'])) ?>)
                        <?php endforeach; ?>.
                    <?php endif; ?>
                </div>
                <div class="small text-muted">
                    Total Monthly Budget: <strong><?= e(format_bdt($budgetGuard['total_budget'])) ?></strong> &bull;
                    Total Monthly Expenses: <strong><?= e(format_bdt($budgetGuard['total_expense'])) ?></strong>
                </div>
            </div>
        </div>
        <a href="<?= e(base_url('customer/budgets.php')) ?>" class="btn <?= !empty($budgetGuard['exceeded']) ? 'btn-danger' : 'btn-warning' ?> btn-sm rounded-pill px-3 fw-semibold align-self-center">
            <i class="bi bi-sliders me-1"></i> Review Budgets
        </a>
    </div>
</div>
<?php endif; ?>
</div>

<!-- Top KPI Cards -->
<div class="row g-3 g-lg-4 mb-4">
    <div class="col-sm-6 col-xl-3">
        <div class="card border-0 shadow-sm rounded-4 p-4 kpi-card kpi-primary text-white h-100">
            <div class="d-flex justify-content-between align-items-start">
                <div>
                    <div class="small text-white-50 fw-medium">Total Portfolio Balance</div>
                    <div class="h3 fw-extrabold mt-1 mb-0" id="dashTotalBalance"><?= e(format_bdt($totalBalance)) ?></div>
                </div>
                <span class="kpi-icon bg-white bg-opacity-20"><i class="bi bi-wallet2"></i></span>
            </div>
            <div class="small text-white-50 mt-3" id="dashAccountsMeta"><?= count($accounts) ?> Account(s) &bull; <?= e(ucfirst($user['approval_status'])) ?></div>
        </div>
    </div>
    <div class="col-sm-6 col-xl-3">
        <div class="card border-0 shadow-sm rounded-4 p-4 h-100">
            <div class="d-flex justify-content-between align-items-start">
                <div>
                    <div class="small text-muted fw-medium">This Month Inflow</div>
                    <div class="h3 fw-bold text-success mt-1 mb-0" id="dashMonthlyInflow"><?= e(format_bdt($monthlyIncome)) ?></div>
                </div>
                <span class="kpi-icon bg-success-subtle text-success"><i class="bi bi-arrow-down-left"></i></span>
            </div>
            <div class="small text-muted mt-3">Deposits &amp; received transfers</div>
        </div>
    </div>
    <div class="col-sm-6 col-xl-3">
        <div class="card border-0 shadow-sm rounded-4 p-4 h-100">
            <div class="d-flex justify-content-between align-items-start">
                <div>
                    <div class="small text-muted fw-medium">This Month Outflow</div>
                    <div class="h3 fw-bold text-danger mt-1 mb-0" id="dashMonthlyOutflow"><?= e(format_bdt($monthlyExpense)) ?></div>
                </div>
                <span class="kpi-icon bg-danger-subtle text-danger"><i class="bi bi-arrow-up-right"></i></span>
            </div>
            <div class="small text-muted mt-3">Transfers, bills &amp; category spend</div>
        </div>
    </div>
    <div class="col-sm-6 col-xl-3">
        <div class="card border-0 shadow-sm rounded-4 p-4 h-100">
            <div class="d-flex justify-content-between align-items-start">
                <div>
                    <div class="small text-muted fw-medium">Active Auto-Transfers</div>
                    <div class="h3 fw-bold text-dark mt-1 mb-0" id="dashActiveScheduledCount"><?= $activeScheduledCount ?></div>
                </div>
                <span class="kpi-icon bg-info-subtle text-info-emphasis"><i class="bi bi-calendar2-check"></i></span>
            </div>
            <div class="small mt-3">
                <a href="<?= e(base_url('customer/scheduled.php')) ?>" class="text-decoration-none fw-semibold">Manage schedules <i class="bi bi-arrow-right"></i></a>
            </div>
        </div>
    </div>
</div>

<!-- Charts Row -->
<div class="row g-4 mb-4">
    <div class="col-lg-6">
        <div class="card border-0 shadow-sm rounded-4 p-4 h-100">
            <div class="d-flex justify-content-between align-items-center mb-3">
                <h5 class="fw-bold mb-0">6-Month Cashflow Overview</h5>
                <a href="<?= e(base_url('customer/analytics.php')) ?>" class="btn btn-sm btn-light border rounded-pill px-3">Full Analytics</a>
            </div>
            <div style="height: 300px;">
                <canvas id="customerCashflowChart"></canvas>
            </div>
        </div>
    </div>
    <div class="col-lg-6">
        <div class="card border-0 shadow-sm rounded-4 p-4 h-100" id="smartExpenseSection">
            <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
                <div>
                    <h5 class="fw-bold mb-0">Smart Expense Breakdown</h5>
                    <div class="small text-muted" id="dashExpenseMonthSubtitle"><?= e($selectedMonthLabel) ?> &bull; Outgoing expenses only</div>
                </div>
                <form method="GET" action="<?= e(base_url('customer/dashboard.php')) ?>#smartExpenseSection" class="d-flex align-items-center gap-2" id="dashboardExpenseMonthForm">
                    <input type="month" name="expense_month" id="dashboardExpenseMonthInput" class="form-control form-control-sm" value="<?= e($selectedExpenseMonth) ?>" onchange="this.form.submit()" aria-label="Select expense month">
                </form>
            </div>

            <!-- Monthly Expense Summary Strip -->
            <div class="row g-2 mb-3">
                <div class="col-4">
                    <div class="p-2 px-3 rounded-3 bg-light border">
                        <div class="text-muted" style="font-size: 0.72rem;">Monthly Total</div>
                        <div class="fw-bold text-danger small" id="dashExpenseTotalAmount"><?= e(format_bdt($monthlyExpenseChartTotal)) ?></div>
                    </div>
                </div>
                <div class="col-4">
                    <div class="p-2 px-3 rounded-3 bg-light border">
                        <div class="text-muted" style="font-size: 0.72rem;">Expense Txns</div>
                        <div class="fw-bold text-dark small" id="dashExpenseTxnCount"><?= $monthlyExpenseTxnCount ?></div>
                    </div>
                </div>
                <div class="col-4">
                    <div class="p-2 px-3 rounded-3 bg-light border">
                        <div class="text-muted" style="font-size: 0.72rem;">Top Category</div>
                        <div class="fw-bold text-primary small" id="dashExpenseTopCategory"><?= e($topExpenseCategory ?? 'None') ?></div>
                    </div>
                </div>
            </div>

            <div id="dashExpenseBodyWrapper">
            <?php if ($monthlyExpenseChartTotal <= 0): ?>
                <div class="d-flex flex-column align-items-center justify-content-center text-muted py-5">
                    <i class="bi bi-pie-chart fs-1 mb-2 opacity-50"></i>
                    <p class="small mb-0 text-center">No outgoing expenses recorded for <?= e($selectedMonthLabel) ?>.<br>Deposits and incoming transfers are excluded.</p>
                </div>
            <?php else: ?>
                <div class="row g-3 align-items-center">
                    <div class="col-sm-6">
                        <div style="height: 230px; position: relative;">
                            <canvas id="customerCategoryChart"></canvas>
                        </div>
                    </div>
                    <div class="col-sm-6">
                        <div class="d-grid gap-2" id="monthlyExpenseSummaryList">
                            <?php
                            $catColors = ['#4f46e5', '#10b981', '#f59e0b', '#ef4444', '#06b6d4'];
                            foreach ($expenseSummaryRows as $idx => $row):
                                $dotColor = $catColors[$idx % count($catColors)];
                            ?>
                                <div class="d-flex justify-content-between align-items-center p-2 rounded-3 bg-light border small">
                                    <div class="d-flex align-items-center gap-2">
                                        <span class="rounded-circle d-inline-block" style="width: 10px; height: 10px; background-color: <?= e($dotColor) ?>;"></span>
                                        <div>
                                            <div class="fw-semibold text-dark lh-1"><?= e($row['category']) ?></div>
                                            <div class="text-muted" style="font-size: 0.7rem;"><?= $row['count'] ?> txn(s)</div>
                                        </div>
                                    </div>
                                    <div class="text-end">
                                        <div class="fw-bold text-dark"><?= e(format_bdt($row['amount'])) ?></div>
                                        <div class="text-primary fw-semibold" style="font-size: 0.72rem;"><?= number_format($row['percent'], 1) ?>%</div>
                                    </div>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    </div>
                </div>
            <?php endif; ?>
            </div>
        </div>
    </div>
</div>

<!-- Accounts & Savings Goals -->
<div class="row g-4 mb-4">
    <div class="col-lg-7">
        <div class="card border-0 shadow-sm rounded-4 p-4 h-100">
            <div class="d-flex justify-content-between align-items-center mb-3">
                <h5 class="fw-bold mb-0">Your Accounts</h5>
                <a href="<?= e(base_url('customer/accounts.php')) ?>" class="small text-decoration-none fw-semibold">Manage all</a>
            </div>
            <div class="row g-3" id="dashboardAccountsGrid">
                <?php foreach ($accounts as $acc): ?>
                    <?php $isAccLow = $acc['status'] !== 'closed' && is_low_balance($acc['balance']); ?>
                    <div class="col-md-6">
                        <div class="p-3 rounded-4 border <?= $isAccLow ? 'border-danger bg-danger-subtle bg-opacity-10' : 'bg-light' ?> h-100 d-flex flex-column justify-content-between">
                            <div class="d-flex justify-content-between align-items-start mb-2">
                                <div>
                                    <span class="badge bg-primary-subtle text-primary text-uppercase"><?= e($acc['account_type']) ?></span>
                                    <?php if ($isAccLow): ?>
                                        <span class="badge bg-danger text-white ms-1">Low Balance</span>
                                    <?php endif; ?>
                                    <div class="font-mono small text-muted mt-1 d-flex align-items-center gap-1">
                                        <span><?= e($acc['account_number']) ?></span>
                                        <button type="button" class="btn btn-link btn-sm p-0 text-muted copy-btn" data-copy="<?= e($acc['account_number']) ?>" title="Copy account number">
                                            <i class="bi bi-copy"></i>
                                        </button>
                                    </div>
                                </div>
                                <?= status_badge($acc['status']) ?>
                            </div>
                            <div class="mt-2">
                                <div class="h4 fw-bold <?= $isAccLow ? 'text-danger' : 'text-dark' ?> mb-0"><?= e(format_bdt($acc['balance'])) ?></div>
                                <div class="text-muted" style="font-size: 0.75rem;"><?= e($acc['interest_rate']) ?>% APY &bull; Limit <?= e(format_bdt($acc['daily_transfer_limit'])) ?>/day</div>
                                <?php if ($isAccLow): ?>
                                    <div class="text-danger fw-semibold mt-1" style="font-size: 0.75rem;">
                                        <i class="bi bi-exclamation-circle me-1"></i>Below 500 BDT minimum
                                    </div>
                                <?php endif; ?>
                            </div>
                        </div>
                    </div>
                <?php endforeach; ?>
            </div>
            <div class="d-flex flex-wrap gap-2 mt-3 pt-3 border-top">
                <a href="<?= e(base_url('customer/transfer.php')) ?>" class="btn btn-primary btn-sm rounded-pill px-3"><i class="bi bi-send me-1"></i> Send Money</a>
                <a href="<?= e(base_url('customer/deposit_withdraw.php')) ?>" class="btn btn-outline-primary btn-sm rounded-pill px-3"><i class="bi bi-plus-circle me-1"></i> Deposit / Pay Bill</a>
                <a href="<?= e(base_url('customer/scheduled.php')) ?>" class="btn btn-outline-secondary btn-sm rounded-pill px-3"><i class="bi bi-calendar2-check me-1"></i> Auto-Transfers</a>
            </div>
        </div>
    </div>

    <div class="col-lg-5">
        <div class="card border-0 shadow-sm rounded-4 p-4 h-100">
            <div class="d-flex justify-content-between align-items-center mb-3">
                <h5 class="fw-bold mb-0">Smart Savings Goals</h5>
                <a href="<?= e(base_url('customer/goals.php')) ?>" class="small text-decoration-none fw-semibold">+ Manage Goals</a>
            </div>
            <div id="dashboardGoalsWrapper">
            <?php if (empty($goals)): ?>
                <div class="text-center text-muted py-4 small">
                    No savings goals yet. <a href="<?= e(base_url('customer/goals.php')) ?>">Create your first goal</a>.
                </div>
            <?php else: ?>
                <div class="d-grid gap-3">
                    <?php foreach ($goals as $g): ?>
                        <?php
                        $gTarget = (float)$g['target_amount'];
                        $gSaved  = (float)$g['current_amount'];
                        $gRemain = max(0.0, round($gTarget - $gSaved, 2));
                        $pct     = $gTarget > 0 ? min(100.0, round(($gSaved / $gTarget) * 100, 1)) : 0.0;
                        $gDone   = ($g['status'] === 'completed' || $gSaved >= $gTarget);
                        ?>
                        <div class="p-3 rounded-3 border <?= $gDone ? 'border-success bg-success-subtle bg-opacity-10' : 'bg-light' ?>">
                            <div class="d-flex justify-content-between align-items-center mb-1">
                                <span class="fw-semibold small text-dark"><?= e($g['goal_name']) ?></span>
                                <span class="small fw-bold <?= $gDone ? 'text-success' : 'text-primary' ?>"><?= number_format($pct, 1) ?>% <?= $gDone ? '• Completed' : '' ?></span>
                            </div>
                            <div class="progress" style="height: 8px;">
                                <div class="progress-bar <?= $gDone ? 'bg-success' : 'bg-primary' ?> rounded-pill" style="width: <?= $pct ?>%"></div>
                            </div>
                            <div class="d-flex justify-content-between text-muted mt-1" style="font-size: 0.74rem;">
                                <span>Saved: <?= e(format_bdt($gSaved)) ?></span>
                                <span>Remaining: <?= e(format_bdt($gRemain)) ?></span>
                                <span>Target: <?= e(format_bdt($gTarget)) ?></span>
                            </div>
                        </div>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
            </div>
        </div>
    </div>
</div>

<!-- Recent Transactions Table -->
<div class="card border-0 shadow-sm rounded-4 p-4 mb-4">
    <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
        <h5 class="fw-bold mb-0">Recent Transactions</h5>
        <a href="<?= e(base_url('customer/transactions.php')) ?>" class="btn btn-sm btn-light border rounded-pill px-3">View Full History</a>
    </div>
    <div class="table-responsive">
        <table class="table table-hover align-middle mb-0">
            <thead class="table-light small text-muted text-uppercase">
                <tr>
                    <th>Reference</th>
                    <th>Type &amp; Details</th>
                    <th>Category</th>
                    <th>Date</th>
                    <th class="text-end">Amount</th>
                    <th>Fraud Status</th>
                    <th>Status</th>
                </tr>
            </thead>
            <tbody class="small" id="dashboardRecentTxnsTbody">
                <?php if (empty($recentTxns)): ?>
                    <tr><td colspan="7" class="text-center text-muted py-4">No transactions recorded yet.</td></tr>
                <?php else: ?>
                    <?php foreach ($recentTxns as $t): ?>
                        <?php $isCredit = in_array($t['transaction_type'], ['deposit', 'received'], true); ?>
                        <tr>
                            <td class="font-mono fw-semibold text-dark"><?= e($t['reference_no']) ?></td>
                            <td>
                                <div class="fw-semibold text-dark"><?= e(format_txn_type($t['transaction_type'])) ?> (<?= e($t['primary_acc']) ?>)</div>
                                <div class="text-muted" style="font-size: 0.78rem;"><?= e($t['description'] ?: '—') ?></div>
                            </td>
                            <td><span class="badge bg-light text-dark border"><?= e($t['category']) ?></span></td>
                            <td class="text-muted"><?= e(date('M d, Y H:i', strtotime($t['created_at']))) ?></td>
                            <td class="text-end fw-bold <?= $isCredit ? 'text-success' : 'text-danger' ?>">
                                <?= $isCredit ? '+' : '-' ?><?= e(format_bdt($t['amount'])) ?>
                            </td>
                            <td><?= fraud_status_badge($t['fraud_risk_status']) ?></td>
                            <td><?= status_badge($t['status']) ?></td>
                        </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
</div>

<!-- Flagged Transactions & Security Alerts -->
<div class="card border-0 shadow-sm rounded-4 p-4" id="flaggedTransactionsSection">
    <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
        <div>
            <h5 class="fw-bold mb-0"><i class="bi bi-shield-exclamation text-warning me-2"></i>Flagged Transactions</h5>
            <div class="small text-muted">Transactions flagged by FinSmart Auto Fraud Monitoring (never automatically blocked or deleted)</div>
        </div>
        <span class="badge bg-warning-subtle text-warning-emphasis border border-warning-subtle rounded-pill px-3">
            <?= count($flaggedTransactions) ?> flagged
        </span>
    </div>
    <?php if (empty($flaggedTransactions)): ?>
        <div class="small text-muted py-3 text-center">No suspicious or high-risk transactions detected on your account.</div>
    <?php else: ?>
        <div class="table-responsive">
            <table class="table table-sm table-hover align-middle mb-0 small">
                <thead class="table-light text-muted text-uppercase">
                    <tr>
                        <th>Transaction ID</th>
                        <th>Account</th>
                        <th class="text-end">Amount</th>
                        <th>Date</th>
                        <th>Reason</th>
                        <th>Risk Level</th>
                        <th>Review</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($flaggedTransactions as $ft): ?>
                        <tr>
                            <td class="font-mono fw-semibold">#<?= (int)$ft['id'] ?> (<?= e($ft['reference_no']) ?>)</td>
                            <td class="font-mono"><?= e($ft['account_number']) ?></td>
                            <td class="text-end fw-bold"><?= e(format_bdt($ft['amount'])) ?></td>
                            <td class="text-muted text-nowrap"><?= e(date('M d, Y H:i', strtotime($ft['created_at']))) ?></td>
                            <td><?= e($ft['reason'] ?: 'Automated risk pattern detected') ?></td>
                            <td><?= fraud_status_badge($ft['fraud_risk_status']) ?></td>
                            <td>
                                <?php if (($ft['review_status'] ?? 'flagged') === 'resolved'): ?>
                                    <span class="badge bg-success-subtle text-success border border-success-subtle rounded-pill">Reviewed</span>
                                <?php else: ?>
                                    <span class="badge bg-warning-subtle text-warning-emphasis border border-warning-subtle rounded-pill">Pending Review</span>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</div>
</div>

<script>
document.addEventListener('DOMContentLoaded', () => {
    const cashflowCtx = document.getElementById('customerCashflowChart');
    if (cashflowCtx && window.Chart) {
        new Chart(cashflowCtx, {
            type: 'bar',
            data: {
                labels: <?= json_encode($monthLabels) ?>,
                datasets: [
                    {
                        label: 'Inflow (BDT)',
                        data: <?= json_encode($incomeSeries) ?>,
                        backgroundColor: 'rgba(16, 185, 129, 0.85)',
                        borderRadius: 6
                    },
                    {
                        label: 'Outflow (BDT)',
                        data: <?= json_encode($expenseSeries) ?>,
                        backgroundColor: 'rgba(79, 70, 229, 0.85)',
                        borderRadius: 6
                    }
                ]
            },
            options: {
                responsive: true,
                maintainAspectRatio: false,
                plugins: { legend: { position: 'top' } },
                scales: { y: { beginAtZero: true } }
            }
        });
    }

    const catCtx = document.getElementById('customerCategoryChart');
    if (catCtx && window.Chart) {
        const expLabels = <?= json_encode($categoryLabels) ?>;
        const expTotals = <?= json_encode($categoryTotals) ?>;
        const expPercents = <?= json_encode($categoryPercents) ?>;

        new Chart(catCtx, {
            type: 'doughnut',
            data: {
                labels: expLabels,
                datasets: [{
                    data: expTotals,
                    backgroundColor: ['#4f46e5', '#10b981', '#f59e0b', '#ef4444', '#06b6d4'],
                    borderWidth: 2,
                    borderColor: '#ffffff'
                }]
            },
            options: {
                responsive: true,
                maintainAspectRatio: false,
                cutout: '64%',
                plugins: {
                    legend: {
                        position: 'bottom',
                        labels: {
                            boxWidth: 10,
                            font: { size: 11 }
                        }
                    },
                    tooltip: {
                        callbacks: {
                            label: (ctx) => {
                                const idx = ctx.dataIndex;
                                const val = Number(ctx.raw || 0).toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
                                const pct = expPercents[idx] ?? 0;
                                return ` ${ctx.label}: ৳${val} BDT (${pct}%)`;
                            }
                        }
                    }
                }
            }
        });
    }
});
</script>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
