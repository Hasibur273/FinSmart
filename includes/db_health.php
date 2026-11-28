<?php
/**
 * FinSmart - Database Health Check & Schema Guard Utility
 *
 * Verifies core and optional module tables safely without locking users out
 * over missing optional tables or stale migration metadata.
 */

declare(strict_types=1);

/**
 * Core 8 FinSmart tables required for authentication, accounts, and ledger operations.
 *
 * @return array<string, string[]>
 */
function finsmart_core_schema(): array
{
    return [
        'users' => [
            'id', 'full_name', 'email', 'phone', 'password_hash', 'role',
            'approval_status', 'account_status', 'approved_by', 'approved_at', 'last_login_at',
        ],
        'accounts' => [
            'id', 'user_id', 'account_number', 'account_type', 'balance', 'currency',
            'interest_rate', 'daily_transfer_limit', 'approval_status', 'status', 'last_interest_date',
        ],
        'transactions' => [
            'id', 'reference_no', 'account_id', 'related_account_id', 'user_id',
            'transaction_type', 'category', 'amount', 'fee', 'balance_before',
            'balance_after', 'description', 'fraud_risk_status', 'status', 'created_at',
        ],
        'savings_goals' => [
            'id', 'user_id', 'account_id', 'goal_name', 'target_amount',
            'current_amount', 'target_date', 'status',
        ],
        'monthly_budgets' => [
            'id', 'user_id', 'category', 'budget_month', 'budget_limit',
            'spent_amount', 'alert_threshold_pct',
        ],
        'scheduled_transfers' => [
            'id', 'user_id', 'from_account_id', 'to_account_id', 'amount',
            'category', 'frequency', 'next_run_date', 'last_run_at', 'status', 'failure_reason',
        ],
        'fraud_alerts' => [
            'id', 'user_id', 'account_id', 'transaction_id', 'alert_type',
            'risk_score', 'risk_level', 'fraud_status', 'description',
            'reviewed_by', 'reviewed_at', 'resolution_notes', 'created_at',
        ],
        'notifications' => [
            'id', 'user_id', 'related_transaction_id', 'related_fraud_alert_id',
            'title', 'message', 'type', 'is_read', 'read_at', 'created_at',
        ],
    ];
}

/**
 * Optional feature-module tables (loans, support tickets, audit trail).
 * Missing optional tables degrade gracefully instead of blocking core sign-in/banking.
 *
 * @return array<string, string[]>
 */
function finsmart_optional_schema(): array
{
    return [
        'loans' => [
            'id', 'user_id', 'account_id', 'loan_reference', 'loan_type',
            'principal_amount', 'interest_rate', 'term_months', 'monthly_payment',
            'remaining_balance', 'purpose', 'status', 'reviewed_by', 'reviewed_at',
        ],
        'support_tickets' => [
            'id', 'user_id', 'subject', 'category', 'message', 'status', 'admin_reply',
        ],
        'audit_logs' => [
            'id', 'user_id', 'action', 'details', 'ip_address', 'created_at',
        ],
    ];
}

/**
 * Canonical FinSmart schema contract: all 11 application tables and their
 * essential columns verified by diagnostics and migrations.
 *
 * @return array<string, string[]>
 */
function finsmart_required_schema(): array
{
    return array_merge(finsmart_core_schema(), finsmart_optional_schema());
}

/**
 * Safely check whether a table exists in the active database (cached per request).
 */
function finsmart_table_exists(PDO $pdo, string $tableName): bool
{
    static $cache = [];

    try {
        $activeDb = (string)($pdo->query('SELECT DATABASE()')->fetchColumn() ?: DB_NAME);
        $key = $activeDb . ':' . $tableName;
        if (array_key_exists($key, $cache)) {
            return $cache[$key];
        }

        $stmt = $pdo->prepare(
            'SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ? LIMIT 1'
        );
        $stmt->execute([$activeDb, $tableName]);
        $cache[$key] = (bool)$stmt->fetchColumn();
        return $cache[$key];
    } catch (Throwable $e) {
        error_log('[FinSmart Table Check Error] ' . $e->getMessage());
        return false;
    }
}

