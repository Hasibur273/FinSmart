<?php
/**
 * FinSmart - Admin Customer Support Inbox
 */

declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
$admin = require_role('admin');
$pdo   = getDB();

$supportAvailable = finsmart_table_exists($pdo, 'support_tickets');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_csrf();
    if (!$supportAvailable) {
        set_flash('warning', 'Support tickets table is not initialized yet. Please run database/migrate.php.');
        redirect('admin/support.php');
    }
    $ticketId = (int)($_POST['ticket_id'] ?? 0);
    $status   = (string)($_POST['status'] ?? 'resolved');
    $reply    = trim((string)($_POST['admin_reply'] ?? ''));

    $tStmt = $pdo->prepare('SELECT user_id, subject FROM support_tickets WHERE id = ? LIMIT 1');
    $tStmt->execute([$ticketId]);
    $ticket = $tStmt->fetch();

    if ($ticket && in_array($status, ['open', 'in_progress', 'resolved'], true)) {
        $pdo->prepare('UPDATE support_tickets SET admin_reply = ?, status = ? WHERE id = ?')
            ->execute([$reply !== '' ? $reply : null, $status, $ticketId]);

        create_notification(
            $pdo,
            (int)$ticket['user_id'],
            'Support Ticket Updated',
            "Your ticket '{$ticket['subject']}' is now marked " . str_replace('_', ' ', $status) . '.',
            'info'
        );
        log_audit($pdo, (int)$admin['id'], 'TICKET_UPDATED', "Updated ticket #{$ticketId} to {$status}");
        set_flash('success', "Ticket #{$ticketId} updated.");
    }
    redirect('admin/support.php');
}

$tickets = [];
if ($supportAvailable) {
    $tickets = $pdo->query(
        'SELECT t.*, u.full_name, u.email
         FROM support_tickets t
         JOIN users u ON u.id = t.user_id
         ORDER BY FIELD(t.status, "open", "in_progress", "resolved"), t.created_at DESC'
    )->fetchAll();
}

$pageTitle  = 'Support Tickets';
$layoutMode = 'portal';
$activeNav  = 'support';
require_once __DIR__ . '/../includes/header.php';
?>

<div class="d-grid gap-4">
    <?php if (!$supportAvailable): ?>
        <div class="card border-0 shadow-sm rounded-4 p-4">
            <div class="alert alert-warning border-0 small mb-0">
                The <code>support_tickets</code> table is not initialized yet. Run <code>database/migrate.php</code> to enable support ticket management.
            </div>
        </div>
    <?php elseif (empty($tickets)): ?>
        <div class="card border-0 shadow-sm rounded-4 p-5 text-center text-muted">No support tickets found.</div>
    <?php else: ?>
        <?php foreach ($tickets as $t): ?>
            <div class="card border-0 shadow-sm rounded-4 p-4">
                <div class="d-flex flex-wrap justify-content-between align-items-start gap-2 mb-2">
                    <div>
                        <span class="badge bg-secondary-subtle text-secondary text-uppercase me-1"><?= e($t['category']) ?></span>
                        <strong class="fs-6"><?= e($t['subject']) ?></strong>
                        <div class="small text-muted mt-1">From: <strong><?= e($t['full_name']) ?></strong> (<?= e($t['email']) ?>) &bull; <?= e(date('M d, Y H:i', strtotime($t['created_at']))) ?></div>
                    </div>
                    <?= status_badge($t['status']) ?>
                </div>
                <p class="small bg-light p-3 rounded-3 border mb-3"><?= e($t['message']) ?></p>

                <form method="POST" class="row g-2 align-items-end">
                    <?= csrf_field() ?>
                    <input type="hidden" name="ticket_id" value="<?= (int)$t['id'] ?>">
                    <div class="col-md-8">
                        <label class="form-label small fw-semibold">Admin Response</label>
                        <textarea class="form-control form-control-sm" name="admin_reply" rows="2" placeholder="Write response to customer..."><?= e($t['admin_reply']) ?></textarea>
                    </div>
                    <div class="col-md-2">
                        <label class="form-label small fw-semibold">Status</label>
                        <select class="form-select form-select-sm" name="status">
                            <option value="open" <?= $t['status'] === 'open' ? 'selected' : '' ?>>Open</option>
                            <option value="in_progress" <?= $t['status'] === 'in_progress' ? 'selected' : '' ?>>In Progress</option>
                            <option value="resolved" <?= $t['status'] === 'resolved' ? 'selected' : '' ?>>Resolved</option>
                        </select>
                    </div>
                    <div class="col-md-2 d-grid">
                        <button type="submit" class="btn btn-sm btn-primary rounded-pill">Save Reply</button>
                    </div>
                </form>
            </div>
        <?php endforeach; ?>
    <?php endif; ?>
</div>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
