<?php
/**
 * FinSmart REST API v1 - Shared Bootstrap, Authentication, CSRF & JSON Helpers
 *
 * Reuses existing FinSmart session authentication, CSRF verification, database
 * configuration, and formatting helpers without altering any existing files.
 */

declare(strict_types=1);

@ini_set('display_errors', '0');

if (PHP_SAPI !== 'cli' && basename($_SERVER['SCRIPT_FILENAME'] ?? '') === basename(__FILE__)) {
    http_response_code(403);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode([
        'success' => false,
        'error'   => [
            'code'    => 'FORBIDDEN',
            'message' => 'Direct access to internal API bootstrap is not allowed.',
        ],
    ]);
    exit;
}

if (!headers_sent()) {
    header('Content-Type: application/json; charset=utf-8');
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
    header('Pragma: no-cache');
}

require_once __DIR__ . '/../../includes/auth.php';

const API_SUPPORTED_METHODS = ['GET', 'POST', 'PUT', 'PATCH', 'DELETE'];

/**
 * Emit a JSON response with an HTTP status code and terminate execution.
 *
 * @param array<string, mixed> $payload
 */
function api_json_response(array $payload, int $statusCode = 200): never
{
    if (!headers_sent()) {
        http_response_code($statusCode);
        header('Content-Type: application/json; charset=utf-8');
        header('X-Content-Type-Options: nosniff');
        header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
        header('Pragma: no-cache');
    }

    $json = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if ($json === false) {
        http_response_code(500);
        echo '{"success":false,"error":{"code":"ENCODING_ERROR","message":"Unable to encode JSON response."}}';
        exit;
    }

    echo $json;
    exit;
}

/**
 * Emit a standardized JSON success response and terminate execution.
 *
 * @param mixed $data
 * @param array<string, mixed> $meta
 */
function api_success(mixed $data, int $statusCode = 200, array $meta = []): never
{
    $payload = [
        'success' => true,
        'data'    => $data,
    ];
    if (!empty($meta)) {
        $payload['meta'] = $meta;
    }

    api_json_response($payload, $statusCode);
}

/**
 * Emit a standardized JSON error response and terminate execution.
 *
 * @param string[] $extraHeaders
 * @param array<string, mixed> $details
 */
function api_error(
    int $statusCode,
    string $code,
    string $message,
    array $extraHeaders = [],
    array $details = []
): never {
    if (!headers_sent()) {
        foreach ($extraHeaders as $headerLine) {
            header($headerLine);
        }
    }

    $error = [
        'code'    => $code,
        'message' => $message,
    ];
    if (!empty($details)) {
        $error['details'] = $details;
    }

    api_json_response([
        'success' => false,
        'error'   => $error,
    ], $statusCode);
}

/**
 * Return the normalized HTTP request method.
 */
function api_request_method(): string
{
    return strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET'));
}

/**
 * Enforce that the incoming HTTP method is in the endpoint's allowlist.
 * Returns HTTP 405 with an Allow header when unsupported.
 *
 * @param string[] $allowedMethods
 */
function api_require_method(array $allowedMethods): string
{
    $normalized = [];
    foreach ($allowedMethods as $m) {
        $upper = strtoupper(trim($m));
        if (in_array($upper, API_SUPPORTED_METHODS, true) && !in_array($upper, $normalized, true)) {
            $normalized[] = $upper;
        }
    }
    if (empty($normalized)) {
        $normalized = ['GET'];
    }

    $method = api_request_method();
    if (!in_array($method, $normalized, true)) {
        api_error(
            405,
            'METHOD_NOT_ALLOWED',
            'Allowed HTTP methods for this endpoint: ' . implode(', ', $normalized) . '.',
            ['Allow: ' . implode(', ', $normalized)]
        );
    }

    return $method;
}

/**
 * Enforce HTTP GET on read-only API endpoints.
 */
function api_require_get(): void
{
    api_require_method(['GET']);
}

/**
 * Dispatch an endpoint across HTTP method handlers (GET, POST, PUT, PATCH, DELETE).
 *
 * @param array<string, callable(): mixed> $handlers
 */
function api_dispatch_methods(array $handlers): never
{
    $normalizedHandlers = [];
    foreach ($handlers as $method => $handler) {
        $upper = strtoupper(trim((string)$method));
        if (in_array($upper, API_SUPPORTED_METHODS, true)) {
            $normalizedHandlers[$upper] = $handler;
        }
    }

    $method = api_require_method(array_keys($normalizedHandlers));
    $normalizedHandlers[$method]();
    api_error(500, 'INTERNAL_ERROR', 'Endpoint handler terminated without producing a response.');
}

