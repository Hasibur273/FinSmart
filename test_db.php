<?php
/**
 * FinSmart - Database Connection & Schema Verification Test Page
 * Run in browser: http://localhost/FinSmart/test_db.php
 * Or via CLI:     C:\xampp\php\php.exe C:\xampp\htdocs\FinSmart\test_db.php
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    require_once __DIR__ . '/includes/auth.php';
    require_role('admin');
}

require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/includes/db_health.php';

$expectedTables = array_keys(finsmart_required_schema());
$expectedTables[] = 'schema_migrations';

$status = [
    'connected'     => false,
    'database'      => DB_NAME,
    'host'          => DB_HOST,
    'charset'       => DB_CHARSET,
    'mysql_version' => null,
    'server_time'   => null,
    'pdo_driver'    => null,
    'error_message' => null,
    'tables'        => [],
    'user_counts'   => [],
    'health'        => null,
];

try {
    $pdo = Database::connectOrThrow();
    $status['connected']  = true;
    $status['pdo_driver'] = (string)$pdo->getAttribute(PDO::ATTR_DRIVER_NAME);

    // Verify active database, MySQL version, charset, and server timestamp via prepared statement
    $infoStmt = $pdo->prepare(
        'SELECT DATABASE() AS db_name, VERSION() AS mysql_version, @@character_set_database AS db_charset, NOW() AS server_time'
    );
    $infoStmt->execute();
    $info = $infoStmt->fetch();

    if ($info) {
        $status['database']      = (string)$info['db_name'];
        $status['mysql_version'] = (string)$info['mysql_version'];
        $status['charset']       = (string)$info['db_charset'];
        $status['server_time']   = (string)$info['server_time'];
    }

    $health = finsmart_check_database_health($pdo, true);
    $status['health'] = $health;

    // Check which expected tables exist using a prepared statement on information_schema
    $tblStmt = $pdo->prepare(
        'SELECT TABLE_NAME
         FROM information_schema.TABLES
         WHERE TABLE_SCHEMA = ?'
    );
    $tblStmt->execute([$status['database']]);
    $foundTables = [];
    foreach ($tblStmt->fetchAll() as $row) {
        $foundTables[$row['TABLE_NAME']] = true;
    }

    foreach ($expectedTables as $tableName) {
        $exists = isset($foundTables[$tableName]);
        $exactCount = $health['table_counts'][$tableName] ?? null;
        if ($exists && $exactCount === null) {
            $cntStmt = $pdo->prepare("SELECT COUNT(*) FROM `{$tableName}`");
            $cntStmt->execute();
            $exactCount = (int)$cntStmt->fetchColumn();
        }
        $status['tables'][] = [
            'name'   => $tableName,
            'exists' => $exists,
            'rows'   => $exactCount,
        ];
    }

    // Sample prepared statement query verifying customer approval statuses
    if (isset($foundTables['users'])) {
        $userStmt = $pdo->prepare('SELECT COUNT(*) FROM users WHERE approval_status = ?');
        foreach (['approved', 'pending', 'rejected'] as $approvalState) {
            $userStmt->execute([$approvalState]);
            $status['user_counts'][$approvalState] = (int)$userStmt->fetchColumn();
        }
    }
} catch (PDOException $e) {
    error_log('FinSmart DB Test Page Error: ' . $e->getMessage());
    $status['connected'] = false;
    $status['error_message'] = 'Unable to connect to MySQL database "' . DB_NAME . '" on "' . DB_HOST . '".';
}

// Clean CLI output if invoked via php.exe
if (PHP_SAPI === 'cli') {
    if ($status['connected']) {
        echo "SUCCESS: Connected to {$status['database']} on {$status['host']} (MySQL {$status['mysql_version']}, charset {$status['charset']})\n";
        foreach ($status['tables'] as $t) {
            echo sprintf(" - %-22s : %s\n", $t['name'], $t['exists'] ? "OK ({$t['rows']} rows)" : 'MISSING');
        }
        echo 'Schema Health: ' . (($status['health']['healthy'] ?? false) ? 'HEALTHY' : 'ISSUES FOUND') . "\n";
        exit(($status['health']['healthy'] ?? false) ? 0 : 1);
    }
    fwrite(STDERR, "ERROR: {$status['error_message']}\n");
    exit(1);
}

$escape = static fn(?string $v): string => htmlspecialchars((string)$v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Database Connection Test | FinSmart</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css" rel="stylesheet">
</head>
<body class="bg-light py-5">
<div class="container" style="max-width: 820px;">
    <div class="card border-0 shadow-sm rounded-4 overflow-hidden">
        <div class="card-header bg-dark text-white p-4 d-flex justify-content-between align-items-center">
            <div>
                <h1 class="h4 fw-bold mb-1">FinSmart PDO Database Verification</h1>
                <div class="small text-white-50">XAMPP Localhost Connection &amp; Prepared Statement Diagnostics</div>
            </div>
            <?php if ($status['connected']): ?>
                <span class="badge bg-success fs-6 rounded-pill px-3 py-2">
                    <i class="bi bi-check-circle-fill me-1"></i> Connected
                </span>
            <?php else: ?>
                <span class="badge bg-danger fs-6 rounded-pill px-3 py-2">
                    <i class="bi bi-x-circle-fill me-1"></i> Disconnected
                </span>
            <?php endif; ?>
        </div>

        <div class="card-body p-4">
            <?php if ($status['connected']): ?>
                <?php if (($status['health']['healthy'] ?? false) === true): ?>
                    <div class="alert alert-success border-0 rounded-3 mb-4">
                        <i class="bi bi-shield-check me-2"></i>
                        PHP PDO successfully connected to <strong><?= $escape($status['database']) ?></strong> and all 11 FinSmart schema tables are healthy.
                    </div>
                <?php else: ?>
                    <div class="alert alert-warning border-0 rounded-3 mb-4">
                        <h2 class="h6 fw-bold mb-1"><i class="bi bi-exclamation-triangle me-1"></i> Connected, but Schema Repair Needed</h2>
                        <p class="small mb-2">
                            Database <strong><?= $escape($status['database']) ?></strong> is missing one or more required/optional tables or columns.
                            Run the non-destructive migration script to create any missing tables without affecting existing data:
                        </p>
                        <pre class="bg-dark text-white rounded-3 p-2 small mb-0">C:\xampp\php\php.exe C:\xampp\htdocs\FinSmart\database\migrate.php</pre>
                    </div>
                <?php endif; ?>

                <div class="row g-3 mb-4">
                    <div class="col-sm-6 col-md-3">
                        <div class="p-3 bg-light rounded-3 border h-100">
                            <div class="small text-muted">Host / Driver</div>
                            <div class="fw-bold"><?= $escape($status['host']) ?> (<?= $escape($status['pdo_driver']) ?>)</div>
                        </div>
                    </div>
                    <div class="col-sm-6 col-md-3">
                        <div class="p-3 bg-light rounded-3 border h-100">
                            <div class="small text-muted">Active Database</div>
                            <div class="fw-bold"><?= $escape($status['database']) ?></div>
                        </div>
                    </div>
                    <div class="col-sm-6 col-md-3">
                        <div class="p-3 bg-light rounded-3 border h-100">
                            <div class="small text-muted">Charset</div>
                            <div class="fw-bold"><?= $escape($status['charset']) ?></div>
                        </div>
                    </div>
                    <div class="col-sm-6 col-md-3">
                        <div class="p-3 bg-light rounded-3 border h-100">
                            <div class="small text-muted">MySQL Version</div>
                            <div class="fw-bold"><?= $escape($status['mysql_version']) ?></div>
                        </div>
                    </div>
                </div>

                <h2 class="h6 fw-bold mb-3">Schema Tables Verification (<?= count($status['tables']) ?> Expected Tables)</h2>
                <div class="table-responsive mb-4">
                    <table class="table table-sm table-bordered align-middle mb-0">
                        <thead class="table-light">
                            <tr>
                                <th>Table Name</th>
                                <th>Status</th>
                                <th class="text-end">Row Count</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($status['tables'] as $t): ?>
                                <tr>
                                    <td class="font-monospace fw-semibold"><?= $escape($t['name']) ?></td>
                                    <td>
                                        <?php if ($t['exists']): ?>
                                            <span class="badge bg-success-subtle text-success border border-success-subtle">Present</span>
                                        <?php else: ?>
                                            <span class="badge bg-danger-subtle text-danger border border-danger-subtle">Missing</span>
                                        <?php endif; ?>
                                    </td>
                                    <td class="text-end"><?= $t['exists'] ? (int)$t['rows'] : '—' ?></td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>

                <?php if (!empty($status['user_counts'])): ?>
                    <h2 class="h6 fw-bold mb-2">Prepared Statement Query Check (<code>users.approval_status</code>)</h2>
                    <div class="d-flex flex-wrap gap-2 mb-3">
                        <span class="badge bg-success-subtle text-success border border-success-subtle px-3 py-2">
                            Approved: <?= (int)($status['user_counts']['approved'] ?? 0) ?>
                        </span>
                        <span class="badge bg-warning-subtle text-warning-emphasis border border-warning-subtle px-3 py-2">
                            Pending: <?= (int)($status['user_counts']['pending'] ?? 0) ?>
                        </span>
                        <span class="badge bg-danger-subtle text-danger border border-danger-subtle px-3 py-2">
                            Rejected: <?= (int)($status['user_counts']['rejected'] ?? 0) ?>
                        </span>
                    </div>
                <?php endif; ?>

                <div class="small text-muted">Server time: <?= $escape($status['server_time']) ?></div>
            <?php else: ?>
                <div class="alert alert-danger border-0 rounded-3 mb-4">
                    <h2 class="h6 fw-bold mb-1">Connection Failed</h2>
                    <p class="mb-0 small"><?= $escape($status['error_message']) ?></p>
                </div>
                <h2 class="h6 fw-bold">Troubleshooting &amp; Fresh Setup Checklist:</h2>
                <ol class="small text-muted mb-0">
                    <li>Open the <strong>XAMPP Control Panel</strong> and start <strong>Apache</strong> and <strong>MySQL</strong> (port 3306).</li>
                    <li>Open <code>http://localhost/phpmyadmin</code>, create or select <code>finsmart_db</code>, and import <code>database/finsmart.sql</code> (creates all 11 tables and demo seed accounts).</li>
                    <li>Optionally run the idempotent migration runner to register/repair tables safely without deleting existing data:<br>
                        <code>C:\xampp\php\php.exe C:\xampp\htdocs\FinSmart\database\migrate.php</code></li>
                    <li>Verify <code>config/config.php</code> matches your MySQL credentials (default XAMPP: host <code>localhost</code>, user <code>root</code>, empty password).</li>
                </ol>
            <?php endif; ?>
        </div>

        <div class="card-footer bg-white p-3 d-flex justify-content-between align-items-center">
            <a href="index.php" class="btn btn-sm btn-outline-secondary rounded-pill px-3">Back to Home</a>
            <a href="test_db.php" class="btn btn-sm btn-primary rounded-pill px-3">Re-run Test</a>
        </div>
    </div>
</div>
</body>
</html>
