<?php
/**
 * FinSmart - Admin Global Transaction Ledger & Safe Reversal
 * Uses canonical finsmart_db.transactions columns (account_id, related_account_id, user_id, balance_before, balance_after).
 */

declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
$admin = require_role('admin');
$pdo   = getDB();

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'reverse_txn') {
    require_csrf();
    $txnId = (int)($_POST['transaction_id'] ?? 0);

    try {
        $pdo->beginTransaction();
        $stmt = $pdo->prepare('SELECT * FROM transactions WHERE id = ? FOR UPDATE');
        $stmt->execute([$txnId]);
        $txn = $stmt->fetch();

        if (!$txn || $txn['status'] !== 'completed' || $txn['transaction_type'] !== 'transfer') {
            throw new RuntimeException('Only completed outgoing transfers can be reversed.');
        }

        $fromId = (int)$txn['account_id'];
        $toId   = (int)($txn['related_account_id'] ?? 0);
        $amount = round((float)$txn['amount'], 2);

        if ($toId <= 0) {
            throw new RuntimeException('Cannot reverse a single-account withdrawal/bill payment with no linked recipient account.');
        }
        if ($fromId === $toId) {
            throw new RuntimeException('Source and destination accounts cannot match.');
        }

        // Lock both accounts in deterministic ID order to avoid deadlocks
        $ids = [$fromId, $toId];
        sort($ids);
        $lock = $pdo->prepare('SELECT * FROM accounts WHERE id = ? FOR UPDATE');
        $accs = [];
        foreach ($ids as $id) {
            $lock->execute([$id]);
            if ($row = $lock->fetch()) {
                $accs[$id] = $row;
            }
        }

        $origSender   = $accs[$fromId] ?? null;
        $origReceiver = $accs[$toId] ?? null;
        if (!$origSender || !$origReceiver) {
            throw new RuntimeException('One or both accounts no longer exist.');
        }
        if ((float)$origReceiver['balance'] < $amount) {
            throw new RuntimeException('Receiver account has insufficient funds to reverse this transfer.');
        }

        $recvBefore   = round((float)$origReceiver['balance'], 2);
        $recvAfter    = round($recvBefore - $amount, 2);
        $senderBefore = round((float)$origSender['balance'], 2);
        $senderAfter  = round($senderBefore + $amount, 2);

        $upd = $pdo->prepare('UPDATE accounts SET balance = ? WHERE id = ?');
        $upd->execute([$recvAfter, $toId]);
        $upd->execute([$senderAfter, $fromId]);

        // Mark original transfer entry as reversed
        $pdo->prepare("UPDATE transactions SET status = 'reversed' WHERE id = ?")->execute([$txnId]);

        // Record compensating ledger entries using canonical transactions columns & enums
        $revDebitRef  = generate_reference('REV');
        $revCreditRef = generate_reference('RVC');

        $insTxn = $pdo->prepare(
            'INSERT INTO transactions (
                reference_no, account_id, related_account_id, user_id,
                transaction_type, category, amount, fee,
                balance_before, balance_after, description,
                fraud_risk_status, status, created_at
             ) VALUES (?, ?, ?, ?, ?, ?, ?, 0.00, ?, ?, ?, ?, ?, NOW())'
        );

        $insTxn->execute([
            $revDebitRef,
            $toId,
            $fromId,
            (int)$origReceiver['user_id'],
            'transfer',
            'Others',
            $amount,
            $recvBefore,
            $recvAfter,
            "Admin Reversal Debit of {$txn['reference_no']}",
            'low',
            'completed',
        ]);
        $revDebitId = (int)$pdo->lastInsertId();

        $insTxn->execute([
            $revCreditRef,
            $fromId,
            $toId,
            (int)$origSender['user_id'],
            'received',
            'Others',
            $amount,
            $senderBefore,
            $senderAfter,
            "Admin Reversal Refund of {$txn['reference_no']}",
            'low',
            'completed',
        ]);
        $revCreditId = (int)$pdo->lastInsertId();

        create_notification($pdo, (int)$origSender['user_id'], 'Transfer Reversed', format_bdt($amount) . " returned to {$origSender['account_number']} (Ref: {$revCreditRef}).", 'info');
        create_notification($pdo, (int)$origReceiver['user_id'], 'Transfer Reversed', format_bdt($amount) . " reversed from {$origReceiver['account_number']} (Ref: {$revDebitRef}).", 'warning');

        evaluate_low_balance_alert($pdo, (int)$origReceiver['user_id'], $origReceiver['account_number'], $recvAfter, $revDebitId);
        evaluate_low_balance_alert($pdo, (int)$origSender['user_id'], $origSender['account_number'], $senderAfter, $revCreditId);

        log_audit($pdo, (int)$admin['id'], 'TXN_REVERSED', "Reversed {$txn['reference_no']} via {$revDebitRef} / {$revCreditRef}");

        $pdo->commit();
        set_flash('success', "Transfer {$txn['reference_no']} reversed cleanly ({$revCreditRef}).");
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        set_flash('danger', $e->getMessage());
    }
    redirect('admin/transactions.php');
}

