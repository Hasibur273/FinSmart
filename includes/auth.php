<?php
/**
 * FinSmart - Role-Based Authentication & Session Authorization Helpers
 */

declare(strict_types=1);

require_once __DIR__ . '/functions.php';

/**
 * Check if a user is currently authenticated in the session.
 */
function is_logged_in(): bool
{
    return !empty($_SESSION['user']['id']) && !empty($_SESSION['user']['role']);
}

/**
 * Return the authenticated user session array or null.
 */
function current_user(): ?array
{
    return $_SESSION['user'] ?? null;
}

/**
 * Destroy the current session safely and start a fresh session for flash messages.
 */
function destroy_auth_session(): void
{
    $_SESSION = [];
    if (ini_get('session.use_cookies')) {
        $params = session_get_cookie_params();
        setcookie(
            session_name(),
            '',
            time() - 42000,
            $params['path'],
            $params['domain'],
            (bool)$params['secure'],
            (bool)$params['httponly']
        );
    }
    if (session_status() === PHP_SESSION_ACTIVE) {
        session_destroy();
    }
    if (PHP_SAPI !== 'cli') {
        session_start();
    }
}

/**
 * Refresh the current user's session record from finsmart_db.users and
 * verify approval_status === 'approved' and account_status === 'active'.
 */
function refresh_user_session(): void
{
    if (!is_logged_in()) {
        return;
    }

    $pdo = getDB();
    $stmt = $pdo->prepare(
        'SELECT id, full_name, email, phone, role, approval_status, account_status, address, date_of_birth, national_id, last_login_at
         FROM users WHERE id = ? LIMIT 1'
    );
    $stmt->execute([$_SESSION['user']['id']]);
    $user = $stmt->fetch();

    if (!$user) {
        destroy_auth_session();
        set_flash('danger', 'Your account session is invalid. Please sign in again.');
        redirect('login.php');
    }

    if ($user['approval_status'] === 'pending') {
        destroy_auth_session();
        set_flash('warning', 'Your account is pending administrator approval. You can sign in once approved.');
        redirect('login.php');
    }

    if ($user['approval_status'] === 'rejected') {
        destroy_auth_session();
        set_flash('danger', 'Your account registration was rejected. Please contact FinSmart support.');
        redirect('login.php');
    }

    if ($user['account_status'] !== 'active') {
        destroy_auth_session();
        set_flash('danger', 'Your account is currently suspended. Please contact FinSmart support.');
        redirect('login.php');
    }

    $_SESSION['user'] = $user;
}

/**
 * Require the visitor to be logged in and approved/active.
 */
function require_login(): array
{
    finsmart_require_healthy_schema(getDB(), ['users']);

    if (!is_logged_in()) {
        set_flash('warning', 'Please sign in to access your FinSmart dashboard.');
        redirect('login.php');
    }
    refresh_user_session();
    return $_SESSION['user'];
}

/**
 * Require the logged-in user to have a specific role ('admin' or 'customer').
 */
function require_role(string $role): array
{
    $user = require_login();
    if ($user['role'] !== $role) {
        set_flash('danger', 'Access denied. You do not have permission to view that portal.');
        redirect($user['role'] === 'admin' ? 'admin/dashboard.php' : 'customer/dashboard.php');
    }
    return $user;
}

/**
 * Redirect authenticated users away from guest-only pages (login/register).
 */
function redirect_if_authenticated(): void
{
    if (is_logged_in()) {
        refresh_user_session();
        $role = $_SESSION['user']['role'] ?? 'customer';
        redirect($role === 'admin' ? 'admin/dashboard.php' : 'customer/dashboard.php');
    }
}
