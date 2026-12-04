<?php
/**
 * FinSmart - Reusable Monthly Budget Guard Module
 * Uses existing monthly_budgets and transactions tables (Food, Bills, Education, Shopping, Others).
 */

declare(strict_types=1);

const BUDGET_CATEGORIES = ['Food', 'Bills', 'Education', 'Shopping', 'Others'];

/**
 * Validate and normalize a YYYY-MM month string.
 */
function normalize_budget_month(?string $month): string
{
    $clean = trim((string)$month);
    return preg_match('/^\d{4}-\d{2}$/', $clean) ? $clean : date('Y-m');
}

/**
 * Process POST actions for Monthly Budget Guard (save/create, edit, delete).
 */
function handle_monthly_budget_post(PDO $pdo, array $user, string $baseRedirectPath): void
{
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        return;
    }

    $action = (string)($_POST['action'] ?? '');
    if (!in_array($action, ['save_budget', 'edit_budget', 'delete_budget'], true)) {
        return;
    }

    require_csrf();
    $selectedMonth = normalize_budget_month($_POST['budget_month'] ?? ($_GET['month'] ?? date('Y-m')));
    $sep           = str_contains($baseRedirectPath, '?') ? '&' : '?';
    $redirectUrl   = $baseRedirectPath . $sep . 'month=' . urlencode($selectedMonth) . '#budget-guard';

    if ($action === 'save_budget' || $action === 'edit_budget') {
        $rawCategory = trim((string)($_POST['category'] ?? 'Others'));
        $category    = in_array($rawCategory, BUDGET_CATEGORIES, true) ? $rawCategory : 'Others';
        $limit       = round((float)($_POST['budget_limit'] ?? 0), 2);
        $budgetId    = (int)($_POST['budget_id'] ?? 0);

        if ($limit <= 0 || $limit > 100000000) {
            set_flash('danger', 'Please provide a positive monthly budget limit in BDT.');
            redirect($redirectUrl);
        }

        if ($action === 'edit_budget' && $budgetId > 0) {
            $ownCheck = $pdo->prepare('SELECT id, category, budget_month FROM monthly_budgets WHERE id = ? AND user_id = ? LIMIT 1');
            $ownCheck->execute([$budgetId, $user['id']]);
            $existing = $ownCheck->fetch();
            if (!$existing) {
                set_flash('danger', 'Budget rule not found or unauthorized.');
                redirect($redirectUrl);
            }

            $upd = $pdo->prepare(
                'UPDATE monthly_budgets SET budget_limit = ? WHERE id = ? AND user_id = ?'
            );
            $upd->execute([$limit, $budgetId, $user['id']]);
            log_audit($pdo, (int)$user['id'], 'BUDGET_UPDATED', "Updated {$existing['category']} ({$existing['budget_month']}) budget to " . format_bdt($limit));
            set_flash('success', "Updated {$existing['category']} budget ({$existing['budget_month']}) to " . format_bdt($limit) . '.');
        } else {
            $stmt = $pdo->prepare(
                'INSERT INTO monthly_budgets (user_id, category, budget_month, budget_limit)
                 VALUES (?, ?, ?, ?)
                 ON DUPLICATE KEY UPDATE budget_limit = VALUES(budget_limit)'
            );
            $stmt->execute([$user['id'], $category, $selectedMonth, $limit]);
            log_audit($pdo, (int)$user['id'], 'BUDGET_SAVED', "Set {$category} ({$selectedMonth}) budget to " . format_bdt($limit));
            set_flash('success', "Monthly budget for {$category} ({$selectedMonth}) saved as " . format_bdt($limit) . '.');
        }

        redirect($redirectUrl);
    } elseif ($action === 'delete_budget') {
        $budgetId = (int)($_POST['budget_id'] ?? 0);
        $del = $pdo->prepare('DELETE FROM monthly_budgets WHERE id = ? AND user_id = ?');
        $del->execute([$budgetId, $user['id']]);
        if ($del->rowCount() > 0) {
            set_flash('info', 'Monthly budget rule removed.');
        } else {
            set_flash('warning', 'Budget rule not found.');
        }
        redirect($redirectUrl);
    }
}