$search   = trim((string)($_GET['q'] ?? ''));
$type     = trim((string)($_GET['type'] ?? ''));
$dateFrom = trim((string)($_GET['date_from'] ?? ''));
$dateTo   = trim((string)($_GET['date_to'] ?? ''));

$where  = [];
$params = [];
if ($search !== '') {
    $where[] = '(t.reference_no LIKE ? OR t.description LIKE ? OR a.account_number LIKE ? OR ra.account_number LIKE ? OR pu.full_name LIKE ?)';
    $like = '%' . $search . '%';
    array_push($params, $like, $like, $like, $like, $like);
}
if (in_array($type, ['deposit', 'transfer', 'received'], true)) {
    $where[]  = 't.transaction_type = ?';
    $params[] = $type;
} else {
    $type = '';
}
if ($dateFrom !== '') {
    $where[]  = 'DATE(t.created_at) >= ?';
    $params[] = $dateFrom;
}
if ($dateTo !== '') {
    $where[]  = 'DATE(t.created_at) <= ?';
    $params[] = $dateTo;
}

$whereSql = empty($where) ? '' : 'WHERE ' . implode(' AND ', $where);
$stmt = $pdo->prepare(
    "SELECT t.*,
            a.account_number AS primary_acc, pu.full_name AS primary_user,
            ra.account_number AS related_acc, ru.full_name AS related_user
     FROM transactions t
     JOIN accounts a ON a.id = t.account_id
     JOIN users pu ON pu.id = a.user_id
     LEFT JOIN accounts ra ON ra.id = t.related_account_id
     LEFT JOIN users ru ON ru.id = ra.user_id
     {$whereSql}
     ORDER BY t.created_at DESC, t.id DESC
     LIMIT 100"
);
$stmt->execute($params);
$transactions = $stmt->fetchAll();

$exportQuery = http_build_query(['q' => $search, 'type' => $type, 'date_from' => $dateFrom, 'date_to' => $dateTo]);

$pageTitle  = 'Global Ledger';
$layoutMode = 'portal';
$activeNav  = 'transactions';
require_once __DIR__ . '/../includes/header.php';
?>

<div class="card border-0 shadow-sm rounded-4 p-4 mb-4">
    <form method="GET" class="row g-3 align-items-end">
        <div class="col-md-4">
            <label class="form-label small fw-semibold">Search Reference / Account / Memo</label>
            <input type="text" class="form-control form-control-sm" name="q" value="<?= e($search) ?>" placeholder="TXN..., FS..., Customer, Memo...">
        </div>
        <div class="col-md-2">
            <label class="form-label small fw-semibold">Type</label>
            <select class="form-select form-select-sm" name="type">
                <option value="">All Types</option>
                <?php foreach (['deposit', 'transfer', 'received'] as $t): ?>
                    <option value="<?= e($t) ?>" <?= $type === $t ? 'selected' : '' ?>><?= e(format_txn_type($t)) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="col-md-2">
            <label class="form-label small fw-semibold">From</label>
            <input type="date" class="form-control form-control-sm" name="date_from" value="<?= e($dateFrom) ?>">
        </div>
        <div class="col-md-2">
            <label class="form-label small fw-semibold">To</label>
            <input type="date" class="form-control form-control-sm" name="date_to" value="<?= e($dateTo) ?>">
        </div>
        <div class="col-md-2 d-flex gap-2">
            <button type="submit" class="btn btn-sm btn-primary flex-grow-1">Filter</button>
            <a href="<?= e(base_url('transactions/export_csv.php?' . $exportQuery)) ?>" class="btn btn-sm btn-outline-success" title="Export CSV"><i class="bi bi-download"></i></a>
        </div>
    </form>
