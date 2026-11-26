<?php
/**
 * FinSmart - Admin User & Customer Approval Management
 */

declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
$admin = require_role('admin');
$pdo   = getDB();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_csrf();
    $action     = (string)($_POST['action'] ?? '');
    $returnPath = (string)($_POST['return_to'] ?? 'admin/users.php');
    if (!in_array($returnPath, ['admin/users.php', 'admin/dashboard.php'], true)) {
        $returnPath = 'admin/users.php';
    }

    if ($action === 'approve_customer' || $action === 'reject_customer') {
        $targetId   = (int)($_POST['user_id'] ?? 0);
        $isApprove  = ($action === 'approve_customer');
        $newApprove = $isApprove ? 'approved' : 'rejected';
        $newAccStat = $isApprove ? 'active' : 'suspended';

        if ($targetId === (int)$admin['id']) {
            set_flash('warning', 'You cannot modify your own administrator approval status.');
            redirect($returnPath);
        }

        try {
            $pdo->beginTransaction();

            $uStmt = $pdo->prepare('SELECT id, full_name, email, role FROM users WHERE id = ? FOR UPDATE');
            $uStmt->execute([$targetId]);
            $targetUser = $uStmt->fetch();

            if (!$targetUser) {
                throw new RuntimeException('User record not found.');
            }

            $pdo->prepare(
                'UPDATE users
                 SET approval_status = ?, account_status = ?, approved_by = ?, approved_at = NOW()
                 WHERE id = ?'
            )->execute([$newApprove, $newAccStat, $admin['id'], $targetId]);

            if ($isApprove) {
                $pdo->prepare(
                    "UPDATE accounts
                     SET approval_status = 'approved', status = 'active'
                     WHERE user_id = ? AND approval_status != 'approved'"
                )->execute([$targetId]);

                create_notification(
                    $pdo,
                    $targetId,
                    'Account Approved!',
                    'Welcome to FinSmart! Your registration and bank account have been approved. You can now sign in and transact.',
                    'success'
                );
                log_audit($pdo, (int)$admin['id'], 'CUSTOMER_APPROVED', "Approved user #{$targetId} ({$targetUser['email']})");
                set_flash('success', "Approved customer {$targetUser['full_name']} ({$targetUser['email']}).");
            } else {
                $pdo->prepare(
                    "UPDATE accounts
                     SET approval_status = 'rejected', status = 'closed'
                     WHERE user_id = ? AND approval_status = 'pending'"
                )->execute([$targetId]);

                create_notification(
                    $pdo,
                    $targetId,
                    'Registration Rejected',
                    'Your FinSmart account registration was declined by the administrator.',
                    'danger'
                );
                log_audit($pdo, (int)$admin['id'], 'CUSTOMER_REJECTED', "Rejected user #{$targetId} ({$targetUser['email']})");
                set_flash('info', "Rejected customer {$targetUser['full_name']} ({$targetUser['email']}).");
            }

            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            set_flash('danger', 'Failed to update approval status: ' . $e->getMessage());
        }
        redirect($returnPath);

    } elseif ($action === 'update_account_status') {
        $targetId  = (int)($_POST['user_id'] ?? 0);
        $newStatus = (string)($_POST['account_status'] ?? 'active');

        if ($targetId === (int)$admin['id']) {
            set_flash('warning', 'You cannot suspend your own currently signed-in admin account.');
        } elseif (in_array($newStatus, ['active', 'suspended'], true)) {
            $pdo->prepare('UPDATE users SET account_status = ? WHERE id = ?')->execute([$newStatus, $targetId]);
            log_audit($pdo, (int)$admin['id'], 'USER_ACCOUNT_STATUS_CHANGED', "Changed user #{$targetId} account_status to {$newStatus}");
            set_flash('success', "User #{$targetId} account status updated to {$newStatus}.");
        }
        redirect('admin/users.php');

    } elseif ($action === 'create_user') {
        $fullName = trim((string)($_POST['full_name'] ?? ''));
        $email    = strtolower(trim((string)($_POST['email'] ?? '')));
        $phone    = trim((string)($_POST['phone'] ?? ''));
        $address  = trim((string)($_POST['address'] ?? ''));
        $role     = (string)($_POST['role'] ?? 'customer');
        $password = (string)($_POST['password'] ?? '');

        $dup = $pdo->prepare('SELECT id FROM users WHERE email = ? LIMIT 1');
        $dup->execute([$email]);

        if ($fullName === '' || !filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($password) < 8) {
            set_flash('danger', 'Provide a valid name, email, and password (min 8 chars).');
        } elseif ($dup->fetch()) {
            set_flash('danger', 'That email is already registered.');
        } elseif (!in_array($role, ['customer', 'admin'], true)) {
            set_flash('danger', 'Invalid role.');
        } else {
            try {
                $pdo->beginTransaction();
                $pdo->prepare(
                    'INSERT INTO users (full_name, email, phone, password_hash, role, approval_status, account_status, address, approved_by, approved_at)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())'
                )->execute([
                    $fullName,
                    $email,
                    $phone ?: '+1-555-0000',
                    password_hash($password, PASSWORD_DEFAULT),
                    $role,
                    'approved',
                    'active',
                    $address !== '' ? $address : null,
                    $admin['id'],
                ]);
                $newId = (int)$pdo->lastInsertId();

                if ($role === 'customer') {
                    $accNum = generate_account_number($pdo);
                    $pdo->prepare(
                        'INSERT INTO accounts (user_id, account_number, account_type, balance, currency, interest_rate, daily_transfer_limit, approval_status, status)
                         VALUES (?, ?, ?, 0.00, ?, ?, 10000.00, ?, ?)'
                    )->execute([$newId, $accNum, 'checking', APP_CURRENCY, INTEREST_RATES['checking'], 'approved', 'active']);
                }
                log_audit($pdo, (int)$admin['id'], 'ADMIN_USER_CREATED', "Created approved {$role} user {$email}");
                $pdo->commit();
                set_flash('success', "Created approved {$role} account for {$fullName}.");
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                set_flash('danger', 'Failed to create user.');
            }
        }
        redirect('admin/users.php');
    }
}

