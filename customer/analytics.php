<?php
/**
 * FinSmart - Smart Financial Analytics, Monthly Budgets, Expense Doughnut & Savings Goals
 * Uses existing monthly_budgets, transactions, savings_goals, and accounts tables.
 */

declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/savings_goals_module.php';
require_once __DIR__ . '/../includes/monthly_budget_module.php';
$user = require_role('customer');
$pdo  = getDB();

$allowedCategories  = BUDGET_CATEGORIES;
$selectedMonth      = normalize_budget_month($_GET['month'] ?? date('Y-m'));
$selectedMonthLabel = date('F Y', strtotime($selectedMonth . '-01'));

handle_savings_goals_post($pdo, $user, 'customer/analytics.php?month=' . urlencode($selectedMonth) . '#goals');
handle_monthly_budget_post($pdo, $user, 'customer/analytics.php');

$acctStmt = $pdo->prepare("SELECT * FROM accounts WHERE user_id = ? AND approval_status = 'approved' AND status = 'active' ORDER BY id ASC");
$acctStmt->execute([$user['id']]);
$accounts = $acctStmt->fetchAll();

$guard               = get_monthly_budget_guard_data($pdo, (int)$user['id'], $selectedMonth);
$budgets             = $guard['rows'];
$spendingByCategory  = $guard['spending_by_category'];
$countByCategory     = $guard['count_by_category'];
$totalMonthlyExpense = $guard['total_expense'];
$expenseLabels       = $allowedCategories;
$expenseAmounts      = array_values($spendingByCategory);
$expensePercents     = array_map(
    static fn(float $amt): float => $totalMonthlyExpense > 0 ? round(($amt / $totalMonthlyExpense) * 100, 1) : 0.0,
    $expenseAmounts
);

$chartCats   = [];
$chartLimits = [];
$chartSpent  = [];
foreach ($budgets as $b) {
    $chartCats[]   = $b['category'];
    $chartLimits[] = (float)$b['budget_limit'];
    $chartSpent[]  = (float)$b['spent'];
}

// Fetch savings goals
$goalsStmt = $pdo->prepare(
    'SELECT g.*, a.account_number, a.account_type
     FROM savings_goals g
     JOIN accounts a ON a.id = g.account_id
     WHERE g.user_id = ?
     ORDER BY g.status ASC, g.created_at DESC'
);
$goalsStmt->execute([$user['id']]);
$goals = $goalsStmt->fetchAll();

$pageTitle  = 'Smart Insights & Goals';
$layoutMode = 'portal';
$activeNav  = 'analytics';
require_once __DIR__ . '/../includes/header.php';
?>

<!-- Smart Expense Doughnut & Monthly Expense Summary -->
<div class="card border-0 shadow-sm rounded-4 p-4 mb-4">
    <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
        <div>
            <h5 class="fw-bold mb-0">Smart Expense Breakdown (<?= e($selectedMonthLabel) ?>)</h5>
            <div class="small text-muted">Live expense grouping across Food, Bills, Education, Shopping, and Others (deposits &amp; incoming transfers excluded)</div>
        </div>
        <form method="GET" class="d-flex align-items-center gap-2">
            <input type="month" name="month" class="form-control form-control-sm" value="<?= e($selectedMonth) ?>" onchange="this.form.submit()">
        </form>
    </div>

    <?php if ($totalMonthlyExpense <= 0): ?>
        <div class="text-center text-muted py-5 small">No outgoing expenses recorded for <?= e($selectedMonthLabel) ?>.</div>
    <?php else: ?>
        <div class="row g-4 align-items-center">
            <div class="col-md-5">
                <div style="height: 270px; position: relative;">
                    <canvas id="analyticsExpenseDoughnut"></canvas>
                </div>
            </div>
            <div class="col-md-7">
                <div class="d-flex justify-content-between align-items-center p-3 rounded-3 bg-light border mb-3">
                    <span class="fw-semibold text-muted small">Total Monthly Expense (<?= e($selectedMonthLabel) ?>)</span>
                    <span class="h5 fw-extrabold text-danger mb-0"><?= e(format_bdt($totalMonthlyExpense)) ?></span>
                </div>
                <div class="table-responsive">
                    <table class="table table-sm align-middle mb-0 small">
                        <thead class="table-light text-muted text-uppercase">
                            <tr>
                                <th>Category</th>
                                <th class="text-center">Transactions</th>
                                <th class="text-end">Amount</th>
                                <th class="text-end">Share</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($allowedCategories as $idx => $cat): ?>
                                <tr>
                                    <td class="fw-semibold"><?= e($cat) ?></td>
                                    <td class="text-center text-muted"><?= $countByCategory[$cat] ?></td>
                                    <td class="text-end fw-bold"><?= e(format_bdt($expenseAmounts[$idx])) ?></td>
                                    <td class="text-end text-primary fw-semibold"><?= number_format($expensePercents[$idx], 1) ?>%</td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    <?php endif; ?>
