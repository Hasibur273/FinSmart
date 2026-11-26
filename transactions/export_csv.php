<?php
/**
 * FinSmart - CSV Transaction Statement Exporter
 */

declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';

$user = require_login();
$pdo  = getDB();

$accountId = (int)($_GET['account_id'] ?? 0);
$type      = trim((string)($_GET['type'] ?? ''));
$status    = trim((string)($_GET['status'] ?? ''));
$search    = trim((string)($_GET['q'] ?? ''));
$dateFrom  = trim((string)($_GET['date_from'] ?? ''));
$dateTo    = trim((string)($_GET['date_to'] ?? ''));

$where  = [];
$params = [];

if ($user['role'] !== 'admin') {
    $where[]  = 't.user_id = ?';
    $params[] = (int)$user['id'];
}

if ($accountId > 0) {
    $where[]  = 't.account_id = ?';
    $params[] = $accountId;
}

if (in_array($type, ['deposit', 'transfer', 'received'], true)) {
    $where[]  = 't.transaction_type = ?';
    $params[] = $type;
}

if (in_array($status, ['completed', 'pending', 'failed', 'reversed'], true)) {
    $where[]  = 't.status = ?';
    $params[] = $status;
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

$whereSql = empty($where) ? '' : 'WHERE ' . implode(' AND ', $where);

$sql = "SELECT t.reference_no, t.created_at, t.transaction_type, t.category, t.amount, t.fee,
               t.balance_before, t.balance_after, t.status, t.description,
               a.account_number AS primary_account, ra.account_number AS related_account
        FROM transactions t
        JOIN accounts a ON a.id = t.account_id
        LEFT JOIN accounts ra ON ra.id = t.related_account_id
        {$whereSql}
        ORDER BY t.created_at DESC
        LIMIT 2000";

$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$rows = $stmt->fetchAll();

$filename = 'finsmart_statement_' . date('Ymd_His') . '.csv';
header('Content-Type: text/csv; charset=utf-8');
header('Content-Disposition: attachment; filename="' . $filename . '"');

$out = fopen('php://output', 'w');
fputcsv($out, ['Reference', 'Date', 'Type', 'Category', 'Account', 'Related Account', 'Amount (BDT)', 'Balance Before', 'Balance After', 'Status', 'Description']);

foreach ($rows as $row) {
    fputcsv($out, [
        $row['reference_no'],
        $row['created_at'],
        $row['transaction_type'],
        $row['category'],
        $row['primary_account'],
        $row['related_account'] ?? 'EXTERNAL',
        number_format((float)$row['amount'], 2, '.', ''),
        number_format((float)$row['balance_before'], 2, '.', ''),
        number_format((float)$row['balance_after'], 2, '.', ''),
        $row['status'],
        $row['description'] ?? '',
    ]);
}

fclose($out);
exit;
