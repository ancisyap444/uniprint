<?php
declare(strict_types=1);

namespace UniPrint\Controllers;

use UniPrint\Core\ApiException;
use UniPrint\Core\Database;
use UniPrint\Core\Request;

/** /api/notifications — the bell icon. The page polls GET every 15 seconds. */
final class NotificationController
{
    public function index(Request $r): array
    {
        $limit = max(1, min(50, (int) ($r->query['limit'] ?? 15)));
        $items = Database::all(
            "SELECT id, title, body, link, read_at, created_at FROM notifications
              WHERE user_id = ? ORDER BY id DESC LIMIT $limit",
            [$r->userId()]
        );
        $unread = (int) Database::value('SELECT COUNT(*) FROM notifications WHERE user_id = ? AND read_at IS NULL', [$r->userId()]);
        return [
            'unread_count' => $unread,
            'items' => array_map(fn ($n) => ['id' => (int) $n['id'], 'read' => $n['read_at'] !== null] + $n, $items),
        ];
    }

    public function markRead(Request $r): array
    {
        $n = Database::update(
            'notifications',
            ['read_at' => date('Y-m-d H:i:s')],
            'id = ? AND user_id = ? AND read_at IS NULL',
            [(int) $r->params['id'], $r->userId()]
        );
        if ($n === 0 && !Database::value('SELECT 1 FROM notifications WHERE id = ? AND user_id = ?', [(int) $r->params['id'], $r->userId()])) {
            throw ApiException::notFound('Notification not found.');
        }
        return ['ok' => true];
    }

    public function markAllRead(Request $r): array
    {
        $n = Database::update('notifications', ['read_at' => date('Y-m-d H:i:s')], 'user_id = ? AND read_at IS NULL', [$r->userId()]);
        return ['ok' => true, 'marked' => $n];
    }
}
