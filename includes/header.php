<?php
/**
 * FinSmart - Reusable HTML Header & Layout Shell Opening
 *
 * Expected optional variables from calling page:
 *   $pageTitle  (string) - Document & header title
 *   $layoutMode (string) - 'portal' | 'public' | 'auth' | 'minimal'
 *   $activeNav  (string) - Active sidebar identifier
 */

declare(strict_types=1);

require_once __DIR__ . '/auth.php';

$pageTitle         = $pageTitle ?? APP_NAME;
$layoutMode        = $layoutMode ?? (is_logged_in() ? 'portal' : 'public');
$activeNav         = $activeNav ?? '';
$showBrandSubtitle = !empty($showBrandSubtitle);
$flash      = get_flash();
$authUser   = current_user();

// Load unread notifications count and recent items for portal layout
$unreadNotifications = [];
$unreadCount = 0;
if ($layoutMode === 'portal' && $authUser) {
    try {
        $pdo = getDB();
        if (finsmart_table_exists($pdo, 'notifications')) {
            $cntStmt = $pdo->prepare('SELECT COUNT(*) FROM notifications WHERE user_id = ? AND is_read = 0');
            $cntStmt->execute([$authUser['id']]);
            $unreadCount = (int)$cntStmt->fetchColumn();

            $notifStmt = $pdo->prepare(
                'SELECT id, title, message, type, is_read, created_at
                 FROM notifications WHERE user_id = ? AND is_read = 0
                 ORDER BY created_at DESC LIMIT 5'
            );
            $notifStmt->execute([$authUser['id']]);
            $unreadNotifications = $notifStmt->fetchAll();
        }
    } catch (Throwable $e) {
        error_log('[FinSmart Header Notifications Warning] ' . $e->getMessage());
        $unreadCount = 0;
        $unreadNotifications = [];
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= e($pageTitle) ?> | <?= e(APP_NAME) ?></title>
    <meta name="description" content="FinSmart - Smart Digital Banking & Wealth Management System">
    <meta name="base-url" content="<?= e(BASE_URL) ?>">

    <!-- Google Fonts -->
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=JetBrains+Mono:wght@500;600&family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap" rel="stylesheet">

    <!-- Bootstrap 5.3 CSS & Bootstrap Icons -->
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css" rel="stylesheet">

    <!-- Chart.js -->
    <script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.3/dist/chart.umd.min.js"></script>

    <!-- Custom Fintech Stylesheet -->
    <link href="<?= e(base_url('assets/css/style.css')) ?>" rel="stylesheet">
</head>
<body class="finsmart-body <?= $layoutMode === 'portal' ? 'portal-body' : '' ?>">

<?php if ($layoutMode === 'public'): ?>
<nav class="navbar navbar-expand-lg navbar-light bg-white border-bottom sticky-top py-3">
    <div class="container">
        <a class="navbar-brand d-flex align-items-center gap-2 text-dark<?= $showBrandSubtitle ? ' me-2' : ' fw-bold fs-4' ?>"<?= $showBrandSubtitle ? ' style="min-width: 0; max-width: calc(100% - 3.5rem);"' : '' ?> href="<?= e(base_url('index.php')) ?>">
            <img src="<?= e(base_url('assets/images/logo.svg')) ?>" alt="FinSmart Logo" width="36" height="36"<?= $showBrandSubtitle ? ' class="flex-shrink-0"' : '' ?>>
            <?php if ($showBrandSubtitle): ?>
                <span class="d-flex flex-column" style="min-width: 0;">
                    <span class="fw-bold fs-4 lh-1">Fin<span class="text-primary">Smart</span></span>
                    <span class="text-muted fw-normal lh-sm mt-1 text-wrap" style="font-size: 0.7rem;">Smart Banking &amp; Financial Analytics Platform</span>
                </span>
            <?php else: ?>
                <span>Fin<span class="text-primary">Smart</span></span>
            <?php endif; ?>
        </a>
        <button class="navbar-toggler border-0 shadow-none" type="button" data-bs-toggle="collapse" data-bs-target="#publicNavbar" aria-controls="publicNavbar" aria-expanded="false" aria-label="Toggle navigation">
            <span class="navbar-toggler-icon"></span>
        </button>
        <div class="collapse navbar-collapse" id="publicNavbar">
            <ul class="navbar-nav mx-auto mb-2 mb-lg-0 gap-lg-3 fw-medium">
                <li class="nav-item"><a class="nav-link" href="<?= e(base_url('index.php#features')) ?>">Features</a></li>
                <li class="nav-item"><a class="nav-link" href="<?= e(base_url('index.php#accounts')) ?>">Accounts</a></li>
                <li class="nav-item"><a class="nav-link" href="<?= e(base_url('index.php#calculator')) ?>">Loan Calculator</a></li>
                <li class="nav-item"><a class="nav-link" href="<?= e(base_url('index.php#security')) ?>">Security</a></li>
            </ul>
            <div class="d-flex align-items-center gap-2">
                <?php if ($authUser): ?>
                    <a href="<?= e(base_url($authUser['role'] === 'admin' ? 'admin/dashboard.php' : 'customer/dashboard.php')) ?>" class="btn btn-primary px-4 rounded-pill fw-semibold">
                        <i class="bi bi-speedometer2 me-1"></i> Dashboard
                    </a>
                    <a href="<?= e(base_url('logout.php')) ?>" class="btn btn-outline-secondary px-3 rounded-pill">Logout</a>
                <?php else: ?>
                    <a href="<?= e(base_url('login.php')) ?>" class="btn btn-outline-primary px-4 rounded-pill fw-semibold">Sign In</a>
                    <a href="<?= e(base_url('register.php')) ?>" class="btn btn-primary px-4 rounded-pill fw-semibold">Open Account</a>
                <?php endif; ?>
            </div>
        </div>
    </div>
</nav>
<?php if ($flash): ?>
    <div class="container pt-3">
        <div class="alert alert-<?= e($flash['type']) ?> alert-dismissible fade show shadow-sm border-0 mb-0" role="alert">
            <div class="d-flex align-items-center gap-2">
                <i class="bi <?= $flash['type'] === 'success' ? 'bi-check-circle-fill' : ($flash['type'] === 'danger' ? 'bi-exclamation-octagon-fill' : 'bi-info-circle-fill') ?>"></i>
                <span><?= e($flash['message']) ?></span>
            </div>
            <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
        </div>
    </div>
<?php endif; ?>
<?php elseif ($layoutMode === 'portal'): ?>
<div class="portal-wrapper d-flex min-vh-100">
    <?php require __DIR__ . '/sidebar.php'; ?>

    <div class="portal-main flex-grow-1 d-flex flex-column min-w-0">
        <!-- Top Portal Navbar -->
        <header class="portal-topbar bg-white border-bottom px-3 px-lg-4 py-3 d-flex align-items-center justify-content-between sticky-top">
            <div class="d-flex align-items-center gap-3">
                <button class="btn btn-light border d-lg-none" type="button" data-bs-toggle="offcanvas" data-bs-target="#mobileSidebar" aria-controls="mobileSidebar" aria-label="Open menu">
                    <i class="bi bi-list fs-5"></i>
                </button>
                <div>
                    <h1 class="h5 mb-0 fw-bold text-dark"><?= e($pageTitle) ?></h1>
                    <div class="small text-muted d-none d-sm-block">
                        <?= $authUser['role'] === 'admin' ? 'FinSmart Operations & Risk Console' : 'Personal Smart Banking Workspace' ?>
                    </div>
                </div>
            </div>

            <div class="d-flex align-items-center gap-2 gap-md-3">
                <?php if ($authUser['role'] === 'customer'): ?>
                <a href="<?= e(base_url('customer/transfer.php')) ?>" class="btn btn-primary btn-sm rounded-pill px-3 d-none d-md-inline-flex align-items-center gap-1 fw-semibold">
                    <i class="bi bi-send-fill"></i> Quick Transfer
                </a>
                <?php endif; ?>

                <!-- Notifications Dropdown -->
                <div class="dropdown">
                    <button id="headerNotificationBellBtn" class="btn btn-light border rounded-circle position-relative p-2 lh-1" type="button" data-bs-toggle="dropdown" aria-expanded="false" aria-label="Notifications">
                        <i class="bi bi-bell fs-6"></i>
                        <span id="headerNotificationBadge" class="position-absolute top-0 start-100 translate-middle badge rounded-pill bg-danger <?= $unreadCount > 0 ? '' : 'd-none' ?>" style="font-size: 0.65rem;">
                            <?= $unreadCount > 9 ? '9+' : $unreadCount ?>
                        </span>
                    </button>
                    <div class="dropdown-menu dropdown-menu-end shadow-lg border-0 p-0 mt-2" style="width: 320px;">
                        <div class="p-3 border-bottom d-flex justify-content-between align-items-center">
                            <span class="fw-bold small">Notifications</span>
                            <span id="headerNotificationUnreadPill" class="badge bg-primary-subtle text-primary rounded-pill"><?= $unreadCount ?> unread</span>
                        </div>
                        <div id="headerNotificationList" class="list-group list-group-flush" style="max-height: 280px; overflow-y: auto;">
                            <?php if (empty($unreadNotifications)): ?>
                                <div class="p-4 text-center text-muted small">No notifications yet.</div>
                            <?php else: ?>
                                <?php foreach ($unreadNotifications as $n): ?>
                                    <div class="list-group-item px-3 py-2 <?= !$n['is_read'] ? 'bg-light' : '' ?>"
                                         data-notification-id="<?= (int)$n['id'] ?>"
                                         data-is-read="<?= (int)$n['is_read'] ?>"
                                         <?= (!$n['is_read'] && ($authUser['role'] ?? '') === 'customer') ? 'role="button" title="Click to mark as read"' : '' ?>>
                                        <div class="d-flex justify-content-between align-items-start gap-2">
                                            <strong class="small text-dark"><?= e($n['title']) ?></strong>
                                            <?php if (!$n['is_read']): ?><span class="badge bg-primary rounded-circle p-1 notif-unread-dot"></span><?php endif; ?>
                                        </div>
                                        <div class="text-muted small mt-1" style="font-size: 0.78rem;"><?= e($n['message']) ?></div>
                                        <div class="text-muted mt-1" style="font-size: 0.7rem;"><?= e(date('M d, H:i', strtotime($n['created_at']))) ?></div>
                                    </div>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </div>
                        <?php if ($authUser['role'] === 'customer'): ?>
                        <div class="p-2 border-top text-center">
                            <a href="<?= e(base_url('customer/support.php#notifications')) ?>" class="small text-decoration-none fw-semibold">View All Notifications</a>
                        </div>
                        <?php endif; ?>
                    </div>
                </div>

                <!-- User Profile Dropdown -->
                <div class="dropdown">
                    <button class="btn btn-light border rounded-pill d-flex align-items-center gap-2 py-1 px-2 pe-3" type="button" data-bs-toggle="dropdown" aria-expanded="false">
                        <span id="headerUserAvatar" class="avatar-circle bg-primary text-white fw-bold"><?= e(user_initials($authUser['full_name'])) ?></span>
                        <span id="headerUserName" class="d-none d-md-inline small fw-semibold text-dark"><?= e($authUser['full_name']) ?></span>
                        <i class="bi bi-chevron-down small text-muted"></i>
                    </button>
                    <ul class="dropdown-menu dropdown-menu-end shadow-lg border-0 mt-2">
                        <li class="px-3 py-2 border-bottom">
                            <div class="fw-bold small"><?= e($authUser['full_name']) ?></div>
                            <div class="text-muted" style="font-size: 0.75rem;"><?= e($authUser['email']) ?></div>
                        </li>
                        <?php if ($authUser['role'] === 'customer'): ?>
                            <li><a class="dropdown-item py-2" href="<?= e(base_url('customer/profile.php')) ?>"><i class="bi bi-person me-2"></i>Profile & Security</a></li>
                            <li><a class="dropdown-item py-2" href="<?= e(base_url('customer/accounts.php')) ?>"><i class="bi bi-wallet2 me-2"></i>My Accounts</a></li>
                        <?php else: ?>
                            <li><a class="dropdown-item py-2" href="<?= e(base_url('admin/reports.php')) ?>"><i class="bi bi-activity me-2"></i>Operations & Logs</a></li>
                        <?php endif; ?>
                        <li><hr class="dropdown-divider"></li>
                        <li><a class="dropdown-item py-2 text-danger" href="<?= e(base_url('logout.php')) ?>"><i class="bi bi-box-arrow-right me-2"></i>Sign Out</a></li>
                    </ul>
                </div>
            </div>
        </header>

        <main class="portal-content p-3 p-lg-4 flex-grow-1">
            <?php if ($flash): ?>
                <div class="alert alert-<?= e($flash['type']) ?> alert-dismissible fade show shadow-sm border-0 mb-4" role="alert">
                    <div class="d-flex align-items-center gap-2">
                        <i class="bi <?= $flash['type'] === 'success' ? 'bi-check-circle-fill' : ($flash['type'] === 'danger' ? 'bi-exclamation-octagon-fill' : 'bi-info-circle-fill') ?>"></i>
                        <span><?= e($flash['message']) ?></span>
                    </div>
                    <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
                </div>
            <?php endif; ?>
<?php else: ?>
    <?php if ($flash): ?>
        <div class="container pt-3">
            <div class="alert alert-<?= e($flash['type']) ?> alert-dismissible fade show shadow-sm border-0" role="alert">
                <?= e($flash['message']) ?>
                <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
            </div>
        </div>
    <?php endif; ?>
<?php endif; ?>
