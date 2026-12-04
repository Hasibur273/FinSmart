<?php
/**
 * FinSmart REST API v1 - Shared Write-Transaction Adapter
 *
 * Bridges JSON API requests (session auth, X-CSRF-Token, Idempotency-Key)
 * directly into the shared includes/transaction_engine.php without duplicating
 * any balance-update or ledger business logic.
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli' && basename($_SERVER['SCRIPT_FILENAME'] ?? '') === basename(__FILE__)) {
    http_response_code(403);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode([
        'success' => false,
        'error'   => [
            'code'    => 'FORBIDDEN',
            'message' => 'Direct access to internal transaction helper is not allowed.',
        ],
    ]);
    exit;
}

require_once __DIR__ . '/../_bootstrap.php';
require_once __DIR__ . '/../../../includes/transaction_engine.php';

/**
 * Validate a monetary amount from JSON body before passing to the shared engine.
 */
function api_txn_validate_amount(mixed $raw): float
{
    if (is_bool($raw) || is_array($raw) || $raw === null) {
        api_error(422, 'INVALID_AMOUNT', 'Please enter a valid positive transaction amount (up to 1,000,000.00).');
    }

    if (is_string($raw)) {
        $trimmed = trim($raw);
        if ($trimmed === '' || !is_numeric($trimmed)) {
            api_error(422, 'INVALID_AMOUNT', 'Please enter a valid positive transaction amount (up to 1,000,000.00).');
        }
        $amount = round((float)$trimmed, 2);
    } elseif (is_int($raw) || is_float($raw)) {
        if (is_float($raw) && (!is_finite($raw))) {
            api_error(422, 'INVALID_AMOUNT', 'Please enter a valid positive transaction amount (up to 1,000,000.00).');
        }
        $amount = round((float)$raw, 2);
    } else {
        api_error(422, 'INVALID_AMOUNT', 'Please enter a valid positive transaction amount (up to 1,000,000.00).');
    }

    if ($amount <= 0 || $amount > 1000000) {
        api_error(422, 'INVALID_AMOUNT', 'Please enter a valid positive transaction amount (up to 1,000,000.00).');
    }

    return $amount;
}

/**
 * Validate optional transaction category against FinSmart's allowed enum.
 */
function api_txn_validate_category(mixed $raw, string $default = 'Others'): string
{
    if ($raw === null) {
        return $default;
    }
    if (!is_string($raw)) {
        api_error(422, 'VALIDATION_ERROR', "Field 'category' must be a string.");
    }
    $clean = trim($raw);
    if ($clean === '') {
        return $default;
    }

    $allowed = ['Food', 'Bills', 'Education', 'Shopping', 'Others'];
    if (!in_array($clean, $allowed, true)) {
        api_error(
            422,
            'VALIDATION_ERROR',
            "Invalid category. Allowed values: " . implode(', ', $allowed) . '.'
        );
    }

    return $clean;
}

/**
 * Validate optional string field from JSON body.
 */
function api_txn_validate_string(mixed $raw, string $field, bool $required = false, int $maxLen = 255): string
{
    if ($raw === null) {
        if ($required) {
            api_error(422, 'VALIDATION_ERROR', "Field '{$field}' is required.");
        }
        return '';
    }
    if (!is_string($raw)) {
        api_error(422, 'VALIDATION_ERROR', "Field '{$field}' must be a string.");
    }

    $trimmed = trim($raw);
    if ($required && $trimmed === '') {
        api_error(422, 'VALIDATION_ERROR', "Field '{$field}' is required.");
    }
    if (mb_strlen($trimmed) > $maxLen) {
        api_error(422, 'VALIDATION_ERROR', "Field '{$field}' must not exceed {$maxLen} characters.");
    }

    return $trimmed;
}

/**
 * Extract and validate optional Idempotency-Key HTTP header.
 */
function api_txn_get_idempotency_key(): ?string
{
    $raw = '';
    if (!empty($_SERVER['HTTP_IDEMPOTENCY_KEY'])) {
        $raw = trim((string)$_SERVER['HTTP_IDEMPOTENCY_KEY']);
    } elseif (function_exists('getallheaders')) {
        $headers = getallheaders();
        if (is_array($headers)) {
            foreach ($headers as $name => $value) {
                if (strcasecmp((string)$name, 'Idempotency-Key') === 0) {
                    $raw = trim((string)$value);
                    break;
                }
            }
        }
    }

    if ($raw === '') {
        return null;
    }

    if (preg_match('/^[A-Za-z0-9._-]{8,128}$/', $raw) !== 1) {
        api_error(
            400,
            'INVALID_PARAMETER',
            'Header Idempotency-Key must be 8 to 128 characters (A-Z, a-z, 0-9, ., _, -).'
        );
    }

    return $raw;
}

/**
 * Format shared transaction engine result into a clean, privacy-safe API payload.
 *
 * @param array<string, mixed> $result
 * @return array<string, mixed>
 */