</div>

<div class="card border-0 shadow-sm rounded-4 p-4">
    <div class="table-responsive">
        <table class="table table-hover align-middle mb-0 small" id="adminGlobalLedgerTable">
            <thead class="table-light text-muted text-uppercase">
                <tr>
                    <th>Reference</th>
                    <th>Type &amp; Memo</th>
                    <th>From &rarr; To</th>
                    <th>Date</th>
                    <th class="text-end">Amount</th>
                    <th>Risk / Status</th>
                    <th class="text-end">Actions</th>
                </tr>
            </thead>
            <tbody>
                <?php if (empty($transactions)): ?>
                    <tr>
                        <td colspan="7" class="text-center text-muted py-4">No transactions matched your filters.</td>
                    </tr>
                <?php else: ?>
                    <?php foreach ($transactions as $t): ?>
                        <?php
                        if ($t['transaction_type'] === 'deposit') {
                            $fromDisplay = 'EXTERNAL';
                            $toDisplay   = $t['primary_acc'];
                        } elseif ($t['transaction_type'] === 'received') {
                            $fromDisplay = $t['related_acc'] ?? 'EXTERNAL';
                            $toDisplay   = $t['primary_acc'];
                        } else {
                            $fromDisplay = $t['primary_acc'];
                            $toDisplay   = $t['related_acc'] ?? 'EXTERNAL';
                        }
                        ?>
                        <tr>
                            <td class="font-mono fw-semibold"><?= e($t['reference_no']) ?></td>
                            <td>
                                <div class="fw-semibold">
                                    <?= e(format_txn_type($t['transaction_type'])) ?>
                                    <span class="badge bg-light text-dark border ms-1"><?= e($t['category']) ?></span>
                                </div>
                                <div class="text-muted" style="font-size: 0.78rem;"><?= e($t['description'] ?: '—') ?></div>
                            </td>
                            <td class="font-mono"><?= e($fromDisplay) ?> &rarr; <?= e($toDisplay) ?></td>
                            <td class="text-muted"><?= e(date('M d, Y H:i', strtotime($t['created_at']))) ?></td>
                            <td class="text-end fw-bold"><?= e(format_bdt($t['amount'])) ?></td>
                            <td>
                                <div class="d-flex flex-column gap-1 align-items-start">
                                    <?= status_badge($t['status']) ?>
                                    <?= fraud_status_badge($t['fraud_risk_status']) ?>
                                </div>
                            </td>
                            <td class="text-end">
                                <div class="d-inline-flex gap-1">
                                    <a href="<?= e(base_url('receipts/view.php?ref=' . urlencode($t['reference_no']))) ?>" class="btn btn-sm btn-outline-secondary py-0 px-2">Receipt</a>
                                    <?php if ($t['transaction_type'] === 'transfer' && $t['status'] === 'completed' && !empty($t['related_account_id'])): ?>
                                        <form method="POST" class="m-0 needs-confirm" data-confirm="Reverse transfer <?= e($t['reference_no']) ?>?">
                                            <?= csrf_field() ?>
                                            <input type="hidden" name="action" value="reverse_txn">
                                            <input type="hidden" name="transaction_id" value="<?= (int)$t['id'] ?>">
                                            <button type="submit" class="btn btn-sm btn-outline-danger py-0 px-2">Reverse</button>
                                        </form>
                                    <?php endif; ?>
                                </div>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
</div>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
