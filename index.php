<?php
/**
 * FinSmart - Public Landing Page
 */

declare(strict_types=1);

$pageTitle  = 'Smart Digital Banking';
$layoutMode = 'public';
require_once __DIR__ . '/includes/header.php';
?>

<!-- Hero Section -->
<section class="hero-section py-5 py-lg-6">
    <div class="container py-lg-4">
        <div class="row align-items-center g-5">
            <div class="col-lg-6">
                <span class="badge bg-primary-subtle text-primary rounded-pill px-3 py-2 fw-semibold mb-3">
                    <i class="bi bi-shield-check me-1"></i> Next-Gen Smart Banking Platform
                </span>
                <h1 class="display-4 fw-extrabold text-dark lh-sm mb-3">
                    Banking built for <span class="text-gradient">clarity, speed,</span> and financial control.
                </h1>
                <p class="lead text-muted mb-4">
                    Manage Checking, High-Yield Savings, instant P2P transfers, automated standing orders, budgets, and smart loans—all in one secure FinSmart workspace.
                </p>
                <div class="d-flex flex-wrap gap-3">
                    <?php if (is_logged_in()): ?>
                        <a href="<?= e(base_url($_SESSION['user']['role'] === 'admin' ? 'admin/dashboard.php' : 'customer/dashboard.php')) ?>" class="btn btn-primary btn-lg rounded-pill px-4 fw-semibold shadow-sm">
                            Go to My Dashboard <i class="bi bi-arrow-right ms-1"></i>
                        </a>
                    <?php else: ?>
                        <a href="<?= e(base_url('register.php')) ?>" class="btn btn-primary btn-lg rounded-pill px-4 fw-semibold shadow-sm">
                            Open Free Account <i class="bi bi-arrow-right ms-1"></i>
                        </a>
                        <a href="<?= e(base_url('login.php')) ?>" class="btn btn-outline-dark btn-lg rounded-pill px-4 fw-semibold">
                            Sign In to Portal
                        </a>
                    <?php endif; ?>
                </div>
                <div class="row g-3 mt-4 pt-3 border-top">
                    <div class="col-4">
                        <div class="h4 fw-bold text-dark mb-0">4.25%</div>
                        <div class="small text-muted">Savings APY</div>
                    </div>
                    <div class="col-4">
                        <div class="h4 fw-bold text-dark mb-0">$0</div>
                        <div class="small text-muted">Transfer Fees</div>
                    </div>
                    <div class="col-4">
                        <div class="h4 fw-bold text-dark mb-0">24/7</div>
                        <div class="small text-muted">Instant Ledger</div>
                    </div>
                </div>
            </div>
            <div class="col-lg-6 text-center">
                <img src="<?= e(base_url('assets/images/hero-card.svg')) ?>" alt="FinSmart Digital Banking Preview" class="img-fluid rounded-4 shadow-lg">
            </div>
        </div>
    </div>
</section>

