<?php
/**
 * FinSmart - Customer Registration Page
 * Creates a customer user (approval_status = 'pending') and initial pending bank account atomically.
 */

declare(strict_types=1);

require_once __DIR__ . '/includes/auth.php';

redirect_if_authenticated();

$errors = [];
$form = [
    'full_name'    => '',
    'email'        => '',
    'phone'        => '',
    'account_type' => 'checking',
    'address'      => '',
];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_csrf();

    $form['full_name']    = trim((string)($_POST['full_name'] ?? ''));
    $form['email']        = strtolower(trim((string)($_POST['email'] ?? '')));
    $form['phone']        = trim((string)($_POST['phone'] ?? ''));
    $form['account_type'] = (string)($_POST['account_type'] ?? 'checking');
    $form['address']      = trim((string)($_POST['address'] ?? ''));
    $password             = (string)($_POST['password'] ?? '');
    $confirmPassword      = (string)($_POST['confirm_password'] ?? '');

    if (mb_strlen($form['full_name']) < 2) {
        $errors[] = 'Full name is required (at least 2 characters).';
    }
    if (!filter_var($form['email'], FILTER_VALIDATE_EMAIL)) {
        $errors[] = 'Please provide a valid email address.';
    }
    if (mb_strlen($form['phone']) < 7) {
        $errors[] = 'Please provide a valid phone number (at least 7 characters).';
    }
    if (mb_strlen($form['address']) < 5) {
        $errors[] = 'Residential address is required (at least 5 characters).';
    }
    if (!array_key_exists($form['account_type'], INTEREST_RATES)) {
        $errors[] = 'Selected account type is invalid.';
    }
    if (strlen($password) < 8) {
        $errors[] = 'Password must be at least 8 characters long.';
    }
    if ($password !== $confirmPassword) {
        $errors[] = 'Password and confirmation password do not match.';
    }

    if (empty($errors)) {
        $pdo = getDB();
        finsmart_require_healthy_schema($pdo, ['users', 'accounts']);
        $checkStmt = $pdo->prepare('SELECT id FROM users WHERE email = ? LIMIT 1');
        $checkStmt->execute([$form['email']]);

        if ($checkStmt->fetch()) {
            $errors[] = 'An account with that email address is already registered.';
        } else {
            try {
                $pdo->beginTransaction();

                $passwordHash = password_hash($password, PASSWORD_DEFAULT);
                $userStmt = $pdo->prepare(
                    'INSERT INTO users (full_name, email, phone, password_hash, role, approval_status, account_status, address)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
                );
                $userStmt->execute([
                    $form['full_name'],
                    $form['email'],
                    $form['phone'],
                    $passwordHash,
                    'customer',
                    'pending',
                    'active',
                    $form['address'],
                ]);

                $userId        = (int)$pdo->lastInsertId();
                $accountNumber = generate_account_number($pdo);
                $interestRate  = INTEREST_RATES[$form['account_type']];
                $dailyLimit    = $form['account_type'] === 'business' ? 25000.00 : 10000.00;

                $acctStmt = $pdo->prepare(
                    'INSERT INTO accounts (user_id, account_number, account_type, balance, currency, interest_rate, daily_transfer_limit, approval_status, status)
                     VALUES (?, ?, ?, 0.00, ?, ?, ?, ?, ?)'
                );
                $acctStmt->execute([
                    $userId,
                    $accountNumber,
                    $form['account_type'],
                    APP_CURRENCY,
                    $interestRate,
                    $dailyLimit,
                    'pending',
                    'frozen',
                ]);

                create_notification(
                    $pdo,
                    $userId,
                    'Registration Pending Approval',
                    "Your {$form['account_type']} account ({$accountNumber}) has been created and is awaiting administrator approval.",
                    'info'
                );
                log_audit($pdo, $userId, 'USER_REGISTERED_PENDING', "Registered pending customer {$form['email']} with account {$accountNumber}");

                $pdo->commit();

                set_flash(
                    'info',
                    "Registration successful! Your account ({$accountNumber}) is currently pending administrator approval. You will be able to sign in once approved."
                );
                redirect('login.php');
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                error_log('Registration error: ' . $e->getMessage());
                $errors[] = 'Could not complete registration. Please try again.';
            }
        }
    }
}

