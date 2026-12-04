<?php
/**
 * FinSmart REST API v1 - Session Logout Endpoint
 *
 * POST /api/v1/auth/logout.php
 * Headers:
 *   X-CSRF-Token: <session csrf token>
 */

declare(strict_types=1);

require_once __DIR__ . '/../_bootstrap.php';

api_run(static function (): never {
    api_require_method(['POST']);
    api_require_csrf();

    if (!is_logged_in()) {
        api_release_session_lock();
        api_error(401, 'UNAUTHORIZED', 'Authentication required. No active session to sign out.');
    }

    $userId = (int)$_SESSION['user']['id'];
    try {
        $pdo = Database::connectOrThrow();
        log_audit($pdo, $userId, 'LOGOUT', 'User signed out via API');
    } catch (Throwable) {
        // Ignore audit logging failure during logout
    }

    destroy_auth_session();
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    api_release_session_lock();

    api_success([
        'message' => 'You have been securely signed out.',
    ], 200);
});
