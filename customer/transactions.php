<?php
/**
 * FinSmart - Customer Transaction History, Details & Printable Receipt Access
 */

declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
$user = require_role('customer');
$pdo  = getDB();

$acctStmt = $pdo->prepare('SELECT * FROM accounts WHERE user_id = ? ORDER BY id ASC');
$acctStmt->execute([$user['id']]);
$accounts = $acctStmt->fetchAll();

$filterAccount = (int)($_GET['account_id'] ?? 0);
$filterType    = trim((string)($_GET['type'] ?? ''));
$filterStatus  = trim((string)($_GET['status'] ?? ''));
$search        = trim((string)($_GET['q'] ?? ''));
$dateFrom      = trim((string)($_GET['date_from'] ?? ''));
$dateTo        = trim((string)($_GET['date_to'] ?? ''));
$page          = max(1, (int)($_GET['page'] ?? 1));
$perPage       = 15;

$where  = ['t.user_id = ?'];
$params = [(int)$user['id']];

if ($filterAccount > 0) {
    $where[]  = 't.account_id = ?';
    $params[] = $filterAccount;
}
if (in_array($filterType, ['deposit', 'transfer', 'received'], true)) {
    $where[]  = 't.transaction_type = ?';
    $params[] = $filterType;
}
if (in_array($filterStatus, ['completed', 'pending', 'failed', 'reversed'], true)) {
    $where[]  = 't.status = ?';
    $params[] = $filterStatus;
}
if ($search !== '') {
    $cleanId = ltrim($search, '#');
    if (ctype_digit($cleanId)) {
        $where[] = '(t.id = ? OR t.reference_no LIKE ? OR t.description LIKE ? OR t.category LIKE ?)';
        $like    = '%' . $search . '%';
        array_push($params, (int)$cleanId, $like, $like, $like);
    } else {
        $where[] = '(t.reference_no LIKE ? OR t.description LIKE ? OR t.category LIKE ?)';
        $like    = '%' . $search . '%';
        array_push($params, $like, $like, $like);
    }
}
if ($dateFrom !== '') {
    $where[]  = 'DATE(t.created_at) >= ?';
    $params[] = $dateFrom;
}
if ($dateTo !== '') {
    $where[]  = 'DATE(t.created_at) <= ?';
    $params[] = $dateTo;
}

$whereSql = 'WHERE ' . implode(' AND ', $where);

$countStmt = $pdo->prepare("SELECT COUNT(*) FROM transactions t {$whereSql}");
$countStmt->execute($params);
$totalRows  = (int)$countStmt->fetchColumn();
$totalPages = max(1, (int)ceil($totalRows / $perPage));
$offset     = ($page - 1) * $perPage;

$sql = "SELECT t.*,
               a.account_number AS primary_acc, pu.full_name AS primary_name,
               ra.account_number AS related_acc, ru.full_name AS related_name
        FROM transactions t
        JOIN accounts a ON a.id = t.account_id
        JOIN users pu ON pu.id = a.user_id
        LEFT JOIN accounts ra ON ra.id = t.related_account_id
        LEFT JOIN users ru ON ru.id = ra.user_id
        {$whereSql}
        ORDER BY t.created_at DESC, t.id DESC
        LIMIT {$perPage} OFFSET {$offset}";
$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$transactions = $stmt->fetchAll();

$exportQuery = http_build_query([
    'account_id' => $filterAccount ?: '',
    'type'       => $filterType,
    'status'     => $filterStatus,
    'q'          => $search,
    'date_from'  => $dateFrom,
    'date_to'    => $dateTo,
]);

$pageTitle  = 'Transaction History';
$layoutMode = 'portal';
$activeNav  = 'transactions';
require_once __DIR__ . '/../includes/header.php';
?>

<div id="transactionsSectionRoot" data-customer-name="<?= e($user['full_name']) ?>" data-current-page="<?= (int)$page ?>">
<div id="transactionsApiFeedback" class="d-none" role="status" aria-live="polite"></div>

