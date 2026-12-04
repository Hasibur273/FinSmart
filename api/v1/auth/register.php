<?php
/**
 * FinSmart REST API v1 - Customer Registration Endpoint
 *
 * POST /api/v1/auth/register.php
 * Headers:
 *   Content-Type: application/json
 *   X-CSRF-Token: <session csrf token>
 * Body:
 *   {
 *     "full_name": "...",
 *     "email": "...",
 *     "phone": "...",
 *     "account_type": "checking" | "savings" | "business",
 *     "address": "...",
 *     "password": "...",
 *     "confirm_password": "..."
 *   }
 */

declare(strict_types=1);

require_once __DIR__ . '/../_bootstrap.php';

api_run(static function (): never {
    api_require_method(['POST']);
    api_require_csrf();

    if (is_logged_in()) {
        api_release_session_lock();
        api_error(409, 'ALREADY_AUTHENTICATED', 'You are already signed in.');
    }

    $body = api_parse_json_body(true);

    $fullName        = is_string($body['full_name'] ?? null) ? trim($body['full_name']) : '';
    $email           = is_string($body['email'] ?? null) ? strtolower(trim($body['email'])) : '';
    $phone           = is_string($body['phone'] ?? null) ? trim($body['phone']) : '';
    $accountType     = is_string($body['account_type'] ?? null) ? trim($body['account_type']) : 'checking';
    $address         = is_string($body['address'] ?? null) ? trim($body['address']) : '';
    $password        = is_string($body['password'] ?? null) ? $body['password'] : '';
    $confirmPassword = is_string($body['confirm_password'] ?? null) ? $body['confirm_password'] : '';

    $errors = [];
    if (mb_strlen($fullName) < 2) {
        $errors[] = 'Full name is required (at least 2 characters).';
    }
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $errors[] = 'Please provide a valid email address.';
    }
    if (mb_strlen($phone) < 7) {
        $errors[] = 'Please provide a valid phone number (at least 7 characters).';
    }
    if (mb_strlen($address) < 5) {
        $errors[] = 'Residential address is required (at least 5 characters).';
    }
    if (!array_key_exists($accountType, INTEREST_RATES)) {
        $errors[] = 'Selected account type is invalid.';
    }
    if (strlen($password) < 8) {
        $errors[] = 'Password must be at least 8 characters long.';
    }
    if ($password !== $confirmPassword) {
        $errors[] = 'Password and confirmation password do not match.';
    }

    if (!empty($errors)) {
        api_release_session_lock();
        api_error(422, 'VALIDATION_ERROR', $errors[0], [], ['errors' => $errors]);
    }

    $pdo = api_get_db();
    $checkStmt = $pdo->prepare('SELECT id FROM users WHERE email = ? LIMIT 1');
    $checkStmt->execute([$email]);
    if ($checkStmt->fetch()) {
        api_release_session_lock();
        api_error(409, 'EMAIL_EXISTS', 'An account with that email address is already registered.');
    }

    try {
        $pdo->beginTransaction();

        $passwordHash = password_hash($password, PASSWORD_DEFAULT);
        $userStmt = $pdo->prepare(
            'INSERT INTO users (full_name, email, phone, password_hash, role, approval_status, account_status, address)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $userStmt->execute([
            $fullName,
            $email,
            $phone,
            $passwordHash,
            'customer',
            'pending',
            'active',
            $address,
        ]);

        $userId        = (int)$pdo->lastInsertId();
        $accountNumber = generate_account_number($pdo);
        $interestRate  = INTEREST_RATES[$accountType];
        $dailyLimit    = $accountType === 'business' ? 25000.00 : 10000.00;

        $acctStmt = $pdo->prepare(
            'INSERT INTO accounts (user_id, account_number, account_type, balance, currency, interest_rate, daily_transfer_limit, approval_status, status)
             VALUES (?, ?, ?, 0.00, ?, ?, ?, ?, ?)'
        );
        $acctStmt->execute([
            $userId,
            $accountNumber,
            $accountType,
            APP_CURRENCY,
            $interestRate,
            $dailyLimit,
            'pending',
            'frozen',
        ]);

        create_notification(
            $pdo,
            $userId,
            'Registration Pending Approval',
            "Your {$accountType} account ({$accountNumber}) has been created and is awaiting administrator approval.",
            'info'
        );
        log_audit($pdo, $userId, 'USER_REGISTERED_PENDING', "Registered pending customer {$email} via API with account {$accountNumber}");

        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('[FinSmart API Register Error] ' . $e->getMessage());
        api_release_session_lock();
        api_error(500, 'REGISTRATION_FAILED', 'Could not complete registration. Please try again.');
    }

    api_release_session_lock();

    api_success([
        'message' => "Registration successful! Your account ({$accountNumber}) is currently pending administrator approval. You will be able to sign in once approved.",
        'user'    => [
            'id'              => $userId,
            'full_name'       => $fullName,
            'email'           => $email,
            'role'            => 'customer',
            'approval_status' => 'pending',
            'account_status'  => 'active',
        ],
        'account' => [
            'account_number'  => $accountNumber,
            'account_type'    => $accountType,
            'currency'        => APP_CURRENCY,
            'approval_status' => 'pending',
            'status'          => 'frozen',
        ],
    ], 201);
});
