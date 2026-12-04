<?php
/**
 * FinSmart REST API v1 - Customer Dashboard Summary Endpoint
 *
 * GET /api/v1/dashboard.php
 * Optional query params:
 *   - expense_month: YYYY-MM (default current month)
 */

declare(strict_types=1);

require_once __DIR__ . '/_bootstrap.php';
require_once __DIR__ . '/../../includes/monthly_budget_module.php';

api_run(static function (): never {
    api_require_get();
    $pdo  = api_get_db();
    $user = api_require_customer($pdo);
    $userId = (int)$user['id'];

    $selectedMonth = date('Y-m');
    if (isset($_GET['expense_month']) && trim((string)$_GET['expense_month']) !== '') {
        $rawMonth = trim((string)$_GET['expense_month']);
        if (!preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $rawMonth)) {
            api_error(400, 'INVALID_PARAMETER', "Parameter 'expense_month' must be in YYYY-MM format.");
        }
        $selectedMonth = $rawMonth;
    }

    // 1. Customer accounts & balance summary
    $acctStmt = $pdo->prepare(
        'SELECT id, account_number, account_type, balance, currency, interest_rate,
                daily_transfer_limit, approval_status, status, last_interest_date, created_at
         FROM accounts
         WHERE user_id = ?
         ORDER BY created_at ASC, id ASC'
    );
    $acctStmt->execute([$userId]);
    $accountRows = $acctStmt->fetchAll();

    $accounts           = [];
    $totalBalance       = 0.0;
    $availableBalance   = 0.0;
    $lowBalanceAccounts = [];

    foreach ($accountRows as $row) {
        $acc = api_format_account($row);
        $accounts[] = $acc;
        $totalBalance += $acc['balance'];

        if ($acc['approval_status'] === 'approved' && $acc['status'] === 'active') {
            $availableBalance += $acc['balance'];
        }
        if ($acc['is_low_balance']) {
            $lowBalanceAccounts[] = [
                'id'                => $acc['id'],
                'account_number'    => $acc['account_number'],
                'account_type'      => $acc['account_type'],
                'balance'           => $acc['balance'],
                'formatted_balance' => $acc['formatted_balance'],
            ];
        }
    }

    $totalBalance     = round($totalBalance, 2);
    $availableBalance = round($availableBalance, 2);

    // 2. Current month inflow and outflow (matching customer/dashboard.php)
    $incStmt = $pdo->prepare(
        "SELECT COALESCE(SUM(amount), 0)
         FROM transactions
         WHERE user_id = ? AND status = 'completed'
           AND transaction_type IN ('deposit', 'received')
           AND YEAR(created_at) = YEAR(CURDATE()) AND MONTH(created_at) = MONTH(CURDATE())"
    );
    $incStmt->execute([$userId]);
    $monthlyInflow = round((float)$incStmt->fetchColumn(), 2);

    $expStmt = $pdo->prepare(
        "SELECT COALESCE(SUM(amount), 0)
         FROM transactions
         WHERE user_id = ? AND status = 'completed'
           AND transaction_type = 'transfer'
           AND YEAR(created_at) = YEAR(CURDATE()) AND MONTH(created_at) = MONTH(CURDATE())"
    );
    $expStmt->execute([$userId]);
    $monthlyOutflow = round((float)$expStmt->fetchColumn(), 2);

    // 3. 6-month cashflow trend
    $monthMap = [];
    for ($i = 5; $i >= 0; $i--) {
        $ym = date('Y-m', strtotime("-{$i} months"));
        $monthMap[$ym] = [
            'month'   => $ym,
            'label'   => date('M Y', strtotime($ym . '-01')),
            'income'  => 0.0,
            'expense' => 0.0,
        ];
    }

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
    $trendStmt->execute([$userId]);
    foreach ($trendStmt->fetchAll() as $row) {
        if (isset($monthMap[$row['ym']])) {
            $monthMap[$row['ym']]['income']  = round((float)$row['total_in'], 2);
            $monthMap[$row['ym']]['expense'] = round((float)$row['total_out'], 2);
        }
    }

    // 4. Smart Expense Breakdown & Monthly Budget Guard (reusing existing module)
    $budgetGuard = get_monthly_budget_guard_data($pdo, $userId, $selectedMonth);
    $expenseTotal = round((float)$budgetGuard['total_expense'], 2);
    $expenseCategories = [];
    $topCategory = null;
    $topCategoryAmount = 0.0;

    foreach (BUDGET_CATEGORIES as $catName) {
        $amt = round((float)($budgetGuard['spending_by_category'][$catName] ?? 0.0), 2);
        $cnt = (int)($budgetGuard['count_by_category'][$catName] ?? 0);
        $pct = $expenseTotal > 0 ? round(($amt / $expenseTotal) * 100, 1) : 0.0;

        $expenseCategories[] = [
            'category'         => $catName,
            'amount'           => $amt,
            'formatted_amount' => format_bdt($amt),
            'percent'          => $pct,
            'txn_count'        => $cnt,
        ];

        if ($amt > $topCategoryAmount) {
            $topCategoryAmount = $amt;
            $topCategory       = $catName;
        }
    }

    // 5. Savings goals summary
    $goalsSummaryStmt = $pdo->prepare(
        "SELECT COUNT(*) AS total_goals,
                SUM(CASE WHEN status = 'active' THEN 1 ELSE 0 END) AS active_goals,
                SUM(CASE WHEN status = 'completed' THEN 1 ELSE 0 END) AS completed_goals,
                COALESCE(SUM(CASE WHEN status IN ('active', 'completed') THEN target_amount ELSE 0 END), 0) AS total_target,
                COALESCE(SUM(CASE WHEN status IN ('active', 'completed') THEN current_amount ELSE 0 END), 0) AS total_saved
         FROM savings_goals
         WHERE user_id = ?"
    );
    $goalsSummaryStmt->execute([$userId]);
    $goalsAgg = $goalsSummaryStmt->fetch() ?: [];

    $goalsStmt = $pdo->prepare(
        'SELECT id, account_id, goal_name, target_amount, current_amount, target_date, status
         FROM savings_goals
         WHERE user_id = ?
         ORDER BY status ASC, created_at DESC
         LIMIT 3'
    );
    $goalsStmt->execute([$userId]);
    $recentGoals = array_map(static function (array $g): array {
        $target  = round((float)$g['target_amount'], 2);
        $current = round((float)$g['current_amount'], 2);
        $pct     = $target > 0 ? min(100.0, round(($current / $target) * 100, 1)) : 0.0;

        return [
            'id'               => (int)$g['id'],
            'account_id'       => (int)$g['account_id'],
            'goal_name'        => (string)$g['goal_name'],
            'target_amount'    => $target,
            'current_amount'   => $current,
            'progress_percent' => $pct,
            'target_date'      => $g['target_date'] !== null ? (string)$g['target_date'] : null,
            'status'           => (string)$g['status'],
        ];
    }, $goalsStmt->fetchAll());

    // 6. Active scheduled transfers & unread notifications
    $schedStmt = $pdo->prepare("SELECT COUNT(*) FROM scheduled_transfers WHERE user_id = ? AND status = 'active'");
    $schedStmt->execute([$userId]);
    $activeScheduledCount = (int)$schedStmt->fetchColumn();

    $unreadNotifications = 0;
    if (finsmart_table_exists($pdo, 'notifications')) {
        $notifStmt = $pdo->prepare('SELECT COUNT(*) FROM notifications WHERE user_id = ? AND is_read = 0');
        $notifStmt->execute([$userId]);
        $unreadNotifications = (int)$notifStmt->fetchColumn();
    }

    // 7. Recent transactions
    $recentStmt = $pdo->prepare(
        'SELECT t.id, t.reference_no, t.account_id, t.transaction_type, t.category,
                t.amount, t.balance_after, t.description, t.fraud_risk_status, t.status, t.created_at,
                a.account_number
         FROM transactions t
         JOIN accounts a ON a.id = t.account_id
         WHERE t.user_id = ?
         ORDER BY t.created_at DESC, t.id DESC
         LIMIT 5'
    );
    $recentStmt->execute([$userId]);
    $recentTransactions = array_map(static function (array $t): array {
        $amt      = round((float)$t['amount'], 2);
        $isCredit = in_array($t['transaction_type'], ['deposit', 'received'], true);

        return [
            'id'                 => (int)$t['id'],
            'reference_no'       => (string)$t['reference_no'],
            'account_id'         => (int)$t['account_id'],
            'account_number'     => (string)$t['account_number'],
            'transaction_type'   => (string)$t['transaction_type'],
            'type_label'         => format_txn_type((string)$t['transaction_type']),
            'direction'          => $isCredit ? 'credit' : 'debit',
            'category'           => (string)$t['category'],
            'amount'             => $amt,
            'formatted_amount'   => ($isCredit ? '+' : '-') . format_bdt($amt),
            'balance_after'      => round((float)$t['balance_after'], 2),
            'description'        => $t['description'] !== null ? (string)$t['description'] : null,
            'fraud_risk_status'  => (string)$t['fraud_risk_status'],
            'fraud_status_label' => fraud_status_label((string)$t['fraud_risk_status']),
            'status'             => (string)$t['status'],
            'created_at'         => (string)$t['created_at'],
        ];
    }, $recentStmt->fetchAll());

    api_json_response([
        'success' => true,
        'data'    => [
            'customer' => api_safe_customer_profile($user),
            'balances' => [
                'available_balance'           => $availableBalance,
                'formatted_available_balance' => format_bdt($availableBalance),
                'total_balance'               => $totalBalance,
                'formatted_total_balance'     => format_bdt($totalBalance),
                'accounts_count'              => count($accounts),
                'low_balance_threshold'       => LOW_BALANCE_THRESHOLD,
                'low_balance_accounts'        => $lowBalanceAccounts,
            ],
            'monthly_summary' => [
                'month'                 => date('Y-m'),
                'inflow'                => $monthlyInflow,
                'formatted_inflow'      => format_bdt($monthlyInflow),
                'outflow'               => $monthlyOutflow,
                'formatted_outflow'     => format_bdt($monthlyOutflow),
                'net_cashflow'          => round($monthlyInflow - $monthlyOutflow, 2),
                'formatted_net_cashflow'=> format_bdt($monthlyInflow - $monthlyOutflow),
            ],
            'cashflow_trend' => array_values($monthMap),
            'expense_breakdown' => [
                'month'         => $budgetGuard['month'],
                'month_label'   => $budgetGuard['month_label'],
                'total_expense' => $expenseTotal,
                'top_category'  => $topCategory,
                'categories'    => $expenseCategories,
            ],
            'budget_guard' => [
                'month'           => $budgetGuard['month'],
                'total_budget'    => round((float)$budgetGuard['total_budget'], 2),
                'total_expense'   => round((float)$budgetGuard['total_expense'], 2),
                'total_remaining' => round((float)$budgetGuard['total_remaining'], 2),
                'warnings_count'  => count($budgetGuard['warnings']),
                'exceeded_count'  => count($budgetGuard['exceeded']),
            ],
            'savings_goals' => [
                'total_goals'     => (int)($goalsAgg['total_goals'] ?? 0),
                'active_goals'    => (int)($goalsAgg['active_goals'] ?? 0),
                'completed_goals' => (int)($goalsAgg['completed_goals'] ?? 0),
                'total_target'    => round((float)($goalsAgg['total_target'] ?? 0), 2),
                'total_saved'     => round((float)($goalsAgg['total_saved'] ?? 0), 2),
                'recent_goals'    => $recentGoals,
            ],
            'active_scheduled_transfers' => $activeScheduledCount,
            'unread_notifications'       => $unreadNotifications,
            'accounts'                   => $accounts,
            'recent_transactions'        => $recentTransactions,
        ],
    ], 200);
});