$search       = trim((string)($_GET['q'] ?? ''));
$statusFilter = (string)($_GET['status'] ?? 'all');
$whereParts   = [];
$params       = [];

if ($search !== '') {
    $whereParts[] = '(u.full_name LIKE ? OR u.email LIKE ? OR u.phone LIKE ?)';
    $like         = '%' . $search . '%';
    array_push($params, $like, $like, $like);
}
if (in_array($statusFilter, ['pending', 'approved', 'rejected'], true)) {
    $whereParts[] = 'u.approval_status = ?';
    $params[]     = $statusFilter;
}

$whereSql = empty($whereParts) ? '' : 'WHERE ' . implode(' AND ', $whereParts);

$stmt = $pdo->prepare(
    "SELECT u.*, COUNT(a.id) AS account_count, COALESCE(SUM(a.balance), 0) AS total_balance
     FROM users u
     LEFT JOIN accounts a ON a.user_id = u.id
     {$whereSql}
     GROUP BY u.id
     ORDER BY FIELD(u.approval_status, 'pending', 'approved', 'rejected'), u.created_at DESC"
);
$stmt->execute($params);
$users = $stmt->fetchAll();

$pageTitle  = 'Users & Customer Approvals';
$layoutMode = 'portal';
$activeNav  = 'users';
require_once __DIR__ . '/../includes/header.php';
?>