/**
 * Run a comprehensive non-destructive health check against the active database.
 *
 * @return array{
 *   healthy:bool,
 *   core_healthy:bool,
 *   database:string,
 *   missing_tables:string[],
 *   missing_optional_tables:string[],
 *   missing_columns:array<string,string[]>,
 *   incomplete_migrations:array<int,array<string,mixed>>,
 *   applied_migrations:array<int,array<string,mixed>>,
 *   migrations_table_exists:bool,
 *   table_counts:array<string,int|null>
 * }
 */
function finsmart_check_database_health(PDO $pdo, bool $includeExactRowCounts = false): array
{
    $activeDb = (string)($pdo->query('SELECT DATABASE()')->fetchColumn() ?: DB_NAME);
    $core     = finsmart_core_schema();
    $optional = finsmart_optional_schema();
    $schema   = array_merge($core, $optional);

    $tblStmt = $pdo->prepare(
        'SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = ?'
    );
    $tblStmt->execute([$activeDb]);
    $existingTables = array_flip($tblStmt->fetchAll(PDO::FETCH_COLUMN));

    $colStmt = $pdo->prepare(
        'SELECT TABLE_NAME, COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = ?'
    );
    $colStmt->execute([$activeDb]);
    $existingColumns = [];
    foreach ($colStmt->fetchAll() as $row) {
        $existingColumns[$row['TABLE_NAME']][$row['COLUMN_NAME']] = true;
    }

    $missingTables         = [];
    $missingOptionalTables = [];
    $missingCoreTables     = [];
    $missingColumns        = [];
    $missingCoreColumns    = [];
    $tableCounts           = [];

    foreach ($schema as $table => $requiredCols) {
        $isOptional = array_key_exists($table, $optional);
        if (!isset($existingTables[$table])) {
            $missingTables[]     = $table;
            $tableCounts[$table] = null;
            if ($isOptional) {
                $missingOptionalTables[] = $table;
            } else {
                $missingCoreTables[] = $table;
            }
            continue;
        }

        if ($includeExactRowCounts) {
            $tableCounts[$table] = (int)$pdo->query("SELECT COUNT(*) FROM `{$table}`")->fetchColumn();
        } else {
            $tableCounts[$table] = 0;
        }

        $colsMissing = [];
        foreach ($requiredCols as $col) {
            if (!isset($existingColumns[$table][$col])) {
                $colsMissing[] = $col;
            }
        }
        if (!empty($colsMissing)) {
            $missingColumns[$table] = $colsMissing;
            if (!$isOptional) {
                $missingCoreColumns[$table] = $colsMissing;
            }
        }
    }

    $migrationsTableExists = isset($existingTables['schema_migrations']);
    $appliedMigrations     = [];
    $incompleteMigrations  = [];

    if ($migrationsTableExists) {
        $mRows = $pdo->query(
            'SELECT version, filename, status, executed_at, execution_ms, error_message
             FROM schema_migrations
             ORDER BY version ASC, id ASC'
        )->fetchAll();
        foreach ($mRows as $m) {
            if ($m['status'] === 'applied') {
                $appliedMigrations[] = $m;
            } else {
                $incompleteMigrations[] = $m;
            }
        }
    }

    $coreHealthy = empty($missingCoreTables) && empty($missingCoreColumns);
    $healthy     = empty($missingTables) && empty($missingColumns) && empty($incompleteMigrations);

    return [
        'healthy'                 => $healthy,
        'core_healthy'            => $coreHealthy,
        'database'                => $activeDb,
        'missing_tables'          => $missingTables,
        'missing_optional_tables' => $missingOptionalTables,
        'missing_columns'         => $missingColumns,
        'incomplete_migrations'   => $incompleteMigrations,
        'applied_migrations'      => $appliedMigrations,
        'migrations_table_exists' => $migrationsTableExists,
        'table_counts'            => $tableCounts,
    ];
}

/**
 * Verify required schema tables for the current operation (defaults to core tables only).
 * Never blocks on missing optional tables (loans, support_tickets, audit_logs) or stale
 * schema_migrations rows when the required tables and columns are present.
 *
 * @param string[]|null $requiredTables Explicit tables to check, or null for core tables only.
 */
