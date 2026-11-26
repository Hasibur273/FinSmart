<?php
/**
 * FinSmart - Reusable Responsive Sidebar Navigation (Desktop + Mobile Offcanvas)
 */

declare(strict_types=1);

$role = $authUser['role'] ?? 'customer';

if ($role === 'admin') {
    $navItems = [
        ['id' => 'dashboard',    'label' => 'Overview',         'icon' => 'bi-grid-1x2-fill',     'href' => 'admin/dashboard.php'],
        ['id' => 'users',        'label' => 'Users & KYC',      'icon' => 'bi-people-fill',       'href' => 'admin/users.php'],
        ['id' => 'accounts',     'label' => 'Bank Accounts',    'icon' => 'bi-bank',              'href' => 'admin/accounts.php'],
        ['id' => 'transactions', 'label' => 'Global Ledger',    'icon' => 'bi-arrow-left-right',  'href' => 'admin/transactions.php'],
        ['id' => 'loans',        'label' => 'Loan Underwriting','icon' => 'bi-cash-coin',         'href' => 'admin/loans.php'],
        ['id' => 'support',      'label' => 'Support Tickets',  'icon' => 'bi-life-preserver',    'href' => 'admin/support.php'],
        ['id' => 'reports',      'label' => 'Cron & Audit Logs','icon' => 'bi-cpu-fill',          'href' => 'admin/reports.php'],
    ];
} else {
    $navItems = [
        ['id' => 'dashboard',    'label' => 'Dashboard',          'icon' => 'bi-grid-1x2-fill',     'href' => 'customer/dashboard.php'],
        ['id' => 'accounts',     'label' => 'My Accounts',        'icon' => 'bi-wallet2',           'href' => 'customer/accounts.php'],
        ['id' => 'transfer',     'label' => 'Fund Transfer',      'icon' => 'bi-send-fill',         'href' => 'customer/transfer.php'],
        ['id' => 'deposit',      'label' => 'Deposit & Bills',    'icon' => 'bi-credit-card-2-front','href' => 'customer/deposit_withdraw.php'],
        ['id' => 'transactions', 'label' => 'Transactions',       'icon' => 'bi-receipt',           'href' => 'customer/transactions.php'],
        ['id' => 'analytics',    'label' => 'Smart Insights',     'icon' => 'bi-pie-chart-fill',    'href' => 'customer/analytics.php'],
        ['id' => 'budgets',      'label' => 'Budget Guard',       'icon' => 'bi-sliders',           'href' => 'customer/budgets.php'],
        ['id' => 'goals',        'label' => 'Savings Goals',      'icon' => 'bi-piggy-bank-fill',   'href' => 'customer/goals.php'],
        ['id' => 'scheduled',    'label' => 'Auto-Transfers',     'icon' => 'bi-calendar2-check',   'href' => 'customer/scheduled.php'],
        ['id' => 'loans',        'label' => 'Smart Loans',        'icon' => 'bi-cash-stack',        'href' => 'customer/loans.php'],
        ['id' => 'support',      'label' => 'Support & Alerts',   'icon' => 'bi-headset',           'href' => 'customer/support.php'],
        ['id' => 'profile',      'label' => 'Profile & Security', 'icon' => 'bi-shield-lock-fill',  'href' => 'customer/profile.php'],
    ];
}

$renderSidebarMenu = static function (array $items, string $activeNav, string $role): void {
    ?>
    <div class="sidebar-brand px-3 py-4 d-flex align-items-center gap-2 border-bottom border-white border-opacity-10">
        <img src="<?= e(base_url('assets/images/logo.svg')) ?>" alt="FinSmart" width="34" height="34">
        <div>
            <div class="fw-bold fs-5 text-white lh-1">Fin<span class="text-info">Smart</span></div>
            <div class="text-white-50" style="font-size: 0.7rem;"><?= $role === 'admin' ? 'Admin Portal' : 'Digital Banking' ?></div>
        </div>
    </div>

    <nav class="nav flex-column p-3 gap-1 flex-grow-1">
        <?php foreach ($items as $item): ?>
            <?php $isActive = ($activeNav === $item['id']); ?>
            <a class="sidebar-link nav-link d-flex align-items-center gap-3 px-3 py-2 rounded-3 <?= $isActive ? 'active' : '' ?>"
               href="<?= e(base_url($item['href'])) ?>">
                <i class="bi <?= e($item['icon']) ?>"></i>
                <span><?= e($item['label']) ?></span>
            </a>
        <?php endforeach; ?>
    </nav>

    <div class="p-3 border-top border-white border-opacity-10">
        <a href="<?= e(base_url('index.php')) ?>" class="sidebar-link nav-link d-flex align-items-center gap-3 px-3 py-2 rounded-3 mb-1">
            <i class="bi bi-house"></i>
            <span>Public Home</span>
        </a>
        <a href="<?= e(base_url('logout.php')) ?>" class="sidebar-link nav-link d-flex align-items-center gap-3 px-3 py-2 rounded-3 text-danger-emphasis">
            <i class="bi bi-box-arrow-left"></i>
            <span>Sign Out</span>
        </a>
    </div>
    <?php
};
?>

<!-- Desktop Sidebar -->
<aside class="portal-sidebar d-none d-lg-flex flex-column flex-shrink-0">
    <?php $renderSidebarMenu($navItems, $activeNav, $role); ?>
</aside>

<!-- Mobile Offcanvas Sidebar -->
<div class="offcanvas offcanvas-start portal-sidebar text-white" tabindex="-1" id="mobileSidebar" aria-labelledby="mobileSidebarLabel">
    <div class="offcanvas-header border-bottom border-white border-opacity-10 pb-2">
        <span class="visually-hidden" id="mobileSidebarLabel">FinSmart Navigation</span>
        <button type="button" class="btn-close btn-close-white ms-auto" data-bs-dismiss="offcanvas" aria-label="Close"></button>
    </div>
    <div class="offcanvas-body p-0 d-flex flex-column">
        <?php $renderSidebarMenu($navItems, $activeNav, $role); ?>
    </div>
</div>