<div class="row g-4">
    <div class="col-lg-8">
        <div class="card border-0 shadow-sm rounded-4 p-4">
            <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
                <div class="d-flex flex-wrap align-items-center gap-2">
                    <h5 class="fw-bold mb-0">User Directory (<?= count($users) ?>)</h5>
                    <div class="btn-group btn-group-sm" role="group">
                        <a href="<?= e(base_url('admin/users.php')) ?>" class="btn <?= $statusFilter === 'all' ? 'btn-primary' : 'btn-outline-secondary' ?>">All</a>
                        <a href="<?= e(base_url('admin/users.php?status=pending')) ?>" class="btn <?= $statusFilter === 'pending' ? 'btn-warning' : 'btn-outline-secondary' ?>">Pending</a>
                        <a href="<?= e(base_url('admin/users.php?status=approved')) ?>" class="btn <?= $statusFilter === 'approved' ? 'btn-success' : 'btn-outline-secondary' ?>">Approved</a>
                        <a href="<?= e(base_url('admin/users.php?status=rejected')) ?>" class="btn <?= $statusFilter === 'rejected' ? 'btn-danger' : 'btn-outline-secondary' ?>">Rejected</a>
                    </div>
                </div>
                <form method="GET" class="d-flex gap-2">
                    <?php if ($statusFilter !== 'all'): ?>
                        <input type="hidden" name="status" value="<?= e($statusFilter) ?>">
                    <?php endif; ?>
                    <input type="text" class="form-control form-control-sm" name="q" value="<?= e($search) ?>" placeholder="Search name or email...">
                    <button type="submit" class="btn btn-sm btn-primary">Search</button>
                </form>
            </div>
            <div class="table-responsive">
                <table class="table table-hover align-middle mb-0 small">
                    <thead class="table-light text-muted text-uppercase">
                        <tr>
                            <th>User</th>
                            <th>Role</th>
                            <th>Approval</th>
                            <th>Account State</th>
                            <th class="text-end">Balance</th>
                            <th class="text-end">Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (empty($users)): ?>
                            <tr><td colspan="6" class="text-center text-muted py-4">No matching users found.</td></tr>
                        <?php else: ?>
                            <?php foreach ($users as $u): ?>
                                <tr>
                                    <td>
                                        <div class="fw-semibold text-dark"><?= e($u['full_name']) ?></div>
                                        <div class="text-muted" style="font-size: 0.78rem;"><?= e($u['email']) ?> &bull; <?= e($u['phone']) ?></div>
                                        <?php if (!empty($u['address'])): ?>
                                            <div class="text-muted" style="font-size: 0.72rem;"><?= e($u['address']) ?></div>
                                        <?php endif; ?>
                                    </td>
                                    <td><span class="badge <?= $u['role'] === 'admin' ? 'bg-dark' : 'bg-primary-subtle text-primary' ?> text-uppercase"><?= e($u['role']) ?></span></td>
                                    <td><?= status_badge($u['approval_status']) ?></td>
                                    <td><?= status_badge($u['account_status']) ?></td>
                                    <td class="text-end fw-bold"><?= e(format_currency($u['total_balance'])) ?></td>
                                    <td class="text-end">
                                        <?php if ((int)$u['id'] !== (int)$admin['id']): ?>
                                            <div class="d-inline-flex flex-wrap justify-content-end gap-1">
                                                <?php if ($u['approval_status'] !== 'approved'): ?>
                                                    <form method="POST" class="m-0">
                                                        <?= csrf_field() ?>
                                                        <input type="hidden" name="action" value="approve_customer">
                                                        <input type="hidden" name="user_id" value="<?= (int)$u['id'] ?>">
                                                        <button type="submit" class="btn btn-sm btn-success">Approve</button>
                                                    </form>
                                                <?php endif; ?>
                                                <?php if ($u['approval_status'] !== 'rejected'): ?>
                                                    <form method="POST" class="m-0 needs-confirm" data-confirm="Reject <?= e($u['full_name']) ?>?">
                                                        <?= csrf_field() ?>
                                                        <input type="hidden" name="action" value="reject_customer">
                                                        <input type="hidden" name="user_id" value="<?= (int)$u['id'] ?>">
                                                        <button type="submit" class="btn btn-sm btn-outline-danger">Reject</button>
                                                    </form>
                                                <?php endif; ?>
                                                <?php if ($u['approval_status'] === 'approved'): ?>
                                                    <form method="POST" class="m-0">
                                                        <?= csrf_field() ?>
                                                        <input type="hidden" name="action" value="update_account_status">
                                                        <input type="hidden" name="user_id" value="<?= (int)$u['id'] ?>">
                                                        <input type="hidden" name="account_status" value="<?= $u['account_status'] === 'active' ? 'suspended' : 'active' ?>">
                                                        <button type="submit" class="btn btn-sm btn-light border">
                                                            <?= $u['account_status'] === 'active' ? 'Suspend' : 'Activate' ?>
                                                        </button>
                                                    </form>
                                                <?php endif; ?>
                                            </div>
                                        <?php else: ?>
                                            <span class="text-muted">Current Session</span>
                                        <?php endif; ?>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>

    <div class="col-lg-4">
        <div class="card border-0 shadow-sm rounded-4 p-4">
            <h5 class="fw-bold mb-3">Provision Approved User</h5>
            <form method="POST">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="create_user">
                <div class="mb-3">
                    <label class="form-label small fw-semibold">Full Name</label>
                    <input type="text" class="form-control" name="full_name" required>
                </div>
                <div class="mb-3">
                    <label class="form-label small fw-semibold">Email</label>
                    <input type="email" class="form-control" name="email" required>
                </div>
                <div class="mb-3">
                    <label class="form-label small fw-semibold">Phone</label>
                    <input type="text" class="form-control" name="phone" placeholder="+1-555-0101">
                </div>
                <div class="mb-3">
                    <label class="form-label small fw-semibold">Address</label>
                    <input type="text" class="form-control" name="address" placeholder="123 Main St">
                </div>
                <div class="mb-3">
                    <label class="form-label small fw-semibold">Role</label>
                    <select class="form-select" name="role">
                        <option value="customer">Customer (Auto-creates Checking)</option>
                        <option value="admin">Administrator</option>
                    </select>
                </div>
                <div class="mb-4">
                    <label class="form-label small fw-semibold">Initial Password (min 8 chars)</label>
                    <input type="password" class="form-control" name="password" minlength="8" required>
                </div>
                <button type="submit" class="btn btn-primary w-100 rounded-pill fw-semibold">Create User</button>
            </form>
        </div>
    </div>
</div>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
