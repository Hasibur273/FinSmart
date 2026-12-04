<?php
/**
 * FinSmart REST API v1 - Customer Profile Endpoint
 *
 * GET   /api/v1/profile.php    (current customer's safe KYC profile)
 * PUT   /api/v1/profile.php    (update permitted profile fields)
 * PATCH /api/v1/profile.php    (partial update of permitted profile fields)
 */

declare(strict_types=1);

require_once __DIR__ . '/_bootstrap.php';

/**
 * Format customer profile safely without exposing password_hash or full national_id.
 *
 * @param array<string, mixed> $user
 * @return array<string, mixed>
 */
function api_format_customer_profile(array $user): array
{
    $nid       = $user['national_id'] !== null ? trim((string)$user['national_id']) : '';
    $maskedNid = null;
    if ($nid !== '') {
        $maskedNid = strlen($nid) <= 4 ? str_repeat('*', strlen($nid)) : str_repeat('*', strlen($nid) - 4) . substr($nid, -4);
    }

    return [
        'id'                 => (int)$user['id'],
        'full_name'          => (string)$user['full_name'],
        'email'              => (string)$user['email'],
        'phone'              => (string)$user['phone'],
        'address'            => $user['address'] !== null ? (string)$user['address'] : null,
        'date_of_birth'      => $user['date_of_birth'] !== null ? (string)$user['date_of_birth'] : null,
        'national_id_masked' => $maskedNid,
        'role'               => (string)$user['role'],
        'approval_status'    => (string)$user['approval_status'],
        'account_status'     => (string)$user['account_status'],
        'last_login_at'      => $user['last_login_at'] !== null ? (string)$user['last_login_at'] : null,
    ];
}

api_run(static function (): never {
    api_dispatch_methods([
        'GET' => static function (): never {
            $pdo  = api_get_db();
            $user = api_require_customer($pdo);

            api_success(['profile' => api_format_customer_profile($user)], 200);
        },

        'PUT' => static function (): never {
            $pdo  = api_get_db();
            // Keep session lock open until $_SESSION['user'] is updated after profile save
            $user = api_require_customer($pdo, false);
            api_require_csrf();

            $body = api_parse_json_body(true);

            $forbiddenFields = ['id', 'email', 'role', 'approval_status', 'account_status', 'approved_by', 'approved_at', 'password_hash'];
            foreach ($forbiddenFields as $ff) {
                if (array_key_exists($ff, $body)) {
                    api_release_session_lock();
                    api_error(403, 'PRIVILEGED_FIELD_FORBIDDEN', "Field '{$ff}' cannot be modified by customer profile updates.");
                }
            }

            $fullName   = is_string($body['full_name'] ?? null) ? trim($body['full_name']) : '';
            $phone      = is_string($body['phone'] ?? null) ? trim($body['phone']) : '';
            $address    = is_string($body['address'] ?? null) ? trim($body['address']) : '';
            $nationalId = is_string($body['national_id'] ?? null) ? trim($body['national_id']) : '';
            $dob        = array_key_exists('date_of_birth', $body) && $body['date_of_birth'] !== null
                ? api_validate_date(is_string($body['date_of_birth']) ? $body['date_of_birth'] : 'invalid', 'date_of_birth')
                : null;

            if (mb_strlen($fullName) < 2 || mb_strlen($phone) < 7) {
                api_release_session_lock();
                api_error(422, 'VALIDATION_ERROR', 'Valid full name (min 2 chars) and phone number (min 7 chars) are required.');
            }

            $pdo->prepare(
                'UPDATE users SET full_name = ?, phone = ?, address = ?, date_of_birth = ?, national_id = ? WHERE id = ?'
            )->execute([
                mb_substr($fullName, 0, 120),
                mb_substr($phone, 0, 25),
                $address !== '' ? mb_substr($address, 0, 255) : null,
                $dob,
                $nationalId !== '' ? mb_substr($nationalId, 0, 50) : null,
                (int)$user['id'],
            ]);

            log_audit($pdo, (int)$user['id'], 'PROFILE_UPDATED', 'Updated personal KYC profile details via API');
            $refreshed = api_require_customer($pdo, true);

            api_success(['profile' => api_format_customer_profile($refreshed)], 200);
        },

        'PATCH' => static function (): never {
            $pdo  = api_get_db();
            $user = api_require_customer($pdo, false);
            api_require_csrf();

            $body = api_parse_json_body(true);

            $forbiddenFields = ['id', 'email', 'role', 'approval_status', 'account_status', 'approved_by', 'approved_at', 'password_hash'];
            foreach ($forbiddenFields as $ff) {
                if (array_key_exists($ff, $body)) {
                    api_release_session_lock();
                    api_error(403, 'PRIVILEGED_FIELD_FORBIDDEN', "Field '{$ff}' cannot be modified by customer profile updates.");
                }
            }

            $fullName = array_key_exists('full_name', $body)
                ? (is_string($body['full_name']) ? trim($body['full_name']) : '')
                : (string)$user['full_name'];
            $phone = array_key_exists('phone', $body)
                ? (is_string($body['phone']) ? trim($body['phone']) : '')
                : (string)$user['phone'];
            $address = array_key_exists('address', $body)
                ? (is_string($body['address']) ? trim($body['address']) : '')
                : (string)($user['address'] ?? '');
            $nationalId = array_key_exists('national_id', $body)
                ? (is_string($body['national_id']) ? trim($body['national_id']) : '')
                : (string)($user['national_id'] ?? '');

            if (array_key_exists('date_of_birth', $body)) {
                $dob = $body['date_of_birth'] !== null
                    ? api_validate_date(is_string($body['date_of_birth']) ? $body['date_of_birth'] : 'invalid', 'date_of_birth')
                    : null;
            } else {
                $dob = $user['date_of_birth'] !== null ? (string)$user['date_of_birth'] : null;
            }

            if (mb_strlen($fullName) < 2 || mb_strlen($phone) < 7) {
                api_release_session_lock();
                api_error(422, 'VALIDATION_ERROR', 'Valid full name (min 2 chars) and phone number (min 7 chars) are required.');
            }

            $pdo->prepare(
                'UPDATE users SET full_name = ?, phone = ?, address = ?, date_of_birth = ?, national_id = ? WHERE id = ?'
            )->execute([
                mb_substr($fullName, 0, 120),
                mb_substr($phone, 0, 25),
                $address !== '' ? mb_substr($address, 0, 255) : null,
                $dob,
                $nationalId !== '' ? mb_substr($nationalId, 0, 50) : null,
                (int)$user['id'],
            ]);

            log_audit($pdo, (int)$user['id'], 'PROFILE_UPDATED', 'Updated personal KYC profile details via API');
            $refreshed = api_require_customer($pdo, true);

            api_success(['profile' => api_format_customer_profile($refreshed)], 200);
        },
    ]);
});
