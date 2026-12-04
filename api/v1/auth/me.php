<?php
/**
 * FinSmart REST API v1 - Authenticated User Profile Endpoint
 *
 * GET /api/v1/auth/me.php
 */

declare(strict_types=1);

require_once __DIR__ . '/../_bootstrap.php';

api_run(static function (): never {
    api_require_get();

    $pdo  = api_get_db();
    $user = api_require_auth($pdo, null, true);

    api_success([
        'user' => api_safe_customer_profile($user),
    ], 200);
});
