<?php
/**
 * FinSmart - Reusable Footer & Script Bundle
 */

declare(strict_types=1);

$layoutMode = $layoutMode ?? 'public';
?>

<?php if ($layoutMode === 'portal'): ?>
        </main>
        <footer class="bg-white border-top px-4 py-3 text-muted small d-flex flex-wrap justify-content-between align-items-center gap-2">
            <span>&copy; <?= date('Y') ?> <?= e(APP_NAME) ?> Digital Banking. All rights reserved.</span>
            <span>Secured with PDO Prepared Statements &bull; Atomic Ledger</span>
        </footer>
    </div>
</div>
<?php elseif ($layoutMode === 'public'): ?>
<footer class="bg-dark text-white-50 py-5 mt-5">
    <div class="container">
        <div class="row g-4">
            <div class="col-lg-4">
                <div class="d-flex align-items-center gap-2 mb-3">
                    <img src="<?= e(base_url('assets/images/logo.svg')) ?>" alt="FinSmart" width="32" height="32">
                    <span class="fw-bold fs-4 text-white">Fin<span class="text-info">Smart</span></span>
                </div>
                <p class="small mb-0">
                    Modern digital banking built with clarity, speed, and real-time financial intelligence for individuals and growing businesses.
                </p>
            </div>
            <div class="col-6 col-lg-2 offset-lg-2">
                <h6 class="text-white fw-semibold mb-3">Platform</h6>
                <ul class="list-unstyled small d-grid gap-2">
                    <li><a class="link-light link-opacity-75 text-decoration-none" href="<?= e(base_url('index.php#features')) ?>">Smart Insights</a></li>
                    <li><a class="link-light link-opacity-75 text-decoration-none" href="<?= e(base_url('index.php#accounts')) ?>">Accounts</a></li>
                    <li><a class="link-light link-opacity-75 text-decoration-none" href="<?= e(base_url('index.php#calculator')) ?>">Loan Calculator</a></li>
                </ul>
            </div>
            <div class="col-6 col-lg-2">
                <h6 class="text-white fw-semibold mb-3">Access</h6>
                <ul class="list-unstyled small d-grid gap-2">
                    <li><a class="link-light link-opacity-75 text-decoration-none" href="<?= e(base_url('login.php')) ?>">Sign In</a></li>
                    <li><a class="link-light link-opacity-75 text-decoration-none" href="<?= e(base_url('register.php')) ?>">Open Account</a></li>
                    <li><a class="link-light link-opacity-75 text-decoration-none" href="<?= e(base_url('index.php#security')) ?>">Security</a></li>
                </ul>
            </div>
            <div class="col-lg-2">
                <h6 class="text-white fw-semibold mb-3">Support</h6>
                <p class="small mb-1">24/7 Digital Helpdesk</p>
                <p class="small mb-0 text-white">support@finsmart.local</p>
            </div>
        </div>
        <hr class="border-secondary my-4">
        <div class="d-flex flex-wrap justify-content-between align-items-center small">
            <span>&copy; <?= date('Y') ?> <?= e(APP_NAME) ?>. Smart Banking Management System.</span>
            <span>Powered by PHP 8+, MySQL PDO &amp; Bootstrap 5</span>
        </div>
    </div>
</footer>
<?php endif; ?>

<!-- Bootstrap 5.3 JS Bundle -->
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
<?php if ($layoutMode === 'portal'): ?>
<!-- FinSmart REST API v1 Client -->
<script src="<?= e(base_url('assets/js/api-client.js')) ?>"></script>
<?php if (($authUser['role'] ?? '') === 'customer'): ?>
<script src="<?= e(base_url('assets/js/portal-nonmonetary.js')) ?>"></script>
<script src="<?= e(base_url('assets/js/portal-goals.js')) ?>"></script>
<script src="<?= e(base_url('assets/js/portal-budgets.js')) ?>"></script>
<script src="<?= e(base_url('assets/js/portal-scheduled.js')) ?>"></script>
<script src="<?= e(base_url('assets/js/portal-loans.js')) ?>"></script>
<script src="<?= e(base_url('assets/js/portal-dashboard.js')) ?>"></script>
<script src="<?= e(base_url('assets/js/portal-transactions.js')) ?>"></script>
<script src="<?= e(base_url('assets/js/portal-deposit.js')) ?>"></script>
<script src="<?= e(base_url('assets/js/portal-withdraw.js')) ?>"></script>
<script src="<?= e(base_url('assets/js/portal-transfer.js')) ?>"></script>
<script src="<?= e(base_url('assets/js/portal-billpayment.js')) ?>"></script>
<?php endif; ?>
<?php endif; ?>
<!-- Custom FinSmart JS -->
<script src="<?= e(base_url('assets/js/script.js')) ?>"></script>
</body>
</html>
