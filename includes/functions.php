<?php
/**
 * FinSmart - Core Reusable Helper Functions
 */

declare(strict_types=1);

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/db_health.php';

/**
 * HTML-escape output safely.
 */
function e(?string $value): string
{
    return htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/**
 * Build an absolute URL path relative to the application base URL.
 */
function base_url(string $path = ''): string
{
    $clean = ltrim($path, '/');
    if ($clean === '') {
        return BASE_URL === '' ? '/' : BASE_URL . '/';
    }
    return BASE_URL . '/' . $clean;
}

/**
 * Redirect to a path inside the application and exit.
 */
function redirect(string $path): never
{
    $target = (str_starts_with($path, 'http://') || str_starts_with($path, 'https://'))
        ? $path
        : base_url($path);
    header('Location: ' . $target);
    exit;
}

/**
 * Store a one-time flash alert in the session.
 */
function set_flash(string $type, string $message): void
{
    $_SESSION['flash'] = [
        'type'    => $type, // success, danger, warning, info
        'message' => $message,
    ];
}

/**
 * Retrieve and clear the flash alert from the session.
 */
function get_flash(): ?array
{
    if (!isset($_SESSION['flash'])) {
        return null;
    }
    $flash = $_SESSION['flash'];
    unset($_SESSION['flash']);
    return $flash;
}

/**
 * Generate or return the current session CSRF token.
 */
function csrf_token(): string
{
    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf_token'];
}

/**
 * Render a hidden CSRF input field for HTML forms.
 */
function csrf_field(): string
{
    return '<input type="hidden" name="csrf_token" value="' . e(csrf_token()) . '">';
}

/**
 * Validate a submitted CSRF token.
 */
function verify_csrf(?string $token): bool
{
    if (empty($_SESSION['csrf_token']) || empty($token)) {
        return false;
    }
    return hash_equals($_SESSION['csrf_token'], $token);
}

/**
 * Require valid CSRF token on POST requests, or abort cleanly.
 */
function require_csrf(): void
{
    $token = $_POST['csrf_token'] ?? '';
    if (!verify_csrf($token)) {
        set_flash('danger', 'Security token expired or invalid. Please try again.');
        $referer = $_SERVER['HTTP_REFERER'] ?? base_url('index.php');
        header('Location: ' . $referer);
        exit;
    }
}

/**
 * Format currency amounts consistently.
 */
function format_currency(float|string $amount, string $symbol = APP_CURRENCY_SYMBOL): string
{
    $num = (float)$amount;
    $prefix = $num < 0 ? '-' . $symbol : $symbol;
    return $prefix . number_format(abs($num), 2);
}

/**
 * Format monetary amounts in Bangladeshi Taka (BDT).
 */
function format_bdt(float|string $amount): string
{
    $num = (float)$amount;
    $prefix = $num < 0 ? '-৳' : '৳';
    return $prefix . number_format(abs($num), 2) . ' BDT';
}

/**
 * Determine whether an account balance is below the low-balance threshold (500 BDT).
 */
function is_low_balance(float|string $balance): bool
{
    return round((float)$balance, 2) < LOW_BALANCE_THRESHOLD;
}

/**
 * Check an account's updated balance immediately after a deposit, transfer, or withdrawal.
 * Creates a Low Balance Alert notification if < 500 BDT, or marks prior alerts read if >= 500 BDT.
 */
function evaluate_low_balance_alert(PDO $pdo, int $userId, string $accountNumber, float $updatedBalance, ?int $txnId = null): bool
{
    $isLow = is_low_balance($updatedBalance);

    if ($isLow) {
        $stmt = $pdo->prepare(
            'INSERT INTO notifications (user_id, related_transaction_id, title, message, type)
             VALUES (?, ?, ?, ?, ?)'
        );
        $stmt->execute([
            $userId,
            $txnId,
            'Low Balance Alert',
            'Warning: Your account balance is below 500 BDT. Available balance (' . $accountNumber . '): ' . format_bdt($updatedBalance),
            'danger',
        ]);
    } else {
        $clear = $pdo->prepare(
            "UPDATE notifications
             SET is_read = 1, read_at = NOW()
             WHERE user_id = ? AND title = 'Low Balance Alert' AND is_read = 0 AND message LIKE ?"
        );
        $clear->execute([$userId, '%' . $accountNumber . '%']);
    }

    return $isLow;
}

/**
 * Mask an account number for display (e.g. FS••••1001).
 */
function mask_account_number(string $accountNumber): string
{
    $len = strlen($accountNumber);
    if ($len <= 6) {
        return $accountNumber;
    }
    return substr($accountNumber, 0, 2) . '••••' . substr($accountNumber, -4);
}

/**
 * Generate user initials from full name.
 */
function user_initials(string $fullName): string
{
    $parts = preg_split('/\s+/', trim($fullName)) ?: [];
    $initials = '';
    foreach (array_slice($parts, 0, 2) as $part) {
        if ($part !== '') {
            $initials .= strtoupper(mb_substr($part, 0, 1));
        }
    }
    return $initials !== '' ? $initials : 'FS';
}

/**
 * Generate a unique 12-character FinSmart account number (FS + 10 digits).
 */
function generate_account_number(PDO $pdo): string
{
    $stmt = $pdo->prepare('SELECT id FROM accounts WHERE account_number = ? LIMIT 1');
    do {
        $candidate = 'FS10' . str_pad((string)random_int(10000000, 99999999), 8, '0', STR_PAD_LEFT);
        $stmt->execute([$candidate]);
    } while ($stmt->fetch());

    return $candidate;
}

/**
 * Generate a unique transaction or loan reference number.
 */
function generate_reference(string $prefix = 'TXN'): string
{
    return $prefix . date('Ymd') . strtoupper(bin2hex(random_bytes(3)));
}

/**
 * Calculate monthly EMI using standard amortization formula.
 */
function calculate_monthly_emi(float $principal, float $annualRatePercent, int $months): float
{
    if ($months <= 0 || $principal <= 0) {
        return 0.0;
    }
    $monthlyRate = ($annualRatePercent / 100) / 12;
    if ($monthlyRate <= 0) {
        return round($principal / $months, 2);
    }
    $factor = pow(1 + $monthlyRate, $months);
    return round(($principal * $monthlyRate * $factor) / ($factor - 1), 2);
}

/**
 * Create an in-app notification for a user.
 */
function create_notification(PDO $pdo, int $userId, string $title, string $message, string $type = 'info'): void
{
    $stmt = $pdo->prepare(
        'INSERT INTO notifications (user_id, title, message, type) VALUES (?, ?, ?, ?)'
    );
    $stmt->execute([$userId, $title, $message, $type]);
}

/**
 * Record a security/audit event in `audit_logs` (when available) and PHP error_log.
 * Never throws or interrupts application workflows if `audit_logs` is missing.
 */
function log_audit(PDO $pdo, ?int $userId, string $action, string $details = ''): void
{
    $ip          = mb_substr(PHP_SAPI === 'cli' ? 'CLI' : ($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0'), 0, 45);
    $cleanAction = mb_substr(trim($action), 0, 80);
    $cleanDetail = $details !== '' ? mb_substr(trim($details), 0, 255) : null;

    error_log(sprintf('[FinSmart Audit] user=%s ip=%s action=%s details=%s', $userId ?? 'guest', $ip, $cleanAction, $cleanDetail ?? ''));

    if (!finsmart_table_exists($pdo, 'audit_logs')) {
        return;
    }

    try {
        $stmt = $pdo->prepare(
            'INSERT INTO audit_logs (user_id, action, details, ip_address) VALUES (?, ?, ?, ?)'
        );
        $stmt->execute([$userId, $cleanAction, $cleanDetail, $ip]);
    } catch (Throwable $e) {
        error_log('[FinSmart Audit DB Warning] ' . $e->getMessage());
    }
}

/**
 * Return Bootstrap badge HTML for common statuses.
 */
function status_badge(string $status): string
{
    $map = [
        'active'      => 'bg-success-subtle text-success border border-success-subtle',
        'completed'   => 'bg-success-subtle text-success border border-success-subtle',
        'approved'    => 'bg-success-subtle text-success border border-success-subtle',
        'resolved'    => 'bg-success-subtle text-success border border-success-subtle',
        'paid_off'    => 'bg-primary-subtle text-primary border border-primary-subtle',
        'pending'     => 'bg-warning-subtle text-warning-emphasis border border-warning-subtle',
        'in_progress' => 'bg-info-subtle text-info-emphasis border border-info-subtle',
        'open'        => 'bg-warning-subtle text-warning-emphasis border border-warning-subtle',
        'paused'      => 'bg-secondary-subtle text-secondary border border-secondary-subtle',
        'frozen'      => 'bg-danger-subtle text-danger border border-danger-subtle',
        'suspended'   => 'bg-danger-subtle text-danger border border-danger-subtle',
        'rejected'    => 'bg-danger-subtle text-danger border border-danger-subtle',
        'failed'      => 'bg-danger-subtle text-danger border border-danger-subtle',
        'closed'      => 'bg-dark-subtle text-dark border border-dark-subtle',
        'cancelled'   => 'bg-secondary-subtle text-secondary border border-secondary-subtle',
        'reversed'    => 'bg-secondary-subtle text-secondary border border-secondary-subtle',
    ];
    $cls = $map[$status] ?? 'bg-secondary-subtle text-secondary';
    $label = ucwords(str_replace('_', ' ', $status));
    return '<span class="badge rounded-pill px-2 py-1 fw-medium ' . $cls . '">' . e($label) . '</span>';
}

/**
 * Format transaction type label nicely.
 */
function format_txn_type(string $type): string
{
    return ucwords(str_replace('_', ' ', $type));
}

/**
 * Map database fraud_risk_status enum ('low','medium','high') to user-facing labels.
 */
function fraud_status_label(string $riskStatus): string
{
    return match (strtolower($riskStatus)) {
        'medium'           => 'Suspicious',
        'high', 'critical', 'blocked' => 'High Risk',
        default            => 'Normal',
    };
}

/**
 * Render a Bootstrap badge for Normal / Suspicious / High Risk fraud status.
 */
function fraud_status_badge(string $riskStatus): string
{
    $label = fraud_status_label($riskStatus);
    $cls = match ($label) {
        'High Risk'  => 'bg-danger text-white',
        'Suspicious' => 'bg-warning-subtle text-warning-emphasis border border-warning-subtle',
        default      => 'bg-success-subtle text-success border border-success-subtle',
    };
    return '<span class="badge rounded-pill px-2 py-1 fw-semibold ' . $cls . '">' . e($label) . '</span>';
}

/**
 * Analyze a completed outgoing transfer transaction against real MySQL history
 * and automatically flag Suspicious or High Risk activity without blocking it.
 *
 * @return array{risk_level:string, label:string, risk_score:int, reasons:string[], alert_id:?int}
 */
function evaluate_transaction_fraud(
    PDO $pdo,
    int $transactionId,
    int $userId,
    int $accountId,
    ?int $relatedAccountId,
    float $amount,
    string $referenceNo,
    ?string $txnTimestamp = null
): array {
    $reasons   = [];
    $alertType = 'NONE';
    $score     = 0;

    $anchorTime = $txnTimestamp;
    if ($anchorTime === null) {
        $tStmt = $pdo->prepare('SELECT created_at FROM transactions WHERE id = ? LIMIT 1');
        $tStmt->execute([$transactionId]);
        $anchorTime = (string)($tStmt->fetchColumn() ?: date('Y-m-d H:i:s'));
    }

    // 1. Unusually large transfer check
    if ($amount >= FRAUD_LARGE_TRANSFER_HIGH_RISK) {
        $reasons[] = 'Unusually large transfer (' . format_bdt($amount) . ' >= ' . format_bdt(FRAUD_LARGE_TRANSFER_HIGH_RISK) . ')';
        $alertType = 'HIGH_VALUE_TRANSFER';
        $score += 60;
    } elseif ($amount >= FRAUD_LARGE_TRANSFER_SUSPICIOUS) {
        $reasons[] = 'Large transfer above ' . format_bdt(FRAUD_LARGE_TRANSFER_SUSPICIOUS) . ' (' . format_bdt($amount) . ')';
        $alertType = 'LARGE_TRANSFER';
        $score += 35;
    }

    // 2. Multiple outgoing transfers within short time window (velocity)
    $velStmt = $pdo->prepare(
        "SELECT COUNT(*) FROM transactions
         WHERE account_id = ?
           AND transaction_type = 'transfer'
           AND status = 'completed'
           AND created_at BETWEEN DATE_SUB(?, INTERVAL ? MINUTE) AND ?"
    );
    $velStmt->execute([$accountId, $anchorTime, FRAUD_RAPID_WINDOW_MINUTES, $anchorTime]);
    $recentCount = (int)$velStmt->fetchColumn();
    if ($recentCount >= FRAUD_RAPID_TXN_THRESHOLD) {
        $reasons[] = "Multiple transfers ({$recentCount}) within " . FRAUD_RAPID_WINDOW_MINUTES . ' minutes';
        $alertType = ($alertType === 'NONE') ? 'RAPID_TRANSACTIONS' : $alertType;
        $score += 40;
    }

    // 3. Repeated transfers to the same recipient within short time window
    if ($relatedAccountId !== null && $relatedAccountId > 0) {
        $repStmt = $pdo->prepare(
            "SELECT COUNT(*) FROM transactions
             WHERE account_id = ?
               AND related_account_id = ?
               AND transaction_type = 'transfer'
               AND status = 'completed'
               AND created_at BETWEEN DATE_SUB(?, INTERVAL ? MINUTE) AND ?"
        );
        $repStmt->execute([$accountId, $relatedAccountId, $anchorTime, FRAUD_RAPID_WINDOW_MINUTES, $anchorTime]);
        $repeatCount = (int)$repStmt->fetchColumn();
        if ($repeatCount >= FRAUD_REPEAT_RECIPIENT_THRESHOLD) {
            $reasons[] = "Repeated transfers ({$repeatCount}x) to same recipient within " . FRAUD_RAPID_WINDOW_MINUTES . ' minutes';
            $alertType = ($alertType === 'NONE') ? 'REPEATED_RECIPIENT' : $alertType;
            $score += 40;
        }
    }

    $score = min(100, $score);
    if ($score === 0) {
        $riskLevel = 'low';
    } elseif ($score >= 60 || count($reasons) >= 2) {
        $riskLevel = 'high';
    } else {
        $riskLevel = 'medium';
    }

    // Update transaction fraud_risk_status in transactions table (never blocks or deletes)
    $pdo->prepare('UPDATE transactions SET fraud_risk_status = ? WHERE id = ?')
        ->execute([$riskLevel, $transactionId]);

    $alertId = null;
    if ($riskLevel !== 'low') {
        $reasonText = mb_substr(implode('; ', $reasons), 0, 255);

        $dupAlert = $pdo->prepare('SELECT id FROM fraud_alerts WHERE transaction_id = ? LIMIT 1');
        $dupAlert->execute([$transactionId]);
        $existingAlertId = $dupAlert->fetchColumn();

        if ($existingAlertId) {
            $alertId = (int)$existingAlertId;
        } else {
            $insAlert = $pdo->prepare(
                'INSERT INTO fraud_alerts (user_id, account_id, transaction_id, alert_type, risk_score, risk_level, fraud_status, description)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
            );
            $insAlert->execute([
                $userId,
                $accountId,
                $transactionId,
                $alertType,
                $score,
                $riskLevel,
                'flagged',
                $reasonText,
            ]);
            $alertId = (int)$pdo->lastInsertId();

            $label = fraud_status_label($riskLevel);
            $notifStmt = $pdo->prepare(
                'INSERT INTO notifications (user_id, related_transaction_id, related_fraud_alert_id, title, message, type)
                 VALUES (?, ?, ?, ?, ?, ?)'
            );
            $notifStmt->execute([
                $userId,
                $transactionId,
                $alertId,
                "Security Alert: {$label} Activity",
                "Transaction {$referenceNo} (" . format_bdt($amount) . ") was flagged as {$label}: {$reasonText}",
                $riskLevel === 'high' ? 'danger' : 'warning',
            ]);
        }
    }

    return [
        'risk_level' => $riskLevel,
        'label'      => fraud_status_label($riskLevel),
        'risk_score' => $score,
        'reasons'    => $reasons,
        'alert_id'   => $alertId,
    ];
}

/**
 * Scan existing completed transfer transactions in MySQL that have not yet been evaluated into fraud_alerts.
 */
function scan_transactions_for_fraud(PDO $pdo): int
{
    $stmt = $pdo->query(
        "SELECT t.id, t.user_id, t.account_id, t.related_account_id, t.amount, t.reference_no, t.created_at
         FROM transactions t
         LEFT JOIN fraud_alerts fa ON fa.transaction_id = t.id
         WHERE t.transaction_type = 'transfer'
           AND t.status = 'completed'
           AND fa.id IS NULL
           AND t.created_at >= DATE_SUB(NOW(), INTERVAL 30 DAY)
         ORDER BY t.created_at ASC, t.id ASC"
    );

    $flaggedCount = 0;
    foreach ($stmt->fetchAll() as $txn) {
        $res = evaluate_transaction_fraud(
            $pdo,
            (int)$txn['id'],
            (int)$txn['user_id'],
            (int)$txn['account_id'],
            $txn['related_account_id'] !== null ? (int)$txn['related_account_id'] : null,
            (float)$txn['amount'],
            (string)$txn['reference_no'],
            (string)$txn['created_at']
        );
        if ($res['alert_id'] !== null) {
            $flaggedCount++;
        }
    }

    return $flaggedCount;
}