<div class="card border-0 shadow-sm rounded-4 p-4 mb-4">
    <form method="GET" class="row g-2 g-md-3 align-items-end" id="txnFilterForm">
        <div class="col-md-3">
            <label class="form-label small fw-semibold">Search Transaction ID / Ref</label>
            <input type="text" class="form-control form-control-sm" id="txnFilterQuery" name="q" value="<?= e($search) ?>" placeholder="#ID, TXN..., DEP..., memo...">
        </div>
        <div class="col-6 col-md-2">
            <label class="form-label small fw-semibold">Account</label>
            <select class="form-select form-select-sm" id="txnFilterAccount" name="account_id">
                <option value="">All Accounts</option>
                <?php foreach ($accounts as $acc): ?>
                    <option value="<?= (int)$acc['id'] ?>" <?= $filterAccount === (int)$acc['id'] ? 'selected' : '' ?>>
                        <?= e($acc['account_number']) ?>
                    </option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="col-6 col-md-2">
            <label class="form-label small fw-semibold">Type</label>
            <select class="form-select form-select-sm" id="txnFilterType" name="type">
                <option value="">All Types</option>
                <?php foreach (['deposit', 'transfer', 'received'] as $t): ?>
                    <option value="<?= e($t) ?>" <?= $filterType === $t ? 'selected' : '' ?>><?= e(format_txn_type($t)) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="col-6 col-md-2">
            <label class="form-label small fw-semibold">Status</label>
            <select class="form-select form-select-sm" id="txnFilterStatus" name="status">
                <option value="">All Statuses</option>
                <?php foreach (['completed', 'pending', 'failed', 'reversed'] as $st): ?>
                    <option value="<?= e($st) ?>" <?= $filterStatus === $st ? 'selected' : '' ?>><?= e(ucfirst($st)) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="col-6 col-md-1">
            <label class="form-label small fw-semibold">From</label>
            <input type="date" class="form-control form-control-sm" id="txnFilterDateFrom" name="date_from" value="<?= e($dateFrom) ?>">
        </div>
        <div class="col-6 col-md-1">
            <label class="form-label small fw-semibold">To</label>
            <input type="date" class="form-control form-control-sm" id="txnFilterDateTo" name="date_to" value="<?= e($dateTo) ?>">
        </div>
        <div class="col-6 col-md-1 d-grid">
            <button type="submit" class="btn btn-primary btn-sm">Filter</button>
        </div>
    </form>
</div>

