<?php
/**
 * FinSmart - Role-Based Login Page (Admin & Approved Customers)
 */

declare(strict_types=1);

require_once __DIR__ . '/includes/auth.php';

redirect_if_authenticated();

$errorType  = 'danger';
$error      = '';
$emailValue = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_csrf();

    $emailValue = strtolower(trim((string)($_POST['email'] ?? '')));
    $password   = (string)($_POST['password'] ?? '');

    if ($emailValue === '' || !filter_var($emailValue, FILTER_VALIDATE_EMAIL)) {
        $error = 'Please enter a valid email address.';
    } elseif ($password === '') {
        $error = 'Please enter your password.';
    } else {
        $pdo = getDB();
        finsmart_require_healthy_schema($pdo, ['users']);
        $stmt = $pdo->prepare(
            'SELECT id, full_name, email, phone, password_hash, role, approval_status, account_status, address, date_of_birth, national_id, last_login_at
             FROM users WHERE email = ? LIMIT 1'
        );
        $stmt->execute([$emailValue]);
        $user = $stmt->fetch();

        if (!$user || !password_verify($password, $user['password_hash'])) {
            $error = 'Invalid email address or password.';
            log_audit($pdo, $user['id'] ?? null, 'LOGIN_FAILED', 'Failed login attempt for email: ' . $emailValue);
        } elseif ($user['approval_status'] === 'pending') {
            $errorType = 'warning';
            $error = 'Your account is currently pending administrator approval. Please wait until an administrator approves your registration.';
            log_audit($pdo, (int)$user['id'], 'LOGIN_BLOCKED_PENDING', 'Login blocked for pending account');
        } elseif ($user['approval_status'] === 'rejected') {
            $errorType = 'danger';
            $error = 'Your account registration was rejected by the administrator. Please contact FinSmart support for details.';
            log_audit($pdo, (int)$user['id'], 'LOGIN_BLOCKED_REJECTED', 'Login blocked for rejected account');
        } elseif ($user['account_status'] !== 'active') {
            $errorType = 'danger';
            $error = 'Your account is currently suspended. Please contact FinSmart support.';
            log_audit($pdo, (int)$user['id'], 'LOGIN_BLOCKED_SUSPENDED', 'Login blocked for suspended account');
        } else {
            session_regenerate_id(true);
            unset($user['password_hash']);

            $upd = $pdo->prepare('UPDATE users SET last_login_at = NOW() WHERE id = ?');
            $upd->execute([$user['id']]);
            $user['last_login_at'] = date('Y-m-d H:i:s');

            $_SESSION['user'] = $user;
            log_audit($pdo, (int)$user['id'], 'LOGIN_SUCCESS', 'Authenticated as ' . $user['role']);
            set_flash('success', 'Welcome back, ' . $user['full_name'] . '!');

            redirect($user['role'] === 'admin' ? 'admin/dashboard.php' : 'customer/dashboard.php');
        }
    }
}

$pageTitle         = 'Sign In';
$layoutMode        = 'public';
$showBrandSubtitle = true;
require_once __DIR__ . '/includes/header.php';
?>

<section class="py-5">
    <div class="container">
        <div class="row justify-content-center">
            <div class="col-md-8 col-lg-5">
                <div class="card border-0 shadow-lg rounded-4 p-4 p-md-5">
                    <div class="text-center mb-4">
                        <img src="<?= e(base_url('assets/images/logo.svg')) ?>" alt="FinSmart" width="44" height="44" class="mb-2">
                        <h2 class="fw-bold mb-1">Welcome Back</h2>
                        <p class="text-muted small mb-0">Sign in to your FinSmart Admin or Customer portal</p>
                    </div>

                    <?php if ($error !== ''): ?>
                        <div class="alert alert-<?= e($errorType) ?> border-0 small py-2 mb-3">
                            <i class="bi <?= $errorType === 'warning' ? 'bi-hourglass-split' : 'bi-exclamation-circle' ?> me-1"></i>
                            <?= e($error) ?>
                        </div>
                    <?php endif; ?>

                    <form method="POST" action="<?= e(base_url('login.php')) ?>" novalidate>
                        <?= csrf_field() ?>
                        <div class="mb-3">
                            <label for="email" class="form-label fw-semibold small">Email Address</label>
                            <div class="input-group">
                                <span class="input-group-text bg-light border-end-0"><i class="bi bi-envelope text-muted"></i></span>
                                <input type="email" class="form-control border-start-0" id="email" name="email" value="<?= e($emailValue) ?>" placeholder="name@example.com" required autofocus>
                            </div>
                        </div>

                        <div class="mb-4">
                            <label for="password" class="form-label fw-semibold small">Password</label>
                            <div class="input-group">
                                <span class="input-group-text bg-light border-end-0"><i class="bi bi-lock text-muted"></i></span>
                                <input type="password" class="form-control border-start-0 border-end-0" id="password" name="password" placeholder="Enter your password" required>
                                <button class="btn btn-light border border-start-0 toggle-password" type="button" data-target="password" aria-label="Toggle password visibility">
                                    <i class="bi bi-eye"></i>
                                </button>
                            </div>
                        </div>

                        <button type="submit" class="btn btn-primary w-100 py-2 rounded-pill fw-semibold">
                            Sign In <i class="bi bi-arrow-right ms-1"></i>
                        </button>
                    </form>

                    <!-- Demo Quick Fill for Local Testing -->
                    <div class="mt-4 pt-3 border-top">
                        <div class="small text-muted text-center mb-2 fw-semibold">Localhost Demo Logins</div>
                        <div class="d-grid gap-2 d-sm-flex justify-content-sm-center">
                            <button type="button" class="btn btn-sm btn-outline-primary rounded-pill fill-demo-btn"
                                    data-email="alice@finsmart.com" data-pass="Customer@123">
                                <i class="bi bi-person me-1"></i> Approved Customer
                            </button>
                            <button type="button" class="btn btn-sm btn-outline-dark rounded-pill fill-demo-btn"
                                    data-email="admin@finsmart.com" data-pass="Admin@123">
                                <i class="bi bi-shield-lock me-1"></i> Admin
                            </button>
                        </div>
                    </div>

                    <div class="text-center mt-4 small text-muted">
                        Don't have a FinSmart account?
                        <a href="<?= e(base_url('register.php')) ?>" class="fw-semibold text-decoration-none">Open an account</a>
                    </div>
                </div>
            </div>
        </div>
    </div>
</section>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
