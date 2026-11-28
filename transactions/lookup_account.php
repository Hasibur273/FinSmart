<?php
/**
 * FinSmart - Authenticated JSON Account Lookup Endpoint
 * Validates recipient accounts using existing users and accounts tables.
 */

declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';

header('Content-Type: application/json; charset=utf-8');

if (!is_logged_in()) {
    http_response_code(401);
    echo json_encode(['found' => false, 'message' => 'Authentication required.']);
    exit;
}

$pdo = getDB();
finsmart_require_healthy_schema($pdo, ['users', 'accounts']);

// Re-verify caller session status against database so suspended/rejected users cannot query directory
$callerStmt = $pdo->prepare(
    'SELECT id, role, approval_status, account_status FROM users WHERE id = ? LIMIT 1'
);
$callerStmt->execute([(int)$_SESSION['user']['id']]);
$caller = $callerStmt->fetch();

if (
    !$caller
    || !in_array($caller['role'], ['customer', 'admin'], true)
    || $caller['approval_status'] !== 'approved'
    || $caller['account_status'] !== 'active'
) {
    http_response_code(403);
    echo json_encode(['found' => false, 'message' => 'Your account is not authorized to perform account lookups.']);
    exit;
}

$accountNumber = strtoupper(trim((string)($_GET['account_number'] ?? '')));
if ($accountNumber === '' || strlen($accountNumber) < 6) {
    echo json_encode(['found' => false, 'message' => 'Enter a valid FinSmart account number.']);
    exit;
}

$stmt = $pdo->prepare(
    'SELECT a.account_number, a.account_type, a.approval_status AS account_approval, a.status,
            u.full_name, u.approval_status AS user_approval, u.account_status
     FROM accounts a
     JOIN users u ON u.id = a.user_id
     WHERE a.account_number = ? LIMIT 1'
);
$stmt->execute([$accountNumber]);
$row = $stmt->fetch();

if (!$row) {
    echo json_encode(['found' => false, 'message' => 'Account number not found in FinSmart.']);
    exit;
}

$isEligible = ($row['account_approval'] === 'approved')
    && ($row['status'] === 'active')
    && ($row['user_approval'] === 'approved')
    && ($row['account_status'] === 'active');

echo json_encode([
    'found'          => true,
    'eligible'       => $isEligible,
    'account_number' => $row['account_number'],
    'account_type'   => ucfirst($row['account_type']),
    'status'         => $isEligible ? 'active' : 'unavailable (' . $row['status'] . ')',
    'holder_name'    => $row['full_name'],
]);