function api_txn_format_result(array $result, bool $idempotentReplay = false): array
{
    $payload = [
        'action'                  => (string)$result['action'],
        'reference_no'            => (string)$result['reference_no'],
        'transaction_id'          => (int)$result['transaction_id'],
        'account_id'              => (int)$result['account_id'],
        'account_number'          => (string)$result['account_number'],
        'category'                => (string)$result['category'],
        'description'             => (string)$result['description'],
        'amount'                  => (float)$result['amount'],
        'formatted_amount'        => (string)$result['formatted_amount'],
        'balance_before'          => (float)$result['balance_before'],
        'balance_after'           => (float)$result['balance_after'],
        'formatted_balance_after' => (string)$result['formatted_balance_after'],
        'low_balance_warning'     => (bool)$result['low_balance_warning'],
        'idempotent_replay'       => $idempotentReplay,
    ];

    if ($result['action'] === 'transfer') {
        $payload['to_account_number'] = (string)$result['to_account_number'];
        $payload['recipient_name']    = (string)$result['recipient_name'];
    }

    if (isset($result['fraud']) && is_array($result['fraud'])) {
        $payload['fraud_status'] = [
            'risk_level' => (string)($result['fraud']['risk_level'] ?? 'low'),
            'label'      => (string)($result['fraud']['label'] ?? 'Normal'),
            'flagged'    => ($result['fraud']['alert_id'] ?? null) !== null,
        ];
    }

    return $payload;
}

/**
 * Execute a transaction API endpoint through auth, CSRF, JSON parsing,
 * optional Idempotency-Key locking, and finsmart_execute_transaction().
 *
 * @param callable(array<string, mixed>): array<string, mixed> $inputBuilder
 */
function api_txn_handle_post(string $action, callable $inputBuilder): never
{
    api_run(static function () use ($action, $inputBuilder): never {
        api_require_method(['POST']);
        $pdo  = api_get_db();
        $user = api_require_customer($pdo);
        api_require_csrf();

        $body           = api_parse_json_body(true);
        $input          = $inputBuilder($body);
        $idempotencyKey = api_txn_get_idempotency_key();

        $lockHandle  = null;
        $payloadHash = null;

        try {
            if ($idempotencyKey !== null) {
                $idemDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'finsmart_api_idem';
                if (!is_dir($idemDir) && !@mkdir($idemDir, 0700, true) && !is_dir($idemDir)) {
                    api_error(500, 'INTERNAL_ERROR', 'Unable to initialize idempotency store.');
                }

                $scopeHash   = hash('sha256', (int)$user['id'] . '|' . $action . '|' . $idempotencyKey);
                $idemFile    = $idemDir . DIRECTORY_SEPARATOR . $scopeHash . '.json';
                $payloadHash = hash('sha256', (string)json_encode($input, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

                $lockHandle = @fopen($idemFile, 'c+');
                if ($lockHandle === false || !flock($lockHandle, LOCK_EX)) {
                    if ($lockHandle !== false) {
                        fclose($lockHandle);
                    }
                    api_error(500, 'INTERNAL_ERROR', 'Unable to acquire idempotency lock.');
                }

                rewind($lockHandle);
                $existingRaw = stream_get_contents($lockHandle);
                if (is_string($existingRaw) && trim($existingRaw) !== '') {
                    $cached = json_decode($existingRaw, true);
                    if (
                        is_array($cached)
                        && isset($cached['created_at'], $cached['payload_hash'], $cached['data'])
                        && (time() - (int)$cached['created_at']) < 86400
                    ) {
                        if (!hash_equals((string)$cached['payload_hash'], $payloadHash)) {
                            flock($lockHandle, LOCK_UN);
                            fclose($lockHandle);
                            $lockHandle = null;
                            api_error(
                                409,
                                'IDEMPOTENCY_CONFLICT',
                                'Idempotency-Key was already used with different transaction parameters.'
                            );
                        }

                        $replayData                      = $cached['data'];
                        $replayData['idempotent_replay'] = true;

                        flock($lockHandle, LOCK_UN);
                        fclose($lockHandle);
                        $lockHandle = null;

                        api_success($replayData, 200);
                    }
                }
            }

            $result = finsmart_execute_transaction($pdo, $user, $action, $input);
            $data   = api_txn_format_result($result, false);

            if ($lockHandle !== null && $payloadHash !== null) {
                ftruncate($lockHandle, 0);
                rewind($lockHandle);
                fwrite($lockHandle, (string)json_encode([
                    'created_at'   => time(),
                    'payload_hash' => $payloadHash,
                    'data'         => $data,
                ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
                fflush($lockHandle);
                flock($lockHandle, LOCK_UN);
                fclose($lockHandle);
                $lockHandle = null;
            }

            api_success($data, 201);
        } catch (FinSmartTransactionException $e) {
            if ($lockHandle !== null) {
                flock($lockHandle, LOCK_UN);
                fclose($lockHandle);
            }
            api_error($e->getHttpStatus(), $e->getErrorCode(), $e->getMessage());
        } catch (Throwable $e) {
            if ($lockHandle !== null) {
                flock($lockHandle, LOCK_UN);
                fclose($lockHandle);
            }
            throw $e;
        }
    });
}
