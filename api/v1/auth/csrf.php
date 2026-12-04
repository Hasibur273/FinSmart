<?php
/**
 * FinSmart REST API v1 - CSRF Token Endpoint
 *
 * GET /api/v1/auth/csrf.php
 */

declare(strict_types=1);

require_once __DIR__ . '/../_bootstrap.php';

api_run(static function (): never {
    api_require_get();

    $token = csrf_token();
    api_release_session_lock();

    api_success([
        'csrf_token'  => $token,
        'header_name' => 'X-CSRF-Token',
    ], 200);
});
