<?php
/**
 * FinSmart - Customer Profile, KYC Info & Security Settings
 */

declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
$user = require_role('customer');
$pdo  = getDB();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_csrf();
    $action = (string)($_POST['action'] ?? '');

    if ($action === 'update_profile') {
        $fullName   = trim((string)($_POST['full_name'] ?? ''));
        $phone      = trim((string)($_POST['phone'] ?? ''));
        $address    = trim((string)($_POST['address'] ?? ''));
        $dob        = trim((string)($_POST['date_of_birth'] ?? ''));
        $nationalId = trim((string)($_POST['national_id'] ?? ''));

        if (mb_strlen($fullName) < 2 || mb_strlen($phone) < 7) {
            set_flash('danger', 'Valid full name and phone number are required.');
        } else {
            $pdo->prepare(
                'UPDATE users SET full_name = ?, phone = ?, address = ?, date_of_birth = ?, national_id = ? WHERE id = ?'
            )->execute([
                $fullName,
                $phone,
                $address !== '' ? $address : null,
                $dob !== '' ? $dob : null,
                $nationalId !== '' ? $nationalId : null,
                $user['id'],
            ]);
            refresh_user_session();
            log_audit($pdo, (int)$user['id'], 'PROFILE_UPDATED', 'Updated personal KYC profile details');
            set_flash('success', 'Profile information updated.');
        }
        redirect('customer/profile.php');
    } elseif ($action === 'change_password') {
        $current = (string)($_POST['current_password'] ?? '');
        $newPass = (string)($_POST['new_password'] ?? '');
        $confirm = (string)($_POST['confirm_password'] ?? '');

        $pwStmt = $pdo->prepare('SELECT password_hash FROM users WHERE id = ? LIMIT 1');
        $pwStmt->execute([$user['id']]);
        $row = $pwStmt->fetch();

        if (!$row || !password_verify($current, $row['password_hash'])) {
            set_flash('danger', 'Current password is incorrect.');
        } elseif (strlen($newPass) < 8) {
            set_flash('danger', 'New password must be at least 8 characters.');
        } elseif ($newPass !== $confirm) {
            set_flash('danger', 'New password confirmation does not match.');
        } else {
            $newHash = password_hash($newPass, PASSWORD_BCRYPT);
            $pdo->prepare('UPDATE users SET password_hash = ? WHERE id = ?')->execute([$newHash, $user['id']]);
            log_audit($pdo, (int)$user['id'], 'PASSWORD_CHANGED', 'Changed account password');
            set_flash('success', 'Password changed successfully.');
        }
        redirect('customer/profile.php');
    }
}

$auditAvailable = finsmart_table_exists($pdo, 'audit_logs');
$logs = [];
if ($auditAvailable) {
    $auditStmt = $pdo->prepare('SELECT * FROM audit_logs WHERE user_id = ? ORDER BY created_at DESC LIMIT 10');
    $auditStmt->execute([$user['id']]);
    $logs = $auditStmt->fetchAll();
}

$pageTitle  = 'Profile & Security';
$layoutMode = 'portal';
$activeNav  = 'profile';
require_once __DIR__ . '/../includes/header.php';
?>

<div class="row g-4 mb-4">
    <div class="col-lg-6">
        <div class="card border-0 shadow-sm rounded-4 p-4 h-100">
            <h5 class="fw-bold mb-3">Personal &amp; KYC Details</h5>
            <div id="profileApiFeedback" class="d-none mb-3" role="alert"></div>
            <form method="POST" id="profileUpdateForm">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="update_profile">
                <div class="mb-3">
                    <label class="form-label small fw-semibold">Full Legal Name</label>
                    <input type="text" class="form-control" name="full_name" value="<?= e($user['full_name']) ?>" required>
                </div>
                <div class="row g-3 mb-3">
                    <div class="col-md-6">
                        <label class="form-label small fw-semibold">Email (Read-Only)</label>
                        <input type="email" class="form-control bg-light" value="<?= e($user['email']) ?>" disabled>
                    </div>
                    <div class="col-md-6">
                        <label class="form-label small fw-semibold">Phone Number</label>
                        <input type="text" class="form-control" name="phone" value="<?= e($user['phone']) ?>" required>
                    </div>
                </div>
                <div class="mb-3">
                    <label class="form-label small fw-semibold">Address</label>
                    <input type="text" class="form-control" name="address" value="<?= e($user['address']) ?>">
                </div>
                <div class="row g-3 mb-4">
                    <div class="col-md-6">
                        <label class="form-label small fw-semibold">Date of Birth</label>
                        <input type="date" class="form-control" name="date_of_birth" value="<?= e($user['date_of_birth']) ?>">
                    </div>
                    <div class="col-md-6">
                        <label class="form-label small fw-semibold">National ID / SSN Last 4</label>
                        <input type="text" class="form-control" name="national_id" value="<?= e($user['national_id']) ?>">
                    </div>
                </div>
                <button type="submit" class="btn btn-primary rounded-pill px-4 fw-semibold">Save Profile</button>
            </form>
        </div>
    </div>

    <div class="col-lg-6">
        <div class="card border-0 shadow-sm rounded-4 p-4 h-100">
            <h5 class="fw-bold mb-3">Change Password</h5>
            <form method="POST">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="change_password">
                <div class="mb-3">
                    <label class="form-label small fw-semibold">Current Password</label>
                    <input type="password" class="form-control" name="current_password" required>
                </div>
                <div class="mb-3">
                    <label class="form-label small fw-semibold">New Password (min 8 characters)</label>
                    <input type="password" class="form-control" name="new_password" minlength="8" required>
                </div>
                <div class="mb-4">
                    <label class="form-label small fw-semibold">Confirm New Password</label>
                    <input type="password" class="form-control" name="confirm_password" minlength="8" required>
                </div>
                <button type="submit" class="btn btn-dark rounded-pill px-4 fw-semibold">Update Password</button>
            </form>
        </div>
    </div>
</div>

<div class="card border-0 shadow-sm rounded-4 p-4">
    <h5 class="fw-bold mb-3">Recent Account Security Activity</h5>
    <div class="table-responsive">
        <table class="table table-sm align-middle mb-0 small">
            <thead class="table-light text-muted text-uppercase">
                <tr>
                    <th>Event</th>
                    <th>Details</th>
                    <th>IP Address</th>
                    <th>Timestamp</th>
                </tr>
            </thead>
            <tbody>
                <?php if (!$auditAvailable): ?>
                    <tr>
                        <td colspan="4" class="text-muted text-center py-3">Audit history table is not initialized yet. Run <code>database/migrate.php</code> to enable detailed security logs.</td>
                    </tr>
                <?php elseif (empty($logs)): ?>
                    <tr>
                        <td colspan="4" class="text-muted text-center py-3">No recent security activity recorded.</td>
                    </tr>
                <?php else: ?>
                    <?php foreach ($logs as $log): ?>
                        <tr>
                            <td class="font-mono fw-semibold"><?= e($log['action']) ?></td>
                            <td><?= e($log['details']) ?></td>
                            <td class="font-mono text-muted"><?= e($log['ip_address']) ?></td>
                            <td class="text-muted"><?= e(date('M d, Y H:i', strtotime($log['created_at']))) ?></td>
                        </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
</div>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
