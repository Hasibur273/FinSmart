<?php
/**
 * FinSmart - Customer Monthly Budget Guard Page
 */

declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/monthly_budget_module.php';

$user = require_role('customer');
$pdo  = getDB();

$selectedMonth = normalize_budget_month($_GET['month'] ?? date('Y-m'));

handle_monthly_budget_post($pdo, $user, 'customer/budgets.php');

$guard = get_monthly_budget_guard_data($pdo, (int)$user['id'], $selectedMonth);

$pageTitle  = 'Monthly Budget Guard';
$layoutMode = 'portal';
$activeNav  = 'budgets';
require_once __DIR__ . '/../includes/header.php';

render_monthly_budget_guard_section(
    $guard,
    base_url('customer/budgets.php'),
    base_url('customer/budgets.php')
);

require_once __DIR__ . '/../includes/footer.php';