/**
 * Safely read and decode an application/json request body into an associative array.
 * Returns [] when the body is empty and $required is false.
 *
 * @return array<string, mixed>
 */
function api_parse_json_body(bool $required = false, int $maxBytes = 65536): array
{
    static $cachedRaw = null;
    if ($cachedRaw === null) {
        $raw = file_get_contents('php://input');
        $cachedRaw = $raw === false ? '' : $raw;
    }

    $trimmed = trim($cachedRaw);
    $contentType = trim((string)($_SERVER['CONTENT_TYPE'] ?? ($_SERVER['HTTP_CONTENT_TYPE'] ?? '')));

    if ($trimmed === '') {
        if ($required) {
            api_error(400, 'INVALID_JSON', 'Request body must be a non-empty JSON object.');
        }
        return [];
    }

    if (strlen($cachedRaw) > $maxBytes) {
        api_error(413, 'PAYLOAD_TOO_LARGE', 'Request payload exceeds the maximum allowed size.');
    }

    if ($contentType !== '' && stripos($contentType, 'application/json') === false) {
        // Reject explicit non-JSON media types cleanly unless empty Content-Type was sent
        api_error(415, 'UNSUPPORTED_MEDIA_TYPE', 'Content-Type header must be application/json.');
    }

    try {
        $decoded = json_decode($trimmed, true, 16, JSON_THROW_ON_ERROR);
    } catch (JsonException) {
        api_error(400, 'INVALID_JSON', 'Malformed JSON request body.');
    }

    if (!is_array($decoded) || (array_is_list($decoded) && $trimmed !== '{}')) {
        api_error(400, 'INVALID_JSON', 'JSON request body must be a JSON object.');
    }

    return $decoded;
}

/**
 * Extract the X-CSRF-Token header safely across Apache, FPM, and built-in PHP servers.
 */
function api_get_csrf_header(): string
{
    if (!empty($_SERVER['HTTP_X_CSRF_TOKEN'])) {
        return trim((string)$_SERVER['HTTP_X_CSRF_TOKEN']);
    }

    if (function_exists('getallheaders')) {
        $headers = getallheaders();
        if (is_array($headers)) {
            foreach ($headers as $name => $value) {
                if (strcasecmp((string)$name, 'X-CSRF-Token') === 0) {
                    return trim((string)$value);
                }
            }
        }
    }

    return '';
}

/**
 * Validate the X-CSRF-Token header using FinSmart's existing verify_csrf() helper.
 * Preserves traditional HTML form require_csrf() untouched.
 */
function api_require_csrf(): void
{
    $token = api_get_csrf_header();
    if (!verify_csrf($token)) {
        api_error(403, 'CSRF_INVALID', 'Invalid or missing X-CSRF-Token header.');
    }
}

/**
 * Validate CSRF token automatically for state-changing HTTP methods (POST, PUT, PATCH, DELETE).
 */
function api_require_csrf_for_write(): void
{
    if (in_array(api_request_method(), ['POST', 'PUT', 'PATCH', 'DELETE'], true)) {
        api_require_csrf();
    }
}

/**
 * Release the PHP session file lock once authentication and session refresh are complete,
 * preventing concurrent fetch() requests from serializing on the session file.
 */
function api_release_session_lock(): void
{
    if (PHP_SAPI !== 'cli' && session_status() === PHP_SESSION_ACTIVE) {
        session_write_close();
    }
}

/**
 * Obtain a PDO database connection safely without exposing HTML or credentials.
 */
function api_get_db(): PDO
{
    try {
        return Database::connectOrThrow();
    } catch (Throwable $e) {
        error_log('[FinSmart API DB Error] ' . $e->getMessage());
        api_error(503, 'SERVICE_UNAVAILABLE', 'Database service is temporarily unavailable.');
    }
}

/**
 * Verify the active PHP session against finsmart_db.users and optionally enforce role(s).
 * Refreshes $_SESSION['user'] before optionally releasing the session lock.
 *
 * @param string[]|null $allowedRoles
 * @return array<string, mixed>
 */
