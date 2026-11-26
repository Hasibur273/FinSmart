<?php
/**
 * FinSmart - Customer Savings Goals Page
 */

declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/savings_goals_module.php';

$user = require_role('customer');
$pdo  = getDB();

handle_savings_goals_post($pdo, $user, 'customer/goals.php');

$acctStmt = $pdo->prepare(
    "SELECT * FROM accounts
     WHERE user_id = ? AND approval_status = 'approved' AND status = 'active'
     ORDER BY id ASC"
);
$acctStmt->execute([$user['id']]);
$accounts = $acctStmt->fetchAll();

$goalsStmt = $pdo->prepare(
    "SELECT g.*, a.account_number, a.account_type
     FROM savings_goals g
     JOIN accounts a ON a.id = g.account_id
     WHERE g.user_id = ?
     ORDER BY FIELD(g.status, 'active', 'paused', 'completed', 'cancelled'), g.created_at DESC, g.id DESC"
);
$goalsStmt->execute([$user['id']]);
$goals = $goalsStmt->fetchAll();

$pageTitle  = 'Savings Goals';
$layoutMode = 'portal';
$activeNav  = 'goals';
require_once __DIR__ . '/../includes/header.php';

render_savings_goals_section($goals, $accounts, base_url('customer/goals.php'));

require_once __DIR__ . '/../includes/footer.php';
