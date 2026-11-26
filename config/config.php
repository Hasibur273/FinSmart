<?php
/**
 * FinSmart - Global Application Configuration
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli' && session_status() === PHP_SESSION_NONE) {
    ini_set('session.use_strict_mode', '1');
    ini_set('session.cookie_httponly', '1');
    ini_set('session.use_only_cookies', '1');
    session_start();
}

date_default_timezone_set('Asia/Dhaka');

define('APP_NAME', 'FinSmart');
define('APP_TAGLINE', 'Smart Digital Banking & Wealth Management');
define('APP_CURRENCY', 'BDT');
define('APP_CURRENCY_SYMBOL', '৳');
define('LOW_BALANCE_THRESHOLD', 500.00);

// Auto Fraud Flagging thresholds (BDT & minutes)
define('FRAUD_LARGE_TRANSFER_SUSPICIOUS', 5000.00);
define('FRAUD_LARGE_TRANSFER_HIGH_RISK', 10000.00);
define('FRAUD_RAPID_WINDOW_MINUTES', 10);
define('FRAUD_RAPID_TXN_THRESHOLD', 3);
define('FRAUD_REPEAT_RECIPIENT_THRESHOLD', 2);

// Database credentials (XAMPP defaults)
define('DB_HOST', 'localhost');
define('DB_PORT', '3306');
define('DB_NAME', 'finsmart_db');
define('DB_USER', 'root');
define('DB_PASS', '');
define('DB_CHARSET', 'utf8mb4');

// Root filesystem path
define('ROOT_PATH', str_replace('\\', '/', realpath(__DIR__ . '/..')));

// Auto-detect BASE_URL reliably on XAMPP / localhost / CLI
if (!defined('BASE_URL')) {
    $detectedBase = '/FinSmart';
    if (PHP_SAPI !== 'cli' && !empty($_SERVER['DOCUMENT_ROOT'])) {
        $docRoot = str_replace('\\', '/', realpath($_SERVER['DOCUMENT_ROOT']) ?: '');
        if ($docRoot !== '' && stripos(ROOT_PATH, $docRoot) === 0) {
            $relative = substr(ROOT_PATH, strlen($docRoot));
            $detectedBase = $relative === '' ? '' : '/' . ltrim($relative, '/');
        } else {
            $detectedBase = '';
        }
    }
    define('BASE_URL', rtrim($detectedBase, '/'));
}

// Default interest rates by account type (annual %)
define('INTEREST_RATES', [
    'checking' => 0.50,
    'savings'  => 4.25,
    'business' => 1.50,
]);

// Default loan interest rates by loan type (annual %)
define('LOAN_RATES', [
    'personal'  => 8.50,
    'home'      => 5.25,
    'auto'      => 6.40,
    'education' => 4.75,
    'business'  => 7.90,
]);
