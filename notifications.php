<?php
/**
 * FinSmart REST API v1 - Customer Notifications Endpoint
 *
 * GET   /api/v1/notifications.php         (list, or ?id=<id> details)
 * PATCH /api/v1/notifications.php         (mark ?id=<id> or mark_all=true as read)
 */

declare(strict_types=1);

require_once __DIR__ . '/_bootstrap.php';

/**
 * Format a notification row safely.
 *
 * @param array<string, mixed> $n
 * @return array<string, mixed>
 */
function api_format_notification(array $n): array
{
    return [
        'id'                     => (int)$n['id'],
        'related_transaction_id' => $n['related_transaction_id'] !== null ? (int)$n['related_transaction_id'] : null,
        'related_fraud_alert_id' => $n['related_fraud_alert_id'] !== null ? (int)$n['related_fraud_alert_id'] : null,
        'title'                  => (string)$n['title'],
        'message'                => (string)$n['message'],
        'type'                   => (string)$n['type'],
        'is_read'                => (bool)$n['is_read'],
        'read_at'                => $n['read_at'] !== null ? (string)$n['read_at'] : null,
        'created_at'             => (string)$n['created_at'],
    ];
}

api_run(static function (): never {
    api_dispatch_methods([
        'GET' => static function (): never {
            $pdo    = api_get_db();
            $user   = api_require_customer($pdo);
            $userId = (int)$user['id'];

            if (!finsmart_table_exists($pdo, 'notifications')) {
                api_error(503, 'SERVICE_UNAVAILABLE', 'Notifications module is not initialized.');
            }

            $rawId = $_GET['id'] ?? null;
            if ($rawId !== null && trim((string)$rawId) !== '') {
                $notifId = api_validate_int($rawId, 'id', 1);
                $stmt    = $pdo->prepare(
                    'SELECT id, related_transaction_id, related_fraud_alert_id, title, message, type, is_read, read_at, created_at
                     FROM notifications
                     WHERE id = ? AND user_id = ?
                     LIMIT 1'
                );
                $stmt->execute([$notifId, $userId]);
                $row = $stmt->fetch();
                if (!$row) {
                    api_error(404, 'NOTIFICATION_NOT_FOUND', 'Notification not found or unauthorized.');
                }
                api_success(['notification' => api_format_notification($row)], 200);
            }

            $limit      = isset($_GET['limit']) && trim((string)$_GET['limit']) !== ''
                ? api_validate_int($_GET['limit'], 'limit', 1, 50)
                : 25;
            $unreadOnly = isset($_GET['unread_only']) && in_array((string)$_GET['unread_only'], ['1', 'true'], true);

            $whereSql = 'WHERE user_id = ?' . ($unreadOnly ? ' AND is_read = 0' : '');
            $stmt     = $pdo->prepare(
                "SELECT id, related_transaction_id, related_fraud_alert_id, title, message, type, is_read, read_at, created_at
                 FROM notifications
                 {$whereSql}
                 ORDER BY created_at DESC, id DESC
                 LIMIT ?"
            );
            $stmt->bindValue(1, $userId, PDO::PARAM_INT);
            $stmt->bindValue(2, $limit, PDO::PARAM_INT);
            $stmt->execute();
            $notifications = array_map('api_format_notification', $stmt->fetchAll());

            $cntStmt = $pdo->prepare('SELECT COUNT(*) FROM notifications WHERE user_id = ? AND is_read = 0');
            $cntStmt->execute([$userId]);
            $unreadCount = (int)$cntStmt->fetchColumn();

            api_success([
                'unread_count'  => $unreadCount,
                'notifications' => $notifications,
            ], 200);
        },

        'PATCH' => static function (): never {
            $pdo    = api_get_db();
            $user   = api_require_customer($pdo);
            $userId = (int)$user['id'];
            api_require_csrf();

            if (!finsmart_table_exists($pdo, 'notifications')) {
                api_error(503, 'SERVICE_UNAVAILABLE', 'Notifications module is not initialized.');
            }

            $body  = api_parse_json_body(false);
            $rawId = $_GET['id'] ?? ($body['id'] ?? null);

            if ($rawId !== null && trim((string)$rawId) !== '') {
                $notifId = api_validate_int($rawId, 'id', 1);
                api_require_owned_resource(
                    $pdo,
                    'notifications',
                    $notifId,
                    $userId,
                    ['id'],
                    'NOTIFICATION_NOT_FOUND',
                    'Notification not found or unauthorized.'
                );

                $pdo->prepare('UPDATE notifications SET is_read = 1, read_at = COALESCE(read_at, NOW()) WHERE id = ? AND user_id = ?')
                    ->execute([$notifId, $userId]);

                $stmt = $pdo->prepare(
                    'SELECT id, related_transaction_id, related_fraud_alert_id, title, message, type, is_read, read_at, created_at
                     FROM notifications
                     WHERE id = ? AND user_id = ? LIMIT 1'
                );
                $stmt->execute([$notifId, $userId]);

                api_success(['notification' => api_format_notification($stmt->fetch())], 200);
            }

            if (!empty($body['mark_all'])) {
                $upd = $pdo->prepare('UPDATE notifications SET is_read = 1, read_at = COALESCE(read_at, NOW()) WHERE user_id = ? AND is_read = 0');
                $upd->execute([$userId]);
                api_success([
                    'message'      => 'All notifications marked as read.',
                    'marked_count' => $upd->rowCount(),
                ], 200);
            }

            api_error(422, 'VALIDATION_ERROR', "Specify 'id' or set 'mark_all': true.");
        },
    ]);
});