/**
 * Compute Monthly Budget Guard metrics from live transactions and monthly_budgets.
 *
 * @return array{
 *   month:string,
 *   month_label:string,
 *   spending_by_category:array<string,float>,
 *   count_by_category:array<string,int>,
 *   total_budget:float,
 *   total_expense:float,
 *   total_remaining:float,
 *   rows:array<int,array<string,mixed>>,
 *   warnings:array<int,array<string,mixed>>,
 *   exceeded:array<int,array<string,mixed>>
 * }
 */
function get_monthly_budget_guard_data(PDO $pdo, int $userId, string $selectedMonth): array
{
    $spendingByCategory = array_fill_keys(BUDGET_CATEGORIES, 0.0);
    $countByCategory    = array_fill_keys(BUDGET_CATEGORIES, 0);

    // Fetch actual outgoing expenses for selected month (exclude deposits & incoming 'received' transfers)
    $spStmt = $pdo->prepare(
        "SELECT category, COALESCE(SUM(amount), 0) AS spent, COUNT(*) AS txn_count
         FROM transactions
         WHERE user_id = ?
           AND status = 'completed'
           AND transaction_type = 'transfer'
           AND transaction_type NOT IN ('deposit', 'received')
           AND DATE_FORMAT(created_at, '%Y-%m') = ?
         GROUP BY category"
    );
    $spStmt->execute([$userId, $selectedMonth]);
    foreach ($spStmt->fetchAll() as $row) {
        $cat = (string)$row['category'];
        if (array_key_exists($cat, $spendingByCategory)) {
            $spendingByCategory[$cat] = round((float)$row['spent'], 2);
            $countByCategory[$cat]    = (int)$row['txn_count'];
        }
    }

    $bStmt = $pdo->prepare(
        'SELECT * FROM monthly_budgets
         WHERE user_id = ? AND budget_month = ?
         ORDER BY FIELD(category, "Food", "Bills", "Education", "Shopping", "Others")'
    );
    $bStmt->execute([$userId, $selectedMonth]);
    $rawBudgets = $bStmt->fetchAll();

    $rows        = [];
    $warnings    = [];
    $exceeded    = [];
    $totalBudget = 0.0;

    $syncSpentStmt = $pdo->prepare('UPDATE monthly_budgets SET spent_amount = ? WHERE id = ? AND user_id = ?');

    foreach ($rawBudgets as $b) {
        $cat       = (string)$b['category'];
        $limit     = round((float)$b['budget_limit'], 2);
        $spent     = round($spendingByCategory[$cat] ?? 0.0, 2);
        $threshold = (float)($b['alert_threshold_pct'] ?? 80.0);
        $usedPct   = $limit > 0 ? round(($spent / $limit) * 100, 1) : 0.0;
        $barWidth  = min(100.0, $usedPct);
        $remaining = max(0.0, round($limit - $spent, 2));
        $overBy    = max(0.0, round($spent - $limit, 2));

        // Keep monthly_budgets.spent_amount aligned with live transactions
        if (round((float)$b['spent_amount'], 2) !== $spent) {
            $syncSpentStmt->execute([$spent, (int)$b['id'], $userId]);
        }

        if ($usedPct >= 100.0) {
            $guardState = 'exceeded';
        } elseif ($usedPct >= $threshold) {
            $guardState = 'warning';
        } else {
            $guardState = 'normal';
        }

        $item = [
            'id'           => (int)$b['id'],
            'category'     => $cat,
            'budget_month' => (string)$b['budget_month'],
            'budget_limit' => $limit,
            'spent'        => $spent,
            'remaining'    => $remaining,
            'over_by'      => $overBy,
            'used_pct'     => $usedPct,
            'bar_width'    => $barWidth,
            'threshold'    => $threshold,
            'guard_state'  => $guardState,
            'txn_count'    => $countByCategory[$cat] ?? 0,
        ];

        $rows[] = $item;
        $totalBudget += $limit;

        if ($guardState === 'exceeded') {
            $exceeded[] = $item;
        } elseif ($guardState === 'warning') {
            $warnings[] = $item;
        }
    }

    $totalBudget    = round($totalBudget, 2);
    $totalExpense   = round(array_sum($spendingByCategory), 2);
    $totalRemaining = max(0.0, round($totalBudget - $totalExpense, 2));

    return [
        'month'                => $selectedMonth,
        'month_label'          => date('F Y', strtotime($selectedMonth . '-01')),
        'spending_by_category' => $spendingByCategory,
        'count_by_category'    => $countByCategory,
        'total_budget'         => $totalBudget,
        'total_expense'        => $totalExpense,
        'total_remaining'      => $totalRemaining,
        'rows'                 => $rows,
        'warnings'             => $warnings,
        'exceeded'             => $exceeded,
    ];
}