function api_require_auth(PDO $pdo, ?array $allowedRoles = null, bool $releaseSessionLock = true): array
{
    if (!is_logged_in()) {
        api_error(401, 'UNAUTHORIZED', 'Authentication required. Please sign in to access this API.');
    }

    $sessionUserId = (int)($_SESSION['user']['id'] ?? 0);
    if ($sessionUserId <= 0) {
        destroy_auth_session();
        api_error(401, 'UNAUTHORIZED', 'Invalid authentication session. Please sign in again.');
    }

    $stmt = $pdo->prepare(
        'SELECT id, full_name, email, phone, role, approval_status, account_status,
                address, date_of_birth, national_id, last_login_at
         FROM users
         WHERE id = ?
         LIMIT 1'
    );
    $stmt->execute([$sessionUserId]);
    $user = $stmt->fetch();

    if (!$user) {
        destroy_auth_session();
        api_error(401, 'UNAUTHORIZED', 'Your account session is no longer valid. Please sign in again.');
    }

    if ($user['approval_status'] !== 'approved' || $user['account_status'] !== 'active') {
        destroy_auth_session();
        api_error(403, 'ACCOUNT_INACTIVE', 'Your account is not active or approved for API access.');
    }

    if ($allowedRoles !== null && !in_array($user['role'], $allowedRoles, true)) {
        if ($releaseSessionLock) {
            api_release_session_lock();
        }
        api_error(403, 'FORBIDDEN', 'You do not have permission to access this endpoint.');
    }

    $_SESSION['user'] = $user;
    if ($releaseSessionLock) {
        api_release_session_lock();
    }

    return $user;
}

/**
 * Verify the active PHP session belongs to an approved, active customer.
 *
 * @return array<string, mixed>
 */
function api_require_customer(PDO $pdo, bool $releaseSessionLock = true): array
{
    return api_require_auth($pdo, ['customer'], $releaseSessionLock);
}

/**
 * Verify the active PHP session belongs to an approved, active administrator.
 *
 * @return array<string, mixed>
 */
function api_require_admin(PDO $pdo, bool $releaseSessionLock = true): array
{
    return api_require_auth($pdo, ['admin'], $releaseSessionLock);
}

/**
 * Verify that an account exists and belongs to the specified user.
 *
 * @return array<string, mixed>
 */
function api_require_owned_account(
    PDO $pdo,
    int $accountId,
    int $userId,
    bool $requireActiveApproved = false
): array {
    if ($accountId <= 0) {
        api_error(400, 'INVALID_PARAMETER', "Parameter 'account_id' must be a valid positive integer.");
    }

    $stmt = $pdo->prepare(
        'SELECT id, user_id, account_number, account_type, balance, currency,
                interest_rate, daily_transfer_limit, approval_status, status,
                last_interest_date, created_at
         FROM accounts
         WHERE id = ? AND user_id = ?
         LIMIT 1'
    );
    $stmt->execute([$accountId, $userId]);
    $account = $stmt->fetch();

    if (!$account) {
        api_error(404, 'ACCOUNT_NOT_FOUND', 'Requested account was not found for your profile.');
    }

    if ($requireActiveApproved && ($account['approval_status'] !== 'approved' || $account['status'] !== 'active')) {
        api_error(409, 'ACCOUNT_UNAVAILABLE', 'Selected account is not approved and active.');
    }

    return $account;
}

/**
 * Reusable ownership check for user-owned records in allowlisted FinSmart tables.
 *
 * @param string[] $columns
 * @return array<string, mixed>
 */
function api_require_owned_resource(
    PDO $pdo,
    string $table,
    int $recordId,
    int $userId,
    array $columns = ['id'],
    string $errorCode = 'RESOURCE_NOT_FOUND',
    string $notFoundMessage = 'Requested resource was not found.'
): array {
    $allowedTables = [
        'accounts',
        'transactions',
        'savings_goals',
        'monthly_budgets',
        'scheduled_transfers',
        'loans',
        'support_tickets',
        'notifications',
    ];

    if (!in_array($table, $allowedTables, true)) {
        throw new InvalidArgumentException('Unsupported resource table for ownership check.');
    }
    if ($recordId <= 0) {
        api_error(400, 'INVALID_PARAMETER', 'Resource ID must be a valid positive integer.');
    }

    $safeCols = [];
    foreach ($columns as $col) {
        if (!preg_match('/^[a-z_][a-z0-9_]*$/', $col)) {
            throw new InvalidArgumentException('Invalid column identifier.');
        }
        $safeCols[] = "`{$col}`";
    }
    $colList = !empty($safeCols) ? implode(', ', $safeCols) : '`id`';

    $stmt = $pdo->prepare("SELECT {$colList} FROM `{$table}` WHERE id = ? AND user_id = ? LIMIT 1");
    $stmt->execute([$recordId, $userId]);
    $row = $stmt->fetch();

    if (!$row) {
        api_error(404, $errorCode, $notFoundMessage);
    }

    return $row;
}