</div>

<!-- Budget vs Actual Chart -->
<div class="card border-0 shadow-sm rounded-4 p-4 mb-4">
    <div class="d-flex justify-content-between align-items-center mb-3">
        <div>
            <h5 class="fw-bold mb-0"><?= e($selectedMonthLabel) ?>: Budget vs. Actual Spending</h5>
            <div class="small text-muted">Automatically calculated from your completed ledger transfers</div>
        </div>
        <a href="<?= e(base_url('customer/budgets.php?month=' . urlencode($selectedMonth))) ?>" class="btn btn-sm btn-outline-primary rounded-pill px-3">
            <i class="bi bi-shield-check me-1"></i> Dedicated Budget Guard
        </a>
    </div>
    <div id="budgetCompareChartBody">
    <?php if (empty($budgets)): ?>
        <div class="text-center text-muted py-4 small">Add monthly category budgets below to see your live spending vs. budget chart.</div>
    <?php else: ?>
        <div style="height: 290px;">
            <canvas id="budgetCompareChart"></canvas>
        </div>
    <?php endif; ?>
    </div>
</div>

<!-- Monthly Budget Guard Section (Shared Reusable Module) -->
<?php render_monthly_budget_guard_section($guard, base_url('customer/analytics.php?month=' . urlencode($selectedMonth)), base_url('customer/analytics.php')); ?>

<!-- Savings Goals Section (Shared Reusable Module) -->
<?php render_savings_goals_section($goals, $accounts, base_url('customer/analytics.php?month=' . urlencode($selectedMonth) . '#goals')); ?>

<script>
document.addEventListener('DOMContentLoaded', () => {
    const expCtx = document.getElementById('analyticsExpenseDoughnut');
    if (expCtx && window.Chart) {
        const expLabels = <?= json_encode($expenseLabels) ?>;
        const expAmounts = <?= json_encode($expenseAmounts) ?>;
        const expPercents = <?= json_encode($expensePercents) ?>;

        new Chart(expCtx, {
            type: 'doughnut',
            data: {
                labels: expLabels,
                datasets: [{
                    data: expAmounts,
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
                    legend: { position: 'bottom' },
                    tooltip: {
                        callbacks: {
                            label: (ctx) => {
                                const val = Number(ctx.raw || 0).toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
                                const pct = expPercents[ctx.dataIndex] ?? 0;
                                return ` ${ctx.label}: ৳${val} BDT (${pct}%)`;
                            }
                        }
                    }
                }
            }
        });
    }

    const ctx = document.getElementById('budgetCompareChart');
    if (ctx && window.Chart) {
        new Chart(ctx, {
            type: 'bar',
            data: {
                labels: <?= json_encode($chartCats) ?>,
                datasets: [
                    {
                        label: 'Monthly Budget (BDT)',
                        data: <?= json_encode($chartLimits) ?>,
                        backgroundColor: 'rgba(148, 163, 184, 0.5)',
                        borderRadius: 6
                    },
                    {
                        label: 'Actual Spent (BDT)',
                        data: <?= json_encode($chartSpent) ?>,
                        backgroundColor: 'rgba(79, 70, 229, 0.85)',
                        borderRadius: 6
                    }
                ]
            },
            options: {
                responsive: true,
                maintainAspectRatio: false,
                scales: { y: { beginAtZero: true } }
            }
        });
    }
});
</script>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
