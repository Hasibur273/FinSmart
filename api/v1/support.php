<?php
/**
 * FinSmart REST API v1 - Customer Support Tickets Endpoint
 *
 * GET   /api/v1/support.php            (list own tickets, or ?id=<id> details)
 * POST  /api/v1/support.php            (create support ticket)
 * PATCH /api/v1/support.php?id=<id>    (update subject/message on open ticket; admin-only status/reply preserved)
 */

declare(strict_types=1);

require_once __DIR__ . '/_bootstrap.php';

/**
 * Format a support ticket row safely.
 *
 * @param array<string, mixed> $t
 * @return array<string, mixed>
 */
function api_format_ticket(array $t): array
{
    return [
        'id'          => (int)$t['id'],
        'subject'     => (string)$t['subject'],
        'category'    => (string)$t['category'],
        'message'     => (string)$t['message'],
        'status'      => (string)$t['status'],
        'admin_reply' => $t['admin_reply'] !== null ? (string)$t['admin_reply'] : null,
        'created_at'  => (string)$t['created_at'],
        'updated_at'  => (string)$t['updated_at'],
    ];
}

api_run(static function (): never {
    $allowedCategories = ['account', 'transaction', 'loan', 'security', 'general'];

    api_dispatch_methods([
        'GET' => static function (): never {
            $pdo    = api_get_db();
            $user   = api_require_customer($pdo);
            $userId = (int)$user['id'];

            if (!finsmart_table_exists($pdo, 'support_tickets')) {
                api_error(503, 'SERVICE_UNAVAILABLE', 'Support tickets module is not initialized.');
            }

            $rawId = $_GET['id'] ?? null;
            if ($rawId !== null && trim((string)$rawId) !== '') {
                $ticketId = api_validate_int($rawId, 'id', 1);
                $stmt     = $pdo->prepare(
                    'SELECT id, subject, category, message, status, admin_reply, created_at, updated_at
                     FROM support_tickets
                     WHERE id = ? AND user_id = ?
                     LIMIT 1'
                );
                $stmt->execute([$ticketId, $userId]);
                $ticket = $stmt->fetch();
                if (!$ticket) {
                    api_error(404, 'TICKET_NOT_FOUND', 'Support ticket not found or unauthorized.');
                }
                api_success(['ticket' => api_format_ticket($ticket)], 200);
            }

            $stmt = $pdo->prepare(
                'SELECT id, subject, category, message, status, admin_reply, created_at, updated_at
                 FROM support_tickets
                 WHERE user_id = ?
                 ORDER BY created_at DESC, id DESC'
            );
            $stmt->execute([$userId]);
            $tickets = array_map('api_format_ticket', $stmt->fetchAll());

            api_success(['tickets' => $tickets], 200);
        },

        'POST' => static function () use ($allowedCategories): never {
            $pdo    = api_get_db();
            $user   = api_require_customer($pdo);
            $userId = (int)$user['id'];
            api_require_csrf();

            if (!finsmart_table_exists($pdo, 'support_tickets')) {
                api_error(503, 'SERVICE_UNAVAILABLE', 'Support tickets module is not initialized.');
            }

            $body     = api_parse_json_body(true);
            $subject  = is_string($body['subject'] ?? null) ? trim($body['subject']) : '';
            $message  = is_string($body['message'] ?? null) ? trim($body['message']) : '';
            $rawCat   = $body['category'] ?? 'general';
            $category = is_string($rawCat) && in_array(trim($rawCat), $allowedCategories, true)
                ? trim($rawCat)
                : 'general';

            if ($subject === '' || $message === '') {
                api_error(422, 'VALIDATION_ERROR', 'Both subject and message are required.');
            }
            if (mb_strlen($subject) > 150) {
                api_error(422, 'VALIDATION_ERROR', 'Subject must not exceed 150 characters.');
            }

            $pdo->prepare('INSERT INTO support_tickets (user_id, subject, category, message) VALUES (?, ?, ?, ?)')
                ->execute([$userId, $subject, $category, $message]);

            $newId = (int)$pdo->lastInsertId();
            log_audit($pdo, $userId, 'TICKET_CREATED', 'Submitted support ticket via API: ' . $subject);

            $stmt = $pdo->prepare(
                'SELECT id, subject, category, message, status, admin_reply, created_at, updated_at
                 FROM support_tickets
                 WHERE id = ? AND user_id = ? LIMIT 1'
            );
            $stmt->execute([$newId, $userId]);

            api_success(['ticket' => api_format_ticket($stmt->fetch())], 201);
        },

        'PATCH' => static function (): never {
            $pdo    = api_get_db();
            $user   = api_require_customer($pdo);
            $userId = (int)$user['id'];
            api_require_csrf();

            if (!finsmart_table_exists($pdo, 'support_tickets')) {
                api_error(503, 'SERVICE_UNAVAILABLE', 'Support tickets module is not initialized.');
            }

            $body     = api_parse_json_body(true);
            $rawId    = $_GET['id'] ?? ($body['id'] ?? null);
            $ticketId = api_validate_int($rawId, 'id', 1);

            foreach (['status', 'admin_reply', 'user_id'] as $adminField) {
                if (array_key_exists($adminField, $body)) {
                    api_error(403, 'FORBIDDEN', "Field '{$adminField}' is restricted to administrators.");
                }
            }

            $existing = api_require_owned_resource(
                $pdo,
                'support_tickets',
                $ticketId,
                $userId,
                ['id', 'subject', 'message', 'status'],
                'TICKET_NOT_FOUND',
                'Support ticket not found or unauthorized.'
            );

            if ($existing['status'] !== 'open') {
                api_error(409, 'TICKET_LOCKED', 'Only open support tickets can be edited.');
            }

            $subject = array_key_exists('subject', $body)
                ? (is_string($body['subject']) ? trim($body['subject']) : '')
                : (string)$existing['subject'];
            $message = array_key_exists('message', $body)
                ? (is_string($body['message']) ? trim($body['message']) : '')
                : (string)$existing['message'];

            if ($subject === '' || $message === '' || mb_strlen($subject) > 150) {
                api_error(422, 'VALIDATION_ERROR', 'Valid subject (1-150 chars) and non-empty message are required.');
            }

            $pdo->prepare('UPDATE support_tickets SET subject = ?, message = ? WHERE id = ? AND user_id = ?')
                ->execute([$subject, $message, $ticketId, $userId]);

            $stmt = $pdo->prepare(
                'SELECT id, subject, category, message, status, admin_reply, created_at, updated_at
                 FROM support_tickets
                 WHERE id = ? AND user_id = ? LIMIT 1'
            );
            $stmt->execute([$ticketId, $userId]);

            api_success(['ticket' => api_format_ticket($stmt->fetch())], 200);
        },
    ]);
});