<div class="card border-0 shadow-sm rounded-4 p-4">
    <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
        <div class="small text-muted" id="txnCountSummary">Showing <strong><?= count($transactions) ?></strong> of <strong><?= $totalRows ?></strong> transaction(s) &bull; Click any row for full details</div>
        <div class="d-flex gap-2">
            <a href="<?= e(base_url('customer/transactions.php')) ?>" id="txnResetBtn" class="btn btn-sm btn-light border rounded-pill px-3">Reset</a>
            <a href="<?= e(base_url('transactions/export_csv.php?' . $exportQuery)) ?>" id="txnExportCsvLink" class="btn btn-sm btn-outline-success rounded-pill px-3">
                <i class="bi bi-download me-1"></i> Export CSV
            </a>
        </div>
    </div>

    <div class="table-responsive">
        <table class="table table-hover align-middle mb-0" id="transactionHistoryTable">
            <thead class="table-light small text-muted text-uppercase">
                <tr>
                    <th>Transaction ID</th>
                    <th>Date</th>
                    <th>Type</th>
                    <th>Sender</th>
                    <th>Receiver</th>
                    <th>Category</th>
                    <th class="text-end">Amount</th>
                    <th>Status</th>
                    <th class="text-end">Actions</th>
                </tr>
            </thead>
            <tbody class="small" id="txnHistoryTbody">
                <?php if (empty($transactions)): ?>
                    <tr><td colspan="9" class="text-center text-muted py-4">No matching transactions found.</td></tr>
                <?php else: ?>
                    <?php foreach ($transactions as $t): ?>
                        <?php
                        $isCredit = in_array($t['transaction_type'], ['deposit', 'received'], true);
                        if ($t['transaction_type'] === 'deposit') {
                            $senderLabel   = 'FinSmart / Deposit';
                            $receiverLabel = $t['primary_name'] . ' (' . $t['primary_acc'] . ')';
                        } elseif ($t['transaction_type'] === 'received') {
                            $senderLabel   = $t['related_name'] ? ($t['related_name'] . ' (' . $t['related_acc'] . ')') : 'External Account';
                            $receiverLabel = $t['primary_name'] . ' (' . $t['primary_acc'] . ')';
                        } else {
                            $senderLabel   = $t['primary_name'] . ' (' . $t['primary_acc'] . ')';
                            $receiverLabel = $t['related_name'] ? ($t['related_name'] . ' (' . $t['related_acc'] . ')') : 'External / Withdrawal';
                        }

                        $detailPayload = [
                            'id'             => (int)$t['id'],
                            'reference_no'   => $t['reference_no'],
                            'date'           => date('M d, Y H:i:s', strtotime($t['created_at'])),
                            'type'           => format_txn_type($t['transaction_type']),
                            'category'       => $t['category'],
                            'sender'         => $senderLabel,
                            'receiver'       => $receiverLabel,
                            'amount'         => format_bdt($t['amount']),
                            'balance_before' => format_bdt($t['balance_before']),
                            'balance_after'  => format_bdt($t['balance_after']),
                            'status'         => ucfirst($t['status']),
                            'fraud_status'   => fraud_status_label($t['fraud_risk_status']),
                            'description'    => $t['description'] ?: '—',
                            'receipt_url'    => base_url('receipts/view.php?ref=' . urlencode($t['reference_no'])),
                        ];
                        ?>
                        <tr class="txn-clickable-row" style="cursor: pointer;"
                            data-txn="<?= e(json_encode($detailPayload, JSON_UNESCAPED_UNICODE)) ?>">
                            <td>
                                <div class="font-mono fw-semibold text-primary">#<?= (int)$t['id'] ?></div>
                                <div class="font-mono text-muted" style="font-size: 0.72rem;"><?= e($t['reference_no']) ?></div>
                            </td>
                            <td class="text-muted text-nowrap"><?= e(date('M d, Y H:i', strtotime($t['created_at']))) ?></td>
                            <td>
                                <div class="fw-semibold text-dark"><?= e(format_txn_type($t['transaction_type'])) ?></div>
                                <div class="text-muted text-truncate" style="max-width: 160px; font-size: 0.75rem;"><?= e($t['description'] ?: '—') ?></div>
                            </td>
                            <td><?= e($senderLabel) ?></td>
                            <td><?= e($receiverLabel) ?></td>
                            <td><span class="badge bg-light text-dark border"><?= e($t['category']) ?></span></td>
                            <td class="text-end fw-bold text-nowrap <?= $isCredit ? 'text-success' : 'text-danger' ?>">
                                <?= $isCredit ? '+' : '-' ?><?= e(format_bdt($t['amount'])) ?>
                            </td>
                            <td><?= status_badge($t['status']) ?></td>
                            <td class="text-end text-nowrap" onclick="event.stopPropagation();">
                                <button type="button" class="btn btn-sm btn-light border rounded-pill px-2 py-0 me-1 btn-txn-details"
                                        data-txn="<?= e(json_encode($detailPayload, JSON_UNESCAPED_UNICODE)) ?>">
                                    Details
                                </button>
                                <a href="<?= e(base_url('receipts/view.php?ref=' . urlencode($t['reference_no']))) ?>" class="btn btn-sm btn-outline-primary rounded-pill px-2 py-0">
                                    Receipt
                                </a>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
            </tbody>
        </table>
    </div>

    <div id="txnPaginationWrapper">
    <?php if ($totalPages > 1): ?>
        <nav class="mt-4">
            <ul class="pagination pagination-sm justify-content-center mb-0">
                <?php for ($p = 1; $p <= $totalPages; $p++): ?>
                    <?php $q = http_build_query(array_merge($_GET, ['page' => $p])); ?>
                    <li class="page-item <?= $p === $page ? 'active' : '' ?>">
                        <a class="page-link" href="?<?= e($q) ?>" data-page="<?= $p ?>"><?= $p ?></a>
                    </li>
                <?php endfor; ?>
            </ul>
        </nav>
    <?php endif; ?>
    </div>
</div>
</div>

