<?php
/**
 * FinSmart - Idempotent, Tracked Database Migration Runner
 *
 * Ensures each numbered SQL migration in database/migrations/ runs at most once,
 * uses an advisory lock to prevent concurrent/partial execution, and never runs
 * destructive DROP/DELETE/TRUNCATE statements.
 *
 * CLI usage:
 *   C:\xampp\php\php.exe C:\xampp\htdocs\FinSmart\database\migrate.php
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli' && realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === realpath(__FILE__)) {
    http_response_code(403);
    exit('Forbidden: FinSmart database migrations can only be executed via CLI.');
}

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/db_health.php';

/**
 * Ensure the schema_migrations tracking table exists.
 */
function finsmart_ensure_migrations_table(PDO $pdo): void
{
    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS `schema_migrations` (
            `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            `version` VARCHAR(20) NOT NULL,
            `filename` VARCHAR(180) NOT NULL,
            `checksum` CHAR(64) NOT NULL,
            `status` ENUM('started', 'applied', 'failed') NOT NULL DEFAULT 'started',
            `executed_at` DATETIME DEFAULT NULL,
            `execution_ms` INT UNSIGNED NOT NULL DEFAULT 0,
            `error_message` VARCHAR(500) DEFAULT NULL,
            `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (`id`),
            UNIQUE KEY `uq_schema_migrations_version` (`version`),
            UNIQUE KEY `uq_schema_migrations_filename` (`filename`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    );
}

/**
 * Split a migration SQL file into individual statements safely while stripping SQL comments.
 *
 * @return string[]
 */
function finsmart_split_sql_statements(string $sql): array
{
    $lines = preg_split('/\R/', $sql) ?: [];
    $clean = [];
    foreach ($lines as $line) {
        if (preg_match('/^\s*--/', $line)) {
            continue;
        }
        $clean[] = $line;
    }
    $joined = implode("\n", $clean);
    $parts  = array_map('trim', explode(';', $joined));
    return array_values(array_filter($parts, static fn(string $s): bool => $s !== ''));
}

/**
 * Run all pending or previously incomplete numbered migrations safely.
 *
 * @return array{
 *   database:string,
 *   applied:string[],
 *   skipped:string[],
 *   repaired:string[],
 *   health:array<string,mixed>
 * }
 */
function finsmart_run_migrations(PDO $pdo, ?string $migrationsDir = null): array
{
    $migrationsDir = $migrationsDir ?? (__DIR__ . '/migrations');
    $activeDb      = (string)($pdo->query('SELECT DATABASE()')->fetchColumn() ?: DB_NAME);

    $lockStmt = $pdo->prepare("SELECT GET_LOCK('finsmart_schema_migrate_lock', 15)");
    $lockStmt->execute();
    if ((int)$lockStmt->fetchColumn() !== 1) {
        throw new RuntimeException('Could not acquire migration advisory lock. Another migration may be running.');
    }

    try {
        finsmart_ensure_migrations_table($pdo);

        $files = glob(rtrim($migrationsDir, '/\\') . '/*.sql') ?: [];
        sort($files, SORT_STRING);

        $existingStmt = $pdo->query('SELECT id, version, filename, checksum, status FROM schema_migrations');
        $existingMap  = [];
        foreach ($existingStmt->fetchAll() as $row) {
            $existingMap[$row['filename']] = $row;
        }

        $applied  = [];
        $skipped  = [];
        $repaired = [];

        foreach ($files as $filePath) {
            $filename = basename($filePath);
            if (!preg_match('/^(\d+)_([a-zA-Z0-9_]+)\.sql$/', $filename, $m)) {
                continue;
            }
            $version  = $m[1];
            $sql      = file_get_contents($filePath);
            if ($sql === false) {
                throw new RuntimeException("Unable to read migration file: {$filename}");
            }
            $checksum = hash('sha256', $sql);

            $prev = $existingMap[$filename] ?? null;
            if ($prev !== null && $prev['status'] === 'applied') {
                $skipped[] = $filename;
                continue;
            }

            $wasIncomplete = ($prev !== null && in_array($prev['status'], ['started', 'failed'], true));
            $statements    = finsmart_split_sql_statements($sql);

            foreach ($statements as $stmt) {
                if (preg_match('/^\s*(DROP|TRUNCATE|DELETE)\b/i', $stmt)) {
                    throw new RuntimeException("Blocked destructive SQL statement in migration {$filename}.");
                }
            }

            if ($prev === null) {
                $pdo->prepare(
                    "INSERT INTO schema_migrations (version, filename, checksum, status)
                     VALUES (?, ?, ?, 'started')"
                )->execute([$version, $filename, $checksum]);
            } else {
                $pdo->prepare(
                    "UPDATE schema_migrations
                     SET checksum = ?, status = 'started', error_message = NULL
                     WHERE id = ?"
                )->execute([$checksum, (int)$prev['id']]);
            }

            $startMs = hrtime(true);
            try {
                foreach ($statements as $stmt) {
                    $pdo->exec($stmt);
                }
                $elapsedMs = (int)round((hrtime(true) - $startMs) / 1_000_000);
                $pdo->prepare(
                    "UPDATE schema_migrations
                     SET status = 'applied', executed_at = NOW(), execution_ms = ?, error_message = NULL
                     WHERE filename = ?"
                )->execute([$elapsedMs, $filename]);

                if ($wasIncomplete) {
                    $repaired[] = $filename;
                } else {
                    $applied[] = $filename;
                }
            } catch (Throwable $e) {
                $err = mb_substr($e->getMessage(), 0, 500);
                $pdo->prepare(
                    "UPDATE schema_migrations
                     SET status = 'failed', error_message = ?
                     WHERE filename = ?"
                )->execute([$err, $filename]);
                throw new RuntimeException("Migration {$filename} failed: {$err}", 0, $e);
            }
        }

        $health = finsmart_check_database_health($pdo, true);
        return [
            'database' => $activeDb,
            'applied'  => $applied,
            'skipped'  => $skipped,
            'repaired' => $repaired,
            'health'   => $health,
        ];
    } finally {
        $pdo->query("SELECT RELEASE_LOCK('finsmart_schema_migrate_lock')");
    }
}

if (PHP_SAPI === 'cli' && realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === realpath(__FILE__)) {
    try {
        try {
            $pdo = Database::connectOrThrow();
        } catch (PDOException $connectEx) {
            // If database does not exist yet on a fresh MySQL instance (error 1049), create it safely.
            if ((int)($connectEx->errorInfo[1] ?? 0) !== 1049) {
                throw $connectEx;
            }
            $serverDsn = sprintf('mysql:host=%s;port=%s;charset=%s', DB_HOST, DB_PORT, DB_CHARSET);
            $serverPdo = new PDO($serverDsn, DB_USER, DB_PASS, [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            ]);
            $dbIdent = '`' . str_replace('`', '``', DB_NAME) . '`';
            $serverPdo->exec("CREATE DATABASE IF NOT EXISTS {$dbIdent} CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
            $serverPdo = null;
            $pdo = Database::connectOrThrow();
        }

        $res = finsmart_run_migrations($pdo);
        echo "FinSmart Migration Runner — Database: {$res['database']}\n";
        echo 'Applied : ' . (empty($res['applied']) ? 'none' : implode(', ', $res['applied'])) . "\n";
        echo 'Repaired: ' . (empty($res['repaired']) ? 'none' : implode(', ', $res['repaired'])) . "\n";
        echo 'Skipped : ' . (empty($res['skipped']) ? 'none' : implode(', ', $res['skipped'])) . "\n";
        echo 'Schema Healthy: ' . ($res['health']['healthy'] ? 'YES' : 'NO') . "\n";
        foreach ($res['health']['table_counts'] as $tbl => $cnt) {
            echo sprintf(" - %-22s : %s\n", $tbl, $cnt === null ? 'MISSING' : "{$cnt} row(s)");
        }
        exit($res['health']['healthy'] ? 0 : 1);
    } catch (Throwable $e) {
        fwrite(STDERR, 'MIGRATION ERROR: ' . $e->getMessage() . "\n");
        exit(1);
    }
}