/**
 * Render the complete Monthly Budget Guard UI section (alerts, KPI totals, category progress bars, edit modal).
 */
function render_monthly_budget_guard_section(array $guard, string $formActionUrl, string $monthSelectActionUrl): void
{
    $selectedMonth = $guard['month'];
    $monthLabel    = $guard['month_label'];
    ?>
    <section id="budget-guard"
             class="mb-4"
             data-selected-month="<?= e($selectedMonth) ?>"
             data-form-action="<?= e($formActionUrl) ?>"
             data-month-action="<?= e($monthSelectActionUrl) ?>">
        <div id="budgetApiFeedback" class="d-none" role="status" aria-live="polite"></div>

        <!-- Budget Exceeded (100%+) & Warning (80%+) Alerts -->
        <div id="budgetGuardAlertsContainer">
        <?php if (!empty($guard['exceeded'])): ?>
            <div class="alert alert-danger border border-danger border-start border-4 shadow-sm rounded-4 p-4 mb-3" role="alert" id="budgetExceededAlert">
                <div class="d-flex align-items-start gap-3">
                    <span class="kpi-icon bg-danger text-white mt-1"><i class="bi bi-exclamation-octagon-fill"></i></span>
                    <div>
                        <h6 class="fw-bold text-danger mb-1">Budget Exceeded Alert (100%+) &mdash; <?= e($monthLabel) ?></h6>
                        <div class="small text-dark mb-2">You have reached or exceeded your monthly budget limit in the following category(ies):</div>
                        <div class="d-flex flex-wrap gap-2">
                            <?php foreach ($guard['exceeded'] as $ex): ?>
                                <span class="badge bg-white text-danger border border-danger-subtle px-3 py-2">
                                    <strong><?= e($ex['category']) ?></strong>: <?= e(format_bdt($ex['spent'])) ?> / <?= e(format_bdt($ex['budget_limit'])) ?>
                                    (<?= number_format($ex['used_pct'], 1) ?>% used)
                                </span>
                            <?php endforeach; ?>
                        </div>
                    </div>
                </div>
            </div>
        <?php endif; ?>

        <?php if (!empty($guard['warnings'])): ?>
            <div class="alert alert-warning border border-warning border-start border-4 shadow-sm rounded-4 p-4 mb-3" role="alert" id="budgetWarningAlert">
                <div class="d-flex align-items-start gap-3">
                    <span class="kpi-icon bg-warning text-dark mt-1"><i class="bi bi-exclamation-triangle-fill"></i></span>
                    <div>
                        <h6 class="fw-bold text-warning-emphasis mb-1">Budget Warning (80%+ Used) &mdash; <?= e($monthLabel) ?></h6>
                        <div class="small text-dark mb-2">Spending has reached at least 80% of your monthly budget:</div>
                        <div class="d-flex flex-wrap gap-2">
                            <?php foreach ($guard['warnings'] as $wn): ?>
                                <span class="badge bg-white text-warning-emphasis border border-warning-subtle px-3 py-2">
                                    <strong><?= e($wn['category']) ?></strong>: <?= e(format_bdt($wn['spent'])) ?> / <?= e(format_bdt($wn['budget_limit'])) ?>
                                    (<?= number_format($wn['used_pct'], 1) ?>% used &bull; Remaining: <?= e(format_bdt($wn['remaining'])) ?>)
                                </span>
                            <?php endforeach; ?>
                        </div>
                    </div>
                </div>
            </div>
        <?php endif; ?>
        </div>

        <!-- Total Monthly Budget & Total Monthly Expenses KPIs -->
        <div class="row g-3 mb-4">
            <div class="col-6 col-md-3">
                <div class="card border-0 shadow-sm rounded-4 p-3 h-100">
                    <div class="small text-muted">Total Monthly Budget</div>
                    <div class="h4 fw-bold text-primary mb-0" id="budgetTotalAmount"><?= e(format_bdt($guard['total_budget'])) ?></div>
                    <div class="text-muted" id="budgetTotalMonthLabel" style="font-size: 0.72rem;"><?= e($monthLabel) ?></div>
                </div>
            </div>
            <div class="col-6 col-md-3">
                <div class="card border-0 shadow-sm rounded-4 p-3 h-100">
                    <div class="small text-muted">Total Monthly Expenses</div>
                    <div class="h4 fw-bold text-danger mb-0" id="budgetTotalExpense"><?= e(format_bdt($guard['total_expense'])) ?></div>
                    <div class="text-muted" style="font-size: 0.72rem;">Deposits &amp; inflows excluded</div>
                </div>
            </div>
            <div class="col-6 col-md-3">
                <div class="card border-0 shadow-sm rounded-4 p-3 h-100">
                    <div class="small text-muted">Remaining Total Budget</div>
                    <div class="h4 fw-bold text-success mb-0" id="budgetTotalRemaining"><?= e(format_bdt($guard['total_remaining'])) ?></div>
                    <div class="text-muted" style="font-size: 0.72rem;">Across budgeted categories</div>
                </div>
            </div>
            <div class="col-6 col-md-3">
                <div class="card border-0 shadow-sm rounded-4 p-3 h-100">
                    <div class="small text-muted">Budget Guard Alerts</div>
                    <div class="h4 fw-bold <?= !empty($guard['exceeded']) ? 'text-danger' : (!empty($guard['warnings']) ? 'text-warning-emphasis' : 'text-success') ?> mb-0" id="budgetAlertTotalCount">
                        <?= count($guard['warnings']) + count($guard['exceeded']) ?>
                    </div>
                    <div class="text-muted" id="budgetAlertBreakdown" style="font-size: 0.72rem;"><?= count($guard['exceeded']) ?> exceeded &bull; <?= count($guard['warnings']) ?> warning</div>
                </div>
            </div>
        </div>

        <div class="row g-4">
            <!-- Category Progress Bars -->
            <div class="col-lg-8">
                <div class="card border-0 shadow-sm rounded-4 p-4 h-100">
                    <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
                        <div>
                            <h5 class="fw-bold mb-0" id="budgetGuardHeading">Monthly Budget Guard &mdash; <?= e($monthLabel) ?></h5>
                            <div class="small text-muted">Tracks Food, Bills, Education, Shopping &amp; Others against live MySQL expenses</div>
                        </div>
                        <form method="GET" action="<?= e($monthSelectActionUrl) ?>" class="d-flex align-items-center gap-2" id="budgetMonthFilterForm">
                            <input type="month" name="month" id="budgetMonthFilterInput" class="form-control form-control-sm" value="<?= e($selectedMonth) ?>" onchange="this.form.submit()" aria-label="Select budget month">
                        </form>
                    </div>

                    <div id="budgetRowsWrapper">
                    <?php if (empty($guard['rows'])): ?>
                        <div class="text-center text-muted py-5 small" id="budgetEmptyState">
                            <i class="bi bi-sliders fs-1 opacity-50 d-block mb-2"></i>
                            No monthly budgets configured for <?= e($monthLabel) ?> yet. Use the form on the right to set category limits.
                        </div>
                    <?php else: ?>
                        <div class="d-grid gap-3" id="budgetRowsGrid">
                            <?php foreach ($guard['rows'] as $row): ?>
                                <?php
                                if ($row['guard_state'] === 'exceeded') {
                                    $borderCls = 'border-danger bg-danger-subtle bg-opacity-10';
                                    $barCls    = 'bg-danger';
                                    $badgeHtml = '<span class="badge bg-danger text-white rounded-pill">Exceeded (100%+)</span>';
                                } elseif ($row['guard_state'] === 'warning') {
                                    $borderCls = 'border-warning bg-warning-subtle bg-opacity-10';
                                    $barCls    = 'bg-warning text-dark';
                                    $badgeHtml = '<span class="badge bg-warning text-dark rounded-pill">Warning (80%+)</span>';
                                } else {
                                    $borderCls = 'bg-light';
                                    $barCls    = 'bg-success';
                                    $badgeHtml = '<span class="badge bg-success-subtle text-success border border-success-subtle rounded-pill">On Track</span>';
                                }
                                ?>
                                <div class="p-3 rounded-4 border <?= $borderCls ?>" data-budget-row-id="<?= $row['id'] ?>">
                                    <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-2">
                                        <div class="d-flex align-items-center gap-2">
                                            <strong class="text-dark"><?= e($row['category']) ?></strong>
                                            <?= $badgeHtml ?>
                                            <span class="small text-muted">(<?= $row['txn_count'] ?> txn)</span>
                                        </div>
                                        <div class="d-flex align-items-center gap-3 small">
                                            <span class="fw-bold <?= $row['guard_state'] === 'exceeded' ? 'text-danger' : 'text-dark' ?>">
                                                <?= number_format($row['used_pct'], 1) ?>% used
                                            </span>
                                            <button type="button"
                                                    class="btn btn-link btn-sm p-0 text-primary text-decoration-none btn-edit-budget"
                                                    data-budget-id="<?= $row['id'] ?>"
                                                    data-category="<?= e($row['category']) ?>"
                                                    data-month="<?= e($row['budget_month']) ?>"
                                                    data-limit="<?= e(number_format($row['budget_limit'], 2, '.', '')) ?>">
                                                <i class="bi bi-pencil-square me-1"></i>Edit
                                            </button>
                                            <form method="POST" action="<?= e($formActionUrl) ?>" class="m-0 budget-delete-form" data-budget-id="<?= $row['id'] ?>" data-category="<?= e($row['category']) ?>" data-month="<?= e($selectedMonth) ?>">
                                                <?= csrf_field() ?>
                                                <input type="hidden" name="action" value="delete_budget">
                                                <input type="hidden" name="budget_id" value="<?= $row['id'] ?>">
                                                <input type="hidden" name="budget_month" value="<?= e($selectedMonth) ?>">
                                                <button type="submit" class="btn btn-link btn-sm p-0 text-danger text-decoration-none" title="Delete budget">
                                                    <i class="bi bi-trash"></i>
                                                </button>
                                            </form>
                                        </div>
                                    </div>

                                    <div class="progress mb-2" style="height: 11px;">
                                        <div class="progress-bar <?= $barCls ?> rounded-pill"
                                             role="progressbar"
                                             style="width: <?= $row['bar_width'] ?>%"
                                             aria-valuenow="<?= $row['bar_width'] ?>"
                                             aria-valuemin="0"
                                             aria-valuemax="100"></div>
                                    </div>

                                    <div class="d-flex flex-wrap justify-content-between small">
                                        <span>Spent: <strong><?= e(format_bdt($row['spent'])) ?></strong> of <strong><?= e(format_bdt($row['budget_limit'])) ?></strong></span>
                                        <?php if ($row['guard_state'] === 'exceeded'): ?>
                                            <span class="text-danger fw-bold">Exceeded by <?= e(format_bdt($row['over_by'])) ?> (Remaining: <?= e(format_bdt(0)) ?>)</span>
                                        <?php else: ?>
                                            <span class="<?= $row['guard_state'] === 'warning' ? 'text-warning-emphasis fw-bold' : 'text-success fw-semibold' ?>">
                                                Remaining: <?= e(format_bdt($row['remaining'])) ?>
                                            </span>
                                        <?php endif; ?>
                                    </div>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    <?php endif; ?>
                    </div>
                </div>
            </div>

            <!-- Set / Update Monthly Category Budget Form -->
            <div class="col-lg-4">
                <div class="card border-0 shadow-sm rounded-4 p-4 h-100">
                    <h5 class="fw-bold mb-1">Set Monthly Budget</h5>
                    <p class="text-muted small mb-3">Configure limits for Food, Bills, Education, Shopping, or Others.</p>
                    <form method="POST" action="<?= e($formActionUrl) ?>" id="saveBudgetForm">
                        <?= csrf_field() ?>
                        <input type="hidden" name="action" value="save_budget">
                        <div class="mb-3">
                            <label for="budget_month_input" class="form-label small fw-semibold">Month</label>
                            <input type="month" class="form-control" id="budget_month_input" name="budget_month" value="<?= e($selectedMonth) ?>" required>
                        </div>
                        <div class="mb-3">
                            <label for="budget_category_select" class="form-label small fw-semibold">Category</label>
                            <select class="form-select" id="budget_category_select" name="category" required>
                                <?php foreach (BUDGET_CATEGORIES as $cat): ?>
                                    <option value="<?= e($cat) ?>"><?= e($cat) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="mb-4">
                            <label for="budget_limit_input" class="form-label small fw-semibold">Monthly Limit (BDT)</label>
                            <div class="input-group">
                                <span class="input-group-text bg-light fw-semibold">BDT &#2547;</span>
                                <input type="number" class="form-control" id="budget_limit_input" name="budget_limit" min="1" max="100000000" step="0.01" placeholder="500.00" required>
                            </div>
                        </div>
                        <button type="submit" class="btn btn-primary w-100 rounded-pill fw-semibold">
                            <i class="bi bi-shield-check me-1"></i> Save Budget Limit
                        </button>
                    </form>
                </div>
            </div>
        </div>
    </section>

    <!-- Edit Budget Modal -->
    <div class="modal fade" id="editBudgetModal" tabindex="-1" aria-labelledby="editBudgetModalLabel" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered">
            <form method="POST" action="<?= e($formActionUrl) ?>" id="editBudgetForm" class="modal-content border-0 shadow-lg rounded-4">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="edit_budget">
                <input type="hidden" name="budget_id" id="editBudgetId">
                <input type="hidden" name="budget_month" id="editBudgetMonth">
                <input type="hidden" name="category" id="editBudgetCategoryHidden">
                <div class="modal-header border-bottom">
                    <h5 class="modal-title fw-bold" id="editBudgetModalLabel">Edit Monthly Budget</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body">
                    <div id="editBudgetApiFeedback" class="d-none" role="alert" aria-live="polite"></div>
                    <div class="mb-3">
                        <label class="form-label small fw-semibold">Category &amp; Month</label>
                        <input type="text" class="form-control bg-light" id="editBudgetLabel" readonly>
                    </div>
                    <div class="mb-0">
                        <label for="editBudgetLimit" class="form-label small fw-semibold">Monthly Budget Limit (BDT)</label>
                        <input type="number" class="form-control" name="budget_limit" id="editBudgetLimit" min="1" max="100000000" step="0.01" required>
                    </div>
                </div>
                <div class="modal-footer border-top">
                    <button type="button" class="btn btn-light border rounded-pill px-3" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" class="btn btn-primary rounded-pill px-4 fw-semibold">Update Budget</button>
                </div>
            </form>
        </div>
    </div>

    <script>
    document.addEventListener('DOMContentLoaded', () => {
        const modalEl = document.getElementById('editBudgetModal');
        if (!modalEl || !window.bootstrap) return;
        const modal = new bootstrap.Modal(modalEl);

        document.querySelectorAll('.btn-edit-budget').forEach((btn) => {
            btn.addEventListener('click', () => {
                const cat = btn.getAttribute('data-category') || '';
                const mon = btn.getAttribute('data-month') || '';
                document.getElementById('editBudgetId').value = btn.getAttribute('data-budget-id') || '';
                document.getElementById('editBudgetMonth').value = mon;
                document.getElementById('editBudgetCategoryHidden').value = cat;
                document.getElementById('editBudgetLabel').value = cat + ' (' + mon + ')';
                document.getElementById('editBudgetLimit').value = btn.getAttribute('data-limit') || '';
                modal.show();
            });
        });
    });
    </script>
    <?php
}
