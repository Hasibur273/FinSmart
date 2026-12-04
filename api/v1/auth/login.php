<?php
/**
 * FinSmart REST API v1 - Session Login Endpoint
 *
 * POST /api/v1/auth/login.php
 * Headers:
 *   Content-Type: application/json
 *   X-CSRF-Token: <session csrf token>
 * Body:
 *   { "email": "...", "password": "..." }
 */

declare(strict_types=1);

require_once __DIR__ . '/../_bootstrap.php';

api_run(static function (): never {
    api_require_method(['POST']);
    api_require_csrf();

    $body = api_parse_json_body(true);

    $rawEmail = $body['email'] ?? null;
    $rawPass  = $body['password'] ?? null;

    if (!is_string($rawEmail) || !is_string($rawPass)) {
        api_release_session_lock();
        api_error(400, 'VALIDATION_ERROR', 'Email and password must be strings.');
    }

    $email    = strtolower(trim($rawEmail));
    $password = $rawPass;

    if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        api_release_session_lock();
        api_error(400, 'VALIDATION_ERROR', 'Please enter a valid email address.');
    }

    if ($password === '') {
        api_release_session_lock();
        api_error(400, 'VALIDATION_ERROR', 'Please enter your password.');
    }

    $pdo = api_get_db();
    $stmt = $pdo->prepare(
        'SELECT id, full_name, email, phone, password_hash, role, approval_status,
                account_status, address, date_of_birth, national_id, last_login_at
         FROM users
         WHERE email = ?
         LIMIT 1'
    );
    $stmt->execute([$email]);
    $user = $stmt->fetch();

    if (!$user || !password_verify($password, $user['password_hash'])) {
        log_audit($pdo, isset($user['id']) ? (int)$user['id'] : null, 'LOGIN_FAILED', 'Failed API login attempt for email: ' . $email);
        api_release_session_lock();
        api_error(401, 'INVALID_CREDENTIALS', 'Invalid email address or password.');
    }

    if ($user['approval_status'] === 'pending') {
        log_audit($pdo, (int)$user['id'], 'LOGIN_BLOCKED_PENDING', 'API login blocked for pending account');
        api_release_session_lock();
        api_error(403, 'ACCOUNT_PENDING', 'Your account is currently pending administrator approval. Please wait until an administrator approves your registration.');
    }

    if ($user['approval_status'] === 'rejected') {
        log_audit($pdo, (int)$user['id'], 'LOGIN_BLOCKED_REJECTED', 'API login blocked for rejected account');
        api_release_session_lock();
        api_error(403, 'ACCOUNT_REJECTED', 'Your account registration was rejected by the administrator. Please contact FinSmart support for details.');
    }

    if ($user['account_status'] !== 'active') {
        log_audit($pdo, (int)$user['id'], 'LOGIN_BLOCKED_SUSPENDED', 'API login blocked for suspended account');
        api_release_session_lock();
        api_error(403, 'ACCOUNT_SUSPENDED', 'Your account is currently suspended. Please contact FinSmart support.');
    }

    session_regenerate_id(true);
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    unset($user['password_hash']);

    $upd = $pdo->prepare('UPDATE users SET last_login_at = NOW() WHERE id = ?');
    $upd->execute([$user['id']]);
    $user['last_login_at'] = date('Y-m-d H:i:s');

    $_SESSION['user'] = $user;
    log_audit($pdo, (int)$user['id'], 'LOGIN_SUCCESS', 'Authenticated via API as ' . $user['role']);
    api_release_session_lock();

    api_success([
        'user' => api_safe_customer_profile($user),
    ], 200);
});
