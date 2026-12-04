<?php
/**
 * FinSmart - Customer Support Tickets & Notifications Center
 */

declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
$user = require_role('customer');
$pdo  = getDB();

$supportAvailable = finsmart_table_exists($pdo, 'support_tickets');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_csrf();
    $action = (string)($_POST['action'] ?? '');

    if ($action === 'create_ticket') {
        if (!$supportAvailable) {
            set_flash('warning', 'Support tickets module is not initialized yet. Please run database/migrate.php.');
            redirect('customer/support.php');
        }
        $subject  = trim((string)($_POST['subject'] ?? ''));
        $category = (string)($_POST['category'] ?? 'general');
        $message  = trim((string)($_POST['message'] ?? ''));

        if ($subject === '' || $message === '') {
            set_flash('danger', 'Please fill out both subject and message.');
        } else {
            $pdo->prepare('INSERT INTO support_tickets (user_id, subject, category, message) VALUES (?, ?, ?, ?)')
                ->execute([$user['id'], $subject, $category, $message]);
            log_audit($pdo, (int)$user['id'], 'TICKET_CREATED', 'Submitted support ticket: ' . $subject);
            set_flash('success', 'Support ticket submitted. Our team will respond shortly.');
        }
        redirect('customer/support.php');
    } elseif ($action === 'mark_all_read') {
        $pdo->prepare('UPDATE notifications SET is_read = 1 WHERE user_id = ?')->execute([$user['id']]);
        set_flash('info', 'All notifications marked as read.');
        redirect('customer/support.php#notifications');
    }
}

$tickets = [];
if ($supportAvailable) {
    $tktStmt = $pdo->prepare('SELECT * FROM support_tickets WHERE user_id = ? ORDER BY created_at DESC');
    $tktStmt->execute([$user['id']]);
    $tickets = $tktStmt->fetchAll();
}

$notifStmt = $pdo->prepare('SELECT * FROM notifications WHERE user_id = ? ORDER BY created_at DESC LIMIT 25');
$notifStmt->execute([$user['id']]);
$notifications = $notifStmt->fetchAll();

$pageTitle  = 'Support & Notifications';
$layoutMode = 'portal';
$activeNav  = 'support';
require_once __DIR__ . '/../includes/header.php';
?>

<div class="row g-4 mb-4">
    <div class="col-lg-7">
        <div class="card border-0 shadow-sm rounded-4 p-4 h-100">
            <h5 class="fw-bold mb-3">My Support Tickets</h5>
            <div id="supportTicketsContainer">
            <?php if (!$supportAvailable): ?>
                <div class="alert alert-warning border-0 small mb-0">Support tickets table is not initialized yet. Run <code>database/migrate.php</code> to enable support tickets.</div>
            <?php elseif (empty($tickets)): ?>
                <p class="text-muted small mb-0" id="supportTicketsEmpty">No support inquiries submitted yet.</p>
            <?php else: ?>
                <div class="d-grid gap-3" id="supportTicketsList">
                    <?php foreach ($tickets as $t): ?>
                        <div class="p-3 rounded-4 border bg-light" data-ticket-id="<?= (int)$t['id'] ?>">
                            <div class="d-flex justify-content-between align-items-start gap-2 mb-2">
                                <div>
                                    <span class="badge bg-secondary-subtle text-secondary text-uppercase me-1"><?= e($t['category']) ?></span>
                                    <strong class="text-dark"><?= e($t['subject']) ?></strong>
                                </div>
                                <?= status_badge($t['status']) ?>
                            </div>
                            <p class="small text-muted mb-2"><?= e($t['message']) ?></p>
                            <?php if (!empty($t['admin_reply'])): ?>
                                <div class="p-3 rounded-3 bg-white border-start border-primary border-4 small">
                                    <strong class="text-primary d-block mb-1">FinSmart Support Reply:</strong>
                                    <?= e($t['admin_reply']) ?>
                                </div>
                            <?php endif; ?>
                            <div class="text-muted mt-2" style="font-size: 0.72rem;">Opened <?= e(date('M d, Y H:i', strtotime($t['created_at']))) ?></div>
                        </div>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
            </div>
        </div>
    </div>

    <div class="col-lg-5">
        <div class="card border-0 shadow-sm rounded-4 p-4">
            <h5 class="fw-bold mb-3">Submit a Support Request</h5>
            <div id="supportTicketFeedback" class="d-none mb-3" role="alert"></div>
            <form method="POST" id="supportTicketForm">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="create_ticket">
                <div class="mb-3">
                    <label class="form-label small fw-semibold">Topic</label>
                    <select class="form-select" name="category">
                        <option value="account">Account &amp; Limits</option>
                        <option value="transaction">Transaction Inquiry</option>
                        <option value="loan">Loans &amp; Underwriting</option>
                        <option value="security">Security &amp; Access</option>
                        <option value="general">General Question</option>
                    </select>
                </div>
                <div class="mb-3">
                    <label class="form-label small fw-semibold">Subject</label>
                    <input type="text" class="form-control" name="subject" maxlength="150" placeholder="Brief summary of your request" required>
                </div>
                <div class="mb-4">
                    <label class="form-label small fw-semibold">Message</label>
                    <textarea class="form-control" name="message" rows="4" placeholder="Describe how we can help..." required></textarea>
                </div>
                <button type="submit" class="btn btn-primary w-100 rounded-pill fw-semibold">Submit Ticket</button>
            </form>
        </div>
    </div>
</div>

<!-- Notifications Feed -->
<div id="notifications" class="card border-0 shadow-sm rounded-4 p-4">
    <div class="d-flex justify-content-between align-items-center mb-3">
        <h5 class="fw-bold mb-0">Notification History</h5>
        <form method="POST" class="m-0" id="markAllNotificationsForm">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="mark_all_read">
            <button type="submit" class="btn btn-sm btn-outline-primary rounded-pill px-3">Mark All Read</button>
        </form>
    </div>
    <div id="notificationsApiFeedback" class="d-none mb-3" role="alert"></div>
    <div id="supportNotificationsContainer">
    <?php if (empty($notifications)): ?>
        <p class="text-muted small mb-0">No notifications yet.</p>
    <?php else: ?>
        <div class="list-group list-group-flush" id="supportNotificationsList">
            <?php foreach ($notifications as $n): ?>
                <div class="list-group-item px-0 py-3 d-flex justify-content-between align-items-start gap-3"
                     data-notification-id="<?= (int)$n['id'] ?>"
                     data-is-read="<?= (int)$n['is_read'] ?>">
                    <div>
                        <div class="fw-semibold small text-dark">
                            <?php if (!$n['is_read']): ?><span class="badge bg-primary me-1 notif-new-badge">New</span><?php endif; ?>
                            <?= e($n['title']) ?>
                        </div>
                        <div class="text-muted small mt-1"><?= e($n['message']) ?></div>
                    </div>
                    <div class="d-flex align-items-center gap-2 text-nowrap">
                        <?php if (!$n['is_read']): ?>
                            <button type="button" class="btn btn-sm btn-outline-secondary rounded-pill px-2 py-0 btn-mark-notif-read d-none" data-notification-id="<?= (int)$n['id'] ?>">Mark Read</button>
                        <?php endif; ?>
                        <span class="text-muted small"><?= e(date('M d, H:i', strtotime($n['created_at']))) ?></span>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>
    </div>
</div>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