<!-- Features Section -->
<section id="features" class="py-5 bg-white border-top border-bottom">
    <div class="container py-4">
        <div class="text-center max-w-600 mx-auto mb-5">
            <span class="text-primary fw-bold small text-uppercase tracking-wide">Smart Capabilities</span>
            <h2 class="fw-bold mt-2">Everything you expect from a modern fintech bank</h2>
            <p class="text-muted">Every feature is backed by atomic MySQL transactions and real-time analytics.</p>
        </div>

        <div class="row g-4">
            <div class="col-md-6 col-lg-4">
                <div class="card h-100 border-0 shadow-sm rounded-4 p-4 fintech-hover-card">
                    <div class="icon-box bg-primary-subtle text-primary mb-3"><i class="bi bi-send-check fs-4"></i></div>
                    <h5 class="fw-bold">Instant Atomic Transfers</h5>
                    <p class="text-muted small mb-0">Send funds between FinSmart accounts with live recipient verification, daily limit enforcement, and downloadable receipts.</p>
                </div>
            </div>
            <div class="col-md-6 col-lg-4">
                <div class="card h-100 border-0 shadow-sm rounded-4 p-4 fintech-hover-card">
                    <div class="icon-box bg-success-subtle text-success mb-3"><i class="bi bi-graph-up-arrow fs-4"></i></div>
                    <h5 class="fw-bold">Real-Time Analytics</h5>
                    <p class="text-muted small mb-0">Visualize 6-month cashflow, category spending against monthly budgets, and goal milestones with interactive Chart.js graphs.</p>
                </div>
            </div>
            <div class="col-md-6 col-lg-4">
                <div class="card h-100 border-0 shadow-sm rounded-4 p-4 fintech-hover-card">
                    <div class="icon-box bg-info-subtle text-info-emphasis mb-3"><i class="bi bi-calendar2-repeat fs-4"></i></div>
                    <h5 class="fw-bold">Automated Standing Orders</h5>
                    <p class="text-muted small mb-0">Schedule daily, weekly, or monthly recurring transfers and automated monthly interest accruals via background cron jobs.</p>
                </div>
            </div>
            <div class="col-md-6 col-lg-4">
                <div class="card h-100 border-0 shadow-sm rounded-4 p-4 fintech-hover-card">
                    <div class="icon-box bg-warning-subtle text-warning-emphasis mb-3"><i class="bi bi-piggy-bank fs-4"></i></div>
                    <h5 class="fw-bold">Smart Savings Goals</h5>
                    <p class="text-muted small mb-0">Set target amounts and deadlines for emergency reserves, travel, or home down payments and fund them with one click.</p>
                </div>
            </div>
            <div class="col-md-6 col-lg-4">
                <div class="card h-100 border-0 shadow-sm rounded-4 p-4 fintech-hover-card">
                    <div class="icon-box bg-danger-subtle text-danger mb-3"><i class="bi bi-cash-coin fs-4"></i></div>
                    <h5 class="fw-bold">Flexible Smart Loans</h5>
                    <p class="text-muted small mb-0">Apply for Personal, Home, Auto, Education, or Business loans with transparent EMI schedules and instant admin disbursement.</p>
                </div>
            </div>
            <div class="col-md-6 col-lg-4">
                <div class="card h-100 border-0 shadow-sm rounded-4 p-4 fintech-hover-card">
                    <div class="icon-box bg-dark-subtle text-dark mb-3"><i class="bi bi-file-earmark-check fs-4"></i></div>
                    <h5 class="fw-bold">Official Digital Receipts</h5>
                    <p class="text-muted small mb-0">Every deposit, withdrawal, bill payment, and transfer generates a verifiable reference ID, printable receipt, and CSV export.</p>
                </div>
            </div>
        </div>
    </div>
</section>

<!-- Account Types -->
<section id="accounts" class="py-5">
    <div class="container py-4">
        <div class="text-center mb-5">
            <span class="text-primary fw-bold small text-uppercase">Tailored Accounts</span>
            <h2 class="fw-bold mt-2">Choose the account that fits your goals</h2>
        </div>

        <div class="row g-4">
            <div class="col-lg-4">
                <div class="card h-100 border-0 shadow-sm rounded-4 p-4">
                    <span class="badge bg-primary-subtle text-primary align-self-start mb-3">Everyday Banking</span>
                    <h4 class="fw-bold">Smart Checking</h4>
                    <div class="display-6 fw-bold my-2">0.50% <span class="fs-6 text-muted fw-normal">APY</span></div>
                    <p class="text-muted small">Built for daily spending, bill payments, and instant P2P transfers with customizable daily limits.</p>
                    <ul class="list-unstyled small d-grid gap-2 mt-3 mb-4">
                        <li><i class="bi bi-check-circle-fill text-success me-2"></i>Zero monthly maintenance fees</li>
                        <li><i class="bi bi-check-circle-fill text-success me-2"></i>$10,000 default daily transfer limit</li>
                        <li><i class="bi bi-check-circle-fill text-success me-2"></i>Instant CSV &amp; printable receipts</li>
                    </ul>
                    <a href="<?= e(base_url('register.php')) ?>" class="btn btn-outline-primary rounded-pill mt-auto fw-semibold">Open Checking</a>
                </div>
            </div>
            <div class="col-lg-4">
                <div class="card h-100 border-primary border-2 shadow rounded-4 p-4 position-relative">
                    <span class="badge bg-primary align-self-start mb-3">Most Popular</span>
                    <h4 class="fw-bold">High-Yield Savings</h4>
                    <div class="display-6 fw-bold text-primary my-2">4.25% <span class="fs-6 text-muted fw-normal">APY</span></div>
                    <p class="text-muted small">Grow your emergency fund and personal milestones faster with monthly compounded interest credits.</p>
                    <ul class="list-unstyled small d-grid gap-2 mt-3 mb-4">
                        <li><i class="bi bi-check-circle-fill text-success me-2"></i>Monthly automated interest payout</li>
                        <li><i class="bi bi-check-circle-fill text-success me-2"></i>Link unlimited Savings Goals</li>
                        <li><i class="bi bi-check-circle-fill text-success me-2"></i>Automated recurring top-ups</li>
                    </ul>
                    <a href="<?= e(base_url('register.php')) ?>" class="btn btn-primary rounded-pill mt-auto fw-semibold">Start Saving Now</a>
                </div>
            </div>
            <div class="col-lg-4">
                <div class="card h-100 border-0 shadow-sm rounded-4 p-4">
                    <span class="badge bg-dark-subtle text-dark align-self-start mb-3">For Founders</span>
                    <h4 class="fw-bold">FinSmart Business</h4>
                    <div class="display-6 fw-bold my-2">1.50% <span class="fs-6 text-muted fw-normal">APY</span></div>
                    <p class="text-muted small">Higher transfer ceilings and streamlined vendor payments for freelancers, studios, and growing companies.</p>
                    <ul class="list-unstyled small d-grid gap-2 mt-3 mb-4">
                        <li><i class="bi bi-check-circle-fill text-success me-2"></i>$25,000+ daily transfer limit</li>
                        <li><i class="bi bi-check-circle-fill text-success me-2"></i>Dedicated business loan access</li>
                        <li><i class="bi bi-check-circle-fill text-success me-2"></i>Full audit trail &amp; ledger exports</li>
                    </ul>
                    <a href="<?= e(base_url('register.php')) ?>" class="btn btn-outline-dark rounded-pill mt-auto fw-semibold">Open Business</a>
                </div>
            </div>
        </div>
    </div>