/**
 * Return a sanitized customer summary excluding sensitive identity fields.
 *
 * @param array<string, mixed> $user
 * @return array<string, mixed>
 */
function api_safe_customer_profile(array $user): array
{
    return [
        'id'              => (int)$user['id'],
        'full_name'       => (string)$user['full_name'],
        'email'           => (string)$user['email'],
        'role'            => (string)$user['role'],
        'approval_status' => (string)$user['approval_status'],
        'account_status'  => (string)$user['account_status'],
        'last_login_at'   => $user['last_login_at'] !== null ? (string)$user['last_login_at'] : null,
    ];
}

/**
 * Validate an integer parameter within optional bounds.
 */
function api_validate_int(mixed $raw, string $paramName, int $min = 1, ?int $max = null): int
{
    if (is_int($raw)) {
        $val = $raw;
    } elseif (is_string($raw) && preg_match('/^\d+$/', trim($raw))) {
        $val = (int)trim($raw);
    } else {
        api_error(400, 'INVALID_PARAMETER', "Parameter '{$paramName}' must be a valid integer.");
    }

    if ($val < $min) {
        api_error(400, 'INVALID_PARAMETER', "Parameter '{$paramName}' must be at least {$min}.");
    }
    if ($max !== null && $val > $max) {
        api_error(400, 'INVALID_PARAMETER', "Parameter '{$paramName}' must not exceed {$max}.");
    }

    return $val;
}

/**
 * Validate an optional string parameter against a fixed allowlist.
 *
 * @param string[] $allowed
 */
function api_validate_enum(?string $raw, string $paramName, array $allowed): ?string
{
    if ($raw === null) {
        return null;
    }
    $clean = trim($raw);
    if ($clean === '') {
        return null;
    }
    if (!in_array($clean, $allowed, true)) {
        api_error(
            400,
            'INVALID_PARAMETER',
            "Invalid value for '{$paramName}'. Allowed values: " . implode(', ', $allowed) . '.'
        );
    }
    return $clean;
}

/**
 * Validate an optional YYYY-MM-DD calendar date parameter.
 */
function api_validate_date(?string $raw, string $paramName): ?string
{
    if ($raw === null) {
        return null;
    }
    $clean = trim($raw);
    if ($clean === '') {
        return null;
    }

    $dt = DateTimeImmutable::createFromFormat('Y-m-d', $clean);
    $errors = DateTimeImmutable::getLastErrors();
    $hasErrors = is_array($errors) && ($errors['warning_count'] > 0 || $errors['error_count'] > 0);
    if (!$dt || $hasErrors || $dt->format('Y-m-d') !== $clean) {
        api_error(400, 'INVALID_PARAMETER', "Parameter '{$paramName}' must be a valid date in YYYY-MM-DD format.");
    }

    return $clean;
}

/**
 * Format an account database row into a sanitized API representation.
 *
 * @param array<string, mixed> $row
 * @return array<string, mixed>
 */
function api_format_account(array $row): array
{
    $balance = round((float)$row['balance'], 2);

    return [
        'id'                    => (int)$row['id'],
        'account_number'        => (string)$row['account_number'],
        'masked_account_number' => mask_account_number((string)$row['account_number']),
        'account_type'          => (string)$row['account_type'],
        'balance'               => $balance,
        'formatted_balance'     => format_bdt($balance),
        'currency'              => (string)$row['currency'],
        'interest_rate'         => round((float)$row['interest_rate'], 2),
        'daily_transfer_limit'  => round((float)$row['daily_transfer_limit'], 2),
        'approval_status'       => (string)$row['approval_status'],
        'status'                => (string)$row['status'],
        'is_low_balance'        => $row['status'] !== 'closed' && is_low_balance($balance),
        'last_interest_date'    => $row['last_interest_date'] !== null ? (string)$row['last_interest_date'] : null,
        'created_at'            => (string)$row['created_at'],
    ];
}

/**
 * Execute an API endpoint handler inside a top-level exception boundary
 * so internal errors and stack traces are never exposed to API clients.
 */
function api_run(callable $handler): never
{
    try {
        $handler();
        api_error(500, 'INTERNAL_ERROR', 'Endpoint terminated without producing a response.');
    } catch (Throwable $e) {
        error_log('[FinSmart API Error] ' . $e->getMessage());
        api_error(500, 'INTERNAL_ERROR', 'An internal error occurred while processing your request.');
    }
}