$pageTitle  = 'Open Account';
$layoutMode = 'public';
require_once __DIR__ . '/includes/header.php';
?>

<section class="py-5">
    <div class="container">
        <div class="row justify-content-center">
            <div class="col-md-9 col-lg-6">
                <div class="card border-0 shadow-lg rounded-4 p-4 p-md-5">
                    <div class="text-center mb-4">
                        <img src="<?= e(base_url('assets/images/logo.svg')) ?>" alt="FinSmart" width="44" height="44" class="mb-2">
                        <h2 class="fw-bold mb-1">Open Your FinSmart Account</h2>
                        <p class="text-muted small mb-0">Register below — new customer accounts are reviewed and approved by an administrator</p>
                    </div>

                    <?php if (!empty($errors)): ?>
                        <div class="alert alert-danger border-0 small">
                            <ul class="mb-0 ps-3">
                                <?php foreach ($errors as $err): ?>
                                    <li><?= e($err) ?></li>
                                <?php endforeach; ?>
                            </ul>
                        </div>
                    <?php endif; ?>

                    <form method="POST" action="<?= e(base_url('register.php')) ?>" novalidate>
                        <?= csrf_field() ?>
                        <div class="row g-3">
                            <div class="col-12">
                                <label for="full_name" class="form-label fw-semibold small">Full Legal Name <span class="text-danger">*</span></label>
                                <input type="text" class="form-control" id="full_name" name="full_name" value="<?= e($form['full_name']) ?>" placeholder="Jane Doe" required>
                            </div>
                            <div class="col-md-6">
                                <label for="email" class="form-label fw-semibold small">Email Address <span class="text-danger">*</span></label>
                                <input type="email" class="form-control" id="email" name="email" value="<?= e($form['email']) ?>" placeholder="jane@example.com" required>
                            </div>
                            <div class="col-md-6">
                                <label for="phone" class="form-label fw-semibold small">Phone Number <span class="text-danger">*</span></label>
                                <input type="text" class="form-control" id="phone" name="phone" value="<?= e($form['phone']) ?>" placeholder="+1-555-0199" required>
                            </div>
                            <div class="col-md-6">
                                <label for="account_type" class="form-label fw-semibold small">Initial Account Type</label>
                                <select class="form-select" id="account_type" name="account_type">
                                    <option value="checking" <?= $form['account_type'] === 'checking' ? 'selected' : '' ?>>Smart Checking (0.50% APY)</option>
                                    <option value="savings" <?= $form['account_type'] === 'savings' ? 'selected' : '' ?>>High-Yield Savings (4.25% APY)</option>
                                    <option value="business" <?= $form['account_type'] === 'business' ? 'selected' : '' ?>>Business Account (1.50% APY)</option>
                                </select>
                            </div>
                            <div class="col-md-6">
                                <label for="address" class="form-label fw-semibold small">Residential Address <span class="text-danger">*</span></label>
                                <input type="text" class="form-control" id="address" name="address" value="<?= e($form['address']) ?>" placeholder="123 Main St, City" required>
                            </div>
                            <div class="col-md-6">
                                <label for="reg_password" class="form-label fw-semibold small">Password (min 8 chars) <span class="text-danger">*</span></label>
                                <div class="input-group">
                                    <input type="password" class="form-control" id="reg_password" name="password" minlength="8" required>
                                    <button class="btn btn-light border toggle-password" type="button" data-target="reg_password" aria-label="Toggle password">
                                        <i class="bi bi-eye"></i>
                                    </button>
                                </div>
                            </div>
                            <div class="col-md-6">
                                <label for="confirm_password" class="form-label fw-semibold small">Confirm Password <span class="text-danger">*</span></label>
                                <input type="password" class="form-control" id="confirm_password" name="confirm_password" minlength="8" required>
                            </div>
                        </div>

                        <button type="submit" class="btn btn-primary w-100 py-2 rounded-pill fw-semibold mt-4">
                            Submit Registration <i class="bi bi-arrow-right ms-1"></i>
                        </button>
                    </form>

                    <div class="text-center mt-4 small text-muted">
                        Already have an approved account?
                        <a href="<?= e(base_url('login.php')) ?>" class="fw-semibold text-decoration-none">Sign in here</a>
                    </div>
                </div>
            </div>
        </div>
    </div>
</section>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
