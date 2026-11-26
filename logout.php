<?php
/**
 * FinSmart - Secure Logout Endpoint
 */

declare(strict_types=1);

require_once __DIR__ . '/includes/auth.php';

if (is_logged_in()) {
    try {
        $pdo = getDB();
        log_audit($pdo, (int)$_SESSION['user']['id'], 'LOGOUT', 'User signed out');
    } catch (Throwable $e) {
        // Ignore audit failure during logout
    }
}

destroy_auth_session();
set_flash('info', 'You have been securely signed out.');
redirect('login.php');