</section>

<!-- Interactive Loan EMI Calculator -->
<section id="calculator" class="py-5 bg-white border-top border-bottom">
    <div class="container py-4">
        <div class="row align-items-center g-5">
            <div class="col-lg-5">
                <span class="text-primary fw-bold small text-uppercase">Interactive Estimator</span>
                <h2 class="fw-bold mt-2">Plan your smart loan before you apply</h2>
                <p class="text-muted">Adjust principal, annual interest rate, and repayment term to preview your exact monthly installment and total interest.</p>
                <div class="d-flex align-items-center gap-3 mt-4 p-3 rounded-4 bg-light">
                    <i class="bi bi-lightning-charge-fill text-primary fs-3"></i>
                    <div class="small">
                        <strong>Fast Underwriting:</strong> Submit applications directly from your Customer Portal for rapid admin review.
                    </div>
                </div>
            </div>
            <div class="col-lg-7">
                <div class="card border-0 shadow rounded-4 p-4 p-md-5">
                    <div class="row g-3">
                        <div class="col-md-4">
                            <label for="calcAmount" class="form-label fw-semibold small">Loan Amount ($)</label>
                            <input type="number" class="form-control" id="calcAmount" value="15000" min="500" max="500000" step="500">
                        </div>
                        <div class="col-md-4">
                            <label for="calcRate" class="form-label fw-semibold small">Annual Rate (%)</label>
                            <input type="number" class="form-control" id="calcRate" value="6.4" min="1" max="30" step="0.1">
                        </div>
                        <div class="col-md-4">
                            <label for="calcMonths" class="form-label fw-semibold small">Term (Months)</label>
                            <input type="number" class="form-control" id="calcMonths" value="36" min="6" max="360" step="6">
                        </div>
                    </div>
                    <div class="row g-3 mt-3 pt-3 border-top text-center">
                        <div class="col-4">
                            <div class="small text-muted">Monthly EMI</div>
                            <div class="h4 fw-bold text-primary mb-0" id="calcEmiResult">$459.06</div>
                        </div>
                        <div class="col-4">
                            <div class="small text-muted">Total Interest</div>
                            <div class="h4 fw-bold text-dark mb-0" id="calcInterestResult">$1,526.16</div>
                        </div>
                        <div class="col-4">
                            <div class="small text-muted">Total Repayment</div>
                            <div class="h4 fw-bold text-success mb-0" id="calcTotalResult">$16,526.16</div>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>
</section>

<!-- Security Highlights -->
<section id="security" class="py-5">
    <div class="container py-4">
        <div class="card border-0 bg-dark text-white rounded-4 p-4 p-lg-5 shadow-lg">
            <div class="row align-items-center g-4">
                <div class="col-lg-8">
                    <h2 class="fw-bold mb-2">Engineered for Financial Integrity</h2>
                    <p class="text-white-50 mb-0">
                        FinSmart enforces Bcrypt password hashing, CSRF token verification on every state-changing form, PDO prepared statements, row-level database locking (<code>FOR UPDATE</code>) on transfers, and complete audit logging.
                    </p>
                </div>
                <div class="col-lg-4 text-lg-end">
                    <a href="<?= e(base_url('register.php')) ?>" class="btn btn-info btn-lg rounded-pill px-4 fw-semibold text-dark">
                        Create Your Account
                    </a>
                </div>
            </div>
        </div>
    </div>
</section>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
