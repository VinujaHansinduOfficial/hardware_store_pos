<?php
namespace App\Services;

use PDO;

class NotificationService
{
    public static function emit(
        PDO $pdo,
        string $type,
        string $title,
        string $message,
        ?string $linkUrl,
        int $tenantId,
        ?int $userId = null
    ): int {
        try {
            $pdo->prepare("
                INSERT INTO notifications (tenant_id, user_id, type, title, message, link_url, is_read, created_at)
                VALUES (?, ?, ?, ?, ?, ?, 0, NOW())
            ")->execute([$tenantId, $userId, $type, $title, $message, $linkUrl]);
            return (int)$pdo->lastInsertId();
        } catch (\Throwable $e) {
            return 0;
        }
    }

    public static function unreadCount(PDO $pdo, int $tenantId, ?int $userId = null): int
    {
        try {
            $st = $pdo->prepare("
                SELECT COUNT(*) FROM notifications
                WHERE tenant_id = ? AND is_read = 0 AND (user_id IS NULL OR user_id = ?)
            ");
            $st->execute([$tenantId, (int)$userId]);
            return (int)$st->fetchColumn();
        } catch (\Throwable $e) {
            return 0;
        }
    }

    public static function listForUser(PDO $pdo, int $tenantId, ?int $userId = null, int $limit = 60): array
    {
        $st = $pdo->prepare("
            SELECT * FROM notifications
            WHERE tenant_id = ? AND (user_id IS NULL OR user_id = ?)
            ORDER BY is_read ASC, id DESC
            LIMIT ?
        ");
        $st->bindValue(1, $tenantId, PDO::PARAM_INT);
        $st->bindValue(2, (int)$userId, PDO::PARAM_INT);
        $st->bindValue(3, $limit, PDO::PARAM_INT);
        $st->execute();
        return $st->fetchAll();
    }

    public static function markAllRead(PDO $pdo, int $tenantId, ?int $userId = null): void
    {
        $pdo->prepare("UPDATE notifications SET is_read = 1 WHERE tenant_id = ? AND (user_id IS NULL OR user_id = ?)")
            ->execute([$tenantId, (int)$userId]);
    }

    /**
     * Scans live operational conditions and emits deduplicated daily alerts.
     */
    public static function syncOperationalAlerts(PDO $pdo, int $tenantId): int
    {
        $created = 0;
        $hasToday = static function (PDO $pdo, int $tid, string $type): bool {
            $st = $pdo->prepare("SELECT id FROM notifications WHERE tenant_id = ? AND type = ? AND DATE(created_at) = CURDATE() LIMIT 1");
            $st->execute([$tid, $type]);
            return (bool)$st->fetch();
        };

        // Low stock
        $ls = $pdo->prepare("SELECT COUNT(*) FROM products WHERE tenant_id = ? AND is_active = 1 AND stock_qty <= reorder_level");
        $ls->execute([$tenantId]);
        $lowCnt = (int)$ls->fetchColumn();
        if ($lowCnt > 0 && !$hasToday($pdo, $tenantId, 'low_stock')) {
            self::emit($pdo, 'low_stock', "{$lowCnt} Low-Stock Item(s)", "Active hardware items are at or below their reorder level.", '/modules/inventory/low_stock.php', $tenantId);
            $created++;
        }

        // Overdue credit accounts
        $ov = $pdo->prepare("
            SELECT COUNT(*) FROM customers c
            WHERE c.tenant_id = ? AND c.outstanding_balance > 0
              AND EXISTS (
                  SELECT 1 FROM sales s
                  WHERE s.customer_id = c.id AND s.status = 'outstanding'
                    AND DATEDIFF(CURDATE(), DATE(s.sale_date)) > COALESCE(c.credit_days, 30)
              )
        ");
        $ov->execute([$tenantId]);
        $ovCnt = (int)$ov->fetchColumn();
        if ($ovCnt > 0 && !$hasToday($pdo, $tenantId, 'overdue_credit')) {
            self::emit($pdo, 'overdue_credit', "{$ovCnt} Overdue Credit Account(s)", "Customer accounts have passed configured credit days.", '/modules/customers/outstanding.php', $tenantId);
            $created++;
        }

        return $created;
    }
}