<!-- Transaction Details Modal -->
<div class="modal fade" id="txnDetailsModal" tabindex="-1" aria-labelledby="txnDetailsModalLabel" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content border-0 shadow-lg rounded-4">
            <div class="modal-header border-bottom">
                <div>
                    <h5 class="modal-title fw-bold" id="txnDetailsModalLabel">Transaction Details</h5>
                    <div class="font-mono small text-muted" id="modalTxnRef">—</div>
                </div>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body small">
                <div class="text-center p-3 rounded-3 bg-light mb-3">
                    <div class="text-muted text-uppercase" style="font-size: 0.72rem;" id="modalTxnType">Transaction</div>
                    <div class="h3 fw-extrabold text-dark mb-1" id="modalTxnAmount">—</div>
                    <div class="text-muted" id="modalTxnDate">—</div>
                </div>
                <div class="row g-2">
                    <div class="col-6"><span class="text-muted d-block">Transaction ID</span><strong class="font-mono" id="modalTxnId">—</strong></div>
                    <div class="col-6"><span class="text-muted d-block">Status</span><strong id="modalTxnStatus">—</strong></div>
                    <div class="col-6"><span class="text-muted d-block">Category</span><strong id="modalTxnCategory">—</strong></div>
                    <div class="col-6"><span class="text-muted d-block">Fraud Status</span><strong id="modalTxnFraud">—</strong></div>
                    <div class="col-12 border-top pt-2 mt-2"><span class="text-muted d-block">Sender</span><strong id="modalTxnSender">—</strong></div>
                    <div class="col-12"><span class="text-muted d-block">Receiver</span><strong id="modalTxnReceiver">—</strong></div>
                    <div class="col-6 border-top pt-2 mt-2"><span class="text-muted d-block">Balance Before</span><strong id="modalTxnBalBefore">—</strong></div>
                    <div class="col-6 border-top pt-2 mt-2"><span class="text-muted d-block">Balance After</span><strong class="text-success" id="modalTxnBalAfter">—</strong></div>
                    <div class="col-12 border-top pt-2 mt-2"><span class="text-muted d-block">Description</span><span id="modalTxnDesc">—</span></div>
                </div>
            </div>
            <div class="modal-footer border-top">
                <button type="button" class="btn btn-light border rounded-pill px-3" data-bs-dismiss="modal">Close</button>
                <a href="#" id="modalReceiptLink" class="btn btn-primary rounded-pill px-4">
                    <i class="bi bi-printer me-1"></i> View / Print Receipt
                </a>
            </div>
        </div>
    </div>
</div>

<script>
document.addEventListener('DOMContentLoaded', () => {
    const modalEl = document.getElementById('txnDetailsModal');
    if (!modalEl || !window.bootstrap) return;
    const modal = new bootstrap.Modal(modalEl);

    const openDetails = (raw) => {
        if (!raw) return;
        const d = JSON.parse(raw);
        document.getElementById('modalTxnId').textContent = '#' + d.id + ' (' + d.reference_no + ')';
        document.getElementById('modalTxnRef').textContent = d.reference_no;
        document.getElementById('modalTxnDate').textContent = d.date;
        document.getElementById('modalTxnType').textContent = d.type;
        document.getElementById('modalTxnAmount').textContent = d.amount;
        document.getElementById('modalTxnStatus').textContent = d.status;
        document.getElementById('modalTxnCategory').textContent = d.category;
        document.getElementById('modalTxnFraud').textContent = d.fraud_status;
        document.getElementById('modalTxnSender').textContent = d.sender;
        document.getElementById('modalTxnReceiver').textContent = d.receiver;
        document.getElementById('modalTxnBalBefore').textContent = d.balance_before;
        document.getElementById('modalTxnBalAfter').textContent = d.balance_after;
        document.getElementById('modalTxnDesc').textContent = d.description;
        document.getElementById('modalReceiptLink').setAttribute('href', d.receipt_url);
        modal.show();
    };

    document.querySelectorAll('.txn-clickable-row, .btn-txn-details').forEach((el) => {
        el.addEventListener('click', () => openDetails(el.getAttribute('data-txn')));
    });
});
</script>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
