<?php
/**
 * FinSmart - Atomic Transaction Processing Engine (Web Form Adapter)
 * Delegates business logic to includes/transaction_engine.php while preserving
 * existing POST, CSRF, flash message, and receipt redirect behavior.
 */

declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/transaction_engine.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    redirect('customer/dashboard.php');
}

$user = require_login();
require_csrf();

$pdo        = getDB();
$action     = (string)($_POST['action'] ?? '');
$returnPath = (string)($_POST['return_to'] ?? 'customer/dashboard.php');
if (str_contains($returnPath, '://') || str_starts_with($returnPath, '//')) {
    $returnPath = 'customer/dashboard.php';
}

$fail = static function (string $message) use ($returnPath): never {
    set_flash('danger', $message);
    redirect($returnPath);
};

try {
    $result = finsmart_execute_transaction($pdo, $user, $action, $_POST);

    if (empty($result['redirect_to_receipt'])) {
        set_flash('success', (string)($result['flash_message'] ?? 'Transaction completed successfully.'));
        redirect($returnPath);
    }

    $ref              = (string)$result['reference_no'];
    $lowBalanceNotice = (string)($result['low_balance_notice'] ?? '');

    if ($lowBalanceNotice !== '') {
        set_flash('danger', "Transaction completed (Ref: {$ref})." . $lowBalanceNotice);
    } else {
        set_flash('success', "Transaction completed successfully! Reference: {$ref}");
    }
    redirect('receipts/view.php?ref=' . urlencode($ref));
} catch (Throwable $e) {
    $fail($e->getMessage());
}