function finsmart_require_healthy_schema(PDO $pdo, ?array $requiredTables = null): void
{
    static $verifiedTables = [];

    $coreSchema    = finsmart_core_schema();
    $fullSchema    = finsmart_required_schema();
    $targetTables  = $requiredTables ?? array_keys($coreSchema);
    $tablesToCheck = [];

    foreach ($targetTables as $tbl) {
        if (isset($fullSchema[$tbl]) && empty($verifiedTables[$tbl])) {
            $tablesToCheck[$tbl] = $fullSchema[$tbl];
        }
    }

    if (empty($tablesToCheck)) {
        return;
    }

    try {
        $activeDb = (string)($pdo->query('SELECT DATABASE()')->fetchColumn() ?: DB_NAME);
        $names    = array_keys($tablesToCheck);
        $ph       = implode(',', array_fill(0, count($names), '?'));

        $tblStmt = $pdo->prepare(
            "SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = ? AND TABLE_NAME IN ({$ph})"
        );
        $tblStmt->execute(array_merge([$activeDb], $names));
        $existingTables = array_flip($tblStmt->fetchAll(PDO::FETCH_COLUMN));

        $colStmt = $pdo->prepare(
            "SELECT TABLE_NAME, COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = ? AND TABLE_NAME IN ({$ph})"
        );
        $colStmt->execute(array_merge([$activeDb], $names));
        $existingColumns = [];
        foreach ($colStmt->fetchAll() as $row) {
            $existingColumns[$row['TABLE_NAME']][$row['COLUMN_NAME']] = true;
        }
    } catch (Throwable $e) {
        // Avoid locking users out with HTTP 500 if information_schema inspection itself fails.
        error_log('[FinSmart Schema Guard Warning] ' . $e->getMessage());
        return;
    }

    $missingTables  = [];
    $missingColumns = [];

    foreach ($tablesToCheck as $tbl => $requiredCols) {
        if (!isset($existingTables[$tbl])) {
            $missingTables[] = $tbl;
            continue;
        }
        $colsMissing = [];
        foreach ($requiredCols as $col) {
            if (!isset($existingColumns[$tbl][$col])) {
                $colsMissing[] = $col;
            }
        }
        if (!empty($colsMissing)) {
            $missingColumns[$tbl] = $colsMissing;
        } else {
            $verifiedTables[$tbl] = true;
        }
    }

    if (empty($missingTables) && empty($missingColumns)) {
        return;
    }

    $issues = [];
    if (!empty($missingTables)) {
        $issues[] = 'Missing required tables: ' . implode(', ', $missingTables);
    }
    if (!empty($missingColumns)) {
        $parts = [];
        foreach ($missingColumns as $tbl => $cols) {
            $parts[] = "{$tbl} (" . implode(', ', $cols) . ')';
        }
        $issues[] = 'Missing required columns: ' . implode('; ', $parts);
    }

    $summary = implode(' | ', $issues);
    error_log(sprintf('[FinSmart Schema Health Error] db=%s %s', $activeDb, $summary));

    if (PHP_SAPI === 'cli') {
        fwrite(STDERR, "FinSmart Schema Error in database \"{$activeDb}\": {$summary}\n");
        fwrite(STDERR, "Import database/finsmart.sql or run: C:\\xampp\\php\\php.exe C:\\xampp\\htdocs\\FinSmart\\database\\migrate.php\n");
        exit(1);
    }

    http_response_code(503);
    $escape = static fn(string $v): string => htmlspecialchars($v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    exit(
        '<div style="font-family:system-ui,-apple-system,sans-serif;max-width:680px;margin:60px auto;padding:28px;border:1px solid #fecaca;background:#fef2f2;border-radius:14px;color:#991b1b;">'
        . '<h2 style="margin-top:0;font-size:20px;">FinSmart Database Setup Required</h2>'
        . '<p style="margin-bottom:10px;">Active database <strong>' . $escape($activeDb) . '</strong> is missing required core schema components:</p>'
        . '<ul style="margin:0 0 14px 18px;padding:0;"><li>' . implode('</li><li>', array_map($escape, $issues)) . '</li></ul>'
        . '<p style="margin-bottom:0;font-size:14px;color:#7f1d1d;">Import <code>database/finsmart.sql</code> in phpMyAdmin or run the non-destructive migration script:<br>'
        . '<code>C:\xampp\php\php.exe C:\xampp\htdocs\FinSmart\database\migrate.php</code></p>'
        . '</div>'
    );
}
