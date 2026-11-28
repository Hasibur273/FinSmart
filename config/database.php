<?php
/**
 * FinSmart - Reusable PDO Database Connection Manager
 *
 * Connects to MySQL (finsmart_db) using PHP PDO with:
 * - Exception error mode (PDO::ERRMODE_EXCEPTION)
 * - Associative fetch mode (PDO::FETCH_ASSOC)
 * - Native prepared statements (PDO::ATTR_EMULATE_PREPARES => false)
 * - utf8mb4 character encoding
 */

declare(strict_types=1);

require_once __DIR__ . '/config.php';

class Database
{
    private static ?PDO $instance = null;

    private function __construct() {}
    private function __clone() {}

    /**
     * Create or return the shared PDO instance, throwing PDOException on failure
     * so callers (such as health checks) can handle connection errors explicitly.
     *
     * @throws PDOException
     */
    public static function connectOrThrow(): PDO
    {
        if (self::$instance === null) {
            $dsn = sprintf(
                'mysql:host=%s;port=%s;dbname=%s;charset=%s',
                DB_HOST,
                DB_PORT,
                DB_NAME,
                DB_CHARSET
            );

            $options = [
                PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES   => false,
            ];

            self::$instance = new PDO($dsn, DB_USER, DB_PASS, $options);
        }

        return self::$instance;
    }

    /**
     * Return sanitized connection metadata (never includes password).
     *
     * @return array{driver:string, host:string, port:string, database:string, charset:string}
     */
    public static function getConnectionInfo(): array
    {
        return [
            'driver'   => 'mysql',
            'host'     => DB_HOST,
            'port'     => DB_PORT,
            'database' => DB_NAME,
            'charset'  => DB_CHARSET,
        ];
    }

    /**
     * Returns the shared PDO instance and handles connection errors safely
     * without exposing credentials or internal stack traces to end users.
     */
    public static function getConnection(): PDO
    {
        try {
            return self::connectOrThrow();
        } catch (PDOException $e) {
            error_log(sprintf(
                'FinSmart DB Connection Error (host=%s port=%s db=%s): %s',
                DB_HOST,
                DB_PORT,
                DB_NAME,
                $e->getMessage()
            ));

            if (PHP_SAPI === 'cli') {
                fwrite(STDERR, 'Database connection failed. Check MySQL/MariaDB service on ' . DB_HOST . ':' . DB_PORT . ' and database "' . DB_NAME . '".' . PHP_EOL);
                exit(1);
            }

            http_response_code(500);
            exit(
                '<div style="font-family:system-ui,-apple-system,sans-serif;max-width:620px;margin:60px auto;padding:28px;border:1px solid #fecaca;background:#fef2f2;border-radius:14px;color:#991b1b;">'
                . '<h2 style="margin-top:0;font-size:20px;">Database Service Unavailable</h2>'
                . '<p style="margin-bottom:10px;">FinSmart could not connect to database <strong>'
                . htmlspecialchars(DB_NAME, ENT_QUOTES, 'UTF-8') . '</strong> on <code>'
                . htmlspecialchars(DB_HOST . ':' . DB_PORT, ENT_QUOTES, 'UTF-8') . '</code>.</p>'
                . '<p style="margin-bottom:0;font-size:14px;color:#7f1d1d;">Please ensure XAMPP MariaDB/MySQL is running and run <code>database/migrate.php</code> (or check <code>test_db.php</code>).</p>'
                . '</div>'
            );
        }
    }
}

/**
 * Convenience procedural helper for obtaining the shared PDO instance.
 */
function getDB(): PDO
{
    return Database::getConnection();
}

/**
 * Execute a prepared SQL statement safely and return the PDOStatement.
 */
function db_execute(string $sql, array $params = []): PDOStatement
{
    $stmt = getDB()->prepare($sql);
    $stmt->execute($params);
    return $stmt;
}
