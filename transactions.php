<?php
/**
 * FinSmart REST API v1 - Customer Transactions Endpoint
 *
 * GET /api/v1/transactions.php
 * Optional query params:
 *   - page: positive integer (default 1)
 *   - per_page: integer 1..50 (default 15)
 *   - account_id: positive integer (must belong to logged-in customer)
 *   - type: deposit | transfer | received
 *   - status: completed | pending | failed | reversed
 *   - category: Food | Bills | Education | Shopping | Others
 *   - q: search term (max 100 chars)
 *   - date_from: YYYY-MM-DD
 *   - date_to: YYYY-MM-DD
 */

declare(strict_types=1);

require_once __DIR__ . '/_bootstrap.php';

api_run(static function (): never {
    api_require_get();
    $pdo  = api_get_db();
    $user = api_require_customer($pdo);

    $page    = isset($_GET['page']) && trim((string)$_GET['page']) !== ''
        ? api_validate_int($_GET['page'], 'page', 1, 100000)
        : 1;
    $perPage = isset($_GET['per_page']) && trim((string)$_GET['per_page']) !== ''
        ? api_validate_int($_GET['per_page'], 'per_page', 1, 50)
        : 15;

    $accountId = isset($_GET['account_id']) && trim((string)$_GET['account_id']) !== ''
        ? api_validate_int($_GET['account_id'], 'account_id', 1)
        : null;

    if ($accountId !== null) {
        $ownStmt = $pdo->prepare('SELECT id FROM accounts WHERE id = ? AND user_id = ? LIMIT 1');
        $ownStmt->execute([$accountId, (int)$user['id']]);
        if (!$ownStmt->fetch()) {
            api_error(404, 'ACCOUNT_NOT_FOUND', 'Requested account was not found for your profile.');
        }
    }

    $typeFilter = api_validate_enum(
        isset($_GET['type']) ? (string)$_GET['type'] : null,
        'type',
        ['deposit', 'transfer', 'received']
    );
    $statusFilter = api_validate_enum(
        isset($_GET['status']) ? (string)$_GET['status'] : null,
        'status',
        ['completed', 'pending', 'failed', 'reversed']
    );
    $categoryFilter = api_validate_enum(
        isset($_GET['category']) ? (string)$_GET['category'] : null,
        'category',
        ['Food', 'Bills', 'Education', 'Shopping', 'Others']
    );
    $dateFrom = api_validate_date(isset($_GET['date_from']) ? (string)$_GET['date_from'] : null, 'date_from');
    $dateTo   = api_validate_date(isset($_GET['date_to']) ? (string)$_GET['date_to'] : null, 'date_to');

    if ($dateFrom !== null && $dateTo !== null && $dateFrom > $dateTo) {
        api_error(400, 'INVALID_PARAMETER', "Parameter 'date_from' cannot be later than 'date_to'.");
    }

    $search = trim((string)($_GET['q'] ?? ''));
    if (mb_strlen($search) > 100) {
        api_error(400, 'INVALID_PARAMETER', "Parameter 'q' must not exceed 100 characters.");
    }

    $where  = ['t.user_id = ?'];
    $params = [(int)$user['id']];

    if ($accountId !== null) {
        $where[]  = 't.account_id = ?';
        $params[] = $accountId;
    }
    if ($typeFilter !== null) {
        $where[]  = 't.transaction_type = ?';
        $params[] = $typeFilter;
    }
    if ($statusFilter !== null) {
        $where[]  = 't.status = ?';
        $params[] = $statusFilter;
    }
    if ($categoryFilter !== null) {
        $where[]  = 't.category = ?';
        $params[] = $categoryFilter;
    }
    if ($search !== '') {
        $cleanId = ltrim($search, '#');
        $like    = '%' . $search . '%';
        if (ctype_digit($cleanId)) {
            $where[] = '(t.id = ? OR t.reference_no LIKE ? OR t.description LIKE ? OR t.category LIKE ?)';
            array_push($params, (int)$cleanId, $like, $like, $like);
        } else {
            $where[] = '(t.reference_no LIKE ? OR t.description LIKE ? OR t.category LIKE ?)';
            array_push($params, $like, $like, $like);
        }
    }
    if ($dateFrom !== null) {
        $where[]  = 'DATE(t.created_at) >= ?';
        $params[] = $dateFrom;
    }
    if ($dateTo !== null) {
        $where[]  = 'DATE(t.created_at) <= ?';
        $params[] = $dateTo;
    }

    $whereSql = 'WHERE ' . implode(' AND ', $where);

    $countStmt = $pdo->prepare("SELECT COUNT(*) FROM transactions t {$whereSql}");
    $countStmt->execute($params);
    $totalRecords = (int)$countStmt->fetchColumn();
    $totalPages   = max(1, (int)ceil($totalRecords / $perPage));
    $offset       = ($page - 1) * $perPage;

    $sql = "SELECT t.id, t.reference_no, t.account_id, t.related_account_id, t.transaction_type,
                   t.category, t.amount, t.fee, t.balance_before, t.balance_after,
                   t.description, t.fraud_risk_status, t.status, t.created_at,
                   a.account_number AS primary_acc,
                   ra.account_number AS related_acc,
                   ru.full_name AS related_name
            FROM transactions t
            JOIN accounts a ON a.id = t.account_id
            LEFT JOIN accounts ra ON ra.id = t.related_account_id
            LEFT JOIN users ru ON ru.id = ra.user_id
            {$whereSql}
            ORDER BY t.created_at DESC, t.id DESC
            LIMIT ? OFFSET ?";

    $stmt = $pdo->prepare($sql);
    $idx  = 1;
    foreach ($params as $val) {
        $stmt->bindValue($idx++, $val, is_int($val) ? PDO::PARAM_INT : PDO::PARAM_STR);
    }
    $stmt->bindValue($idx++, $perPage, PDO::PARAM_INT);
    $stmt->bindValue($idx, $offset, PDO::PARAM_INT);
    $stmt->execute();

    $rows = $stmt->fetchAll();
    $items = [];

    foreach ($rows as $t) {
        $amount        = round((float)$t['amount'], 2);
        $fee           = round((float)$t['fee'], 2);
        $balanceBefore = round((float)$t['balance_before'], 2);
        $balanceAfter  = round((float)$t['balance_after'], 2);
        $isCredit      = in_array($t['transaction_type'], ['deposit', 'received'], true);

        $counterparty = null;
        if ($t['related_account_id'] !== null && $t['related_acc'] !== null) {
            $counterparty = [
                'account_number'        => (string)$t['related_acc'],
                'masked_account_number' => mask_account_number((string)$t['related_acc']),
                'holder_name'           => $t['related_name'] !== null ? (string)$t['related_name'] : null,
            ];
        }

        $items[] = [
            'id'                => (int)$t['id'],
            'reference_no'      => (string)$t['reference_no'],
            'account_id'        => (int)$t['account_id'],
            'account_number'    => (string)$t['primary_acc'],
            'transaction_type'  => (string)$t['transaction_type'],
            'type_label'        => format_txn_type((string)$t['transaction_type']),
            'direction'         => $isCredit ? 'credit' : 'debit',
            'category'          => (string)$t['category'],
            'amount'            => $amount,
            'formatted_amount'  => ($isCredit ? '+' : '-') . format_bdt($amount),
            'fee'               => $fee,
            'balance_before'    => $balanceBefore,
            'balance_after'     => $balanceAfter,
            'description'       => $t['description'] !== null ? (string)$t['description'] : null,
            'fraud_risk_status' => (string)$t['fraud_risk_status'],
            'fraud_status_label'=> fraud_status_label((string)$t['fraud_risk_status']),
            'status'            => (string)$t['status'],
            'counterparty'      => $counterparty,
            'created_at'        => (string)$t['created_at'],
        ];
    }

    api_json_response([
        'success' => true,
        'data'    => [
            'transactions' => $items,
            'pagination'   => [
                'page'          => $page,
                'per_page'      => $perPage,
                'total_records' => $totalRecords,
                'total_pages'   => $totalPages,
                'has_next'      => $page < $totalPages,
                'has_prev'      => $page > 1,
            ],
            'filters'      => [
                'account_id' => $accountId,
                'type'       => $typeFilter,
                'status'     => $statusFilter,
                'category'   => $categoryFilter,
                'q'          => $search !== '' ? $search : null,
                'date_from'  => $dateFrom,
                'date_to'    => $dateTo,
            ],
        ],
    ], 200);
});
