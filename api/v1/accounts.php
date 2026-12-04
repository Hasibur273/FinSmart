<?php
/**
 * FinSmart REST API v1 - Customer Accounts Endpoint
 *
 * GET /api/v1/accounts.php
 * Optional query params:
 *   - account_id (or id): positive integer
 *   - status: active | frozen | closed
 *   - account_type: checking | savings | business
 */

declare(strict_types=1);

require_once __DIR__ . '/_bootstrap.php';

api_run(static function (): never {
    api_require_get();
    $pdo  = api_get_db();
    $user = api_require_customer($pdo);

    $rawAccountId = $_GET['account_id'] ?? ($_GET['id'] ?? null);
    $accountId    = $rawAccountId !== null && trim((string)$rawAccountId) !== ''
        ? api_validate_int($rawAccountId, isset($_GET['account_id']) ? 'account_id' : 'id', 1)
        : null;

    $statusFilter = api_validate_enum(
        isset($_GET['status']) ? (string)$_GET['status'] : null,
        'status',
        ['active', 'frozen', 'closed']
    );
    $typeFilter = api_validate_enum(
        isset($_GET['account_type']) ? (string)$_GET['account_type'] : null,
        'account_type',
        ['checking', 'savings', 'business']
    );

    $where  = ['user_id = ?'];
    $params = [(int)$user['id']];

    if ($accountId !== null) {
        $where[]  = 'id = ?';
        $params[] = $accountId;
    }
    if ($statusFilter !== null) {
        $where[]  = 'status = ?';
        $params[] = $statusFilter;
    }
    if ($typeFilter !== null) {
        $where[]  = 'account_type = ?';
        $params[] = $typeFilter;
    }

    $sql = 'SELECT id, account_number, account_type, balance, currency, interest_rate,
                   daily_transfer_limit, approval_status, status, last_interest_date, created_at
            FROM accounts
            WHERE ' . implode(' AND ', $where) . '
            ORDER BY created_at ASC, id ASC';

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $rows = $stmt->fetchAll();

    if ($accountId !== null && empty($rows)) {
        api_error(404, 'ACCOUNT_NOT_FOUND', 'Requested account was not found for your profile.');
    }

    $accounts          = [];
    $totalBalance      = 0.0;
    $availableBalance  = 0.0;
    $activeCount       = 0;
    $lowBalanceCount   = 0;

    foreach ($rows as $row) {
        $formatted = api_format_account($row);
        $accounts[] = $formatted;
        $totalBalance += $formatted['balance'];

        if ($formatted['approval_status'] === 'approved' && $formatted['status'] === 'active') {
            $availableBalance += $formatted['balance'];
            $activeCount++;
        }
        if ($formatted['is_low_balance']) {
            $lowBalanceCount++;
        }
    }

    $totalBalance     = round($totalBalance, 2);
    $availableBalance = round($availableBalance, 2);

    api_json_response([
        'success' => true,
        'data'    => [
            'customer' => api_safe_customer_profile($user),
            'summary'  => [
                'total_accounts'            => count($accounts),
                'active_accounts'           => $activeCount,
                'total_balance'             => $totalBalance,
                'formatted_total_balance'   => format_bdt($totalBalance),
                'available_balance'         => $availableBalance,
                'formatted_available_balance' => format_bdt($availableBalance),
                'low_balance_accounts_count' => $lowBalanceCount,
                'low_balance_threshold'     => LOW_BALANCE_THRESHOLD,
            ],
            'accounts' => $accounts,
        ],
    ], 200);
});
