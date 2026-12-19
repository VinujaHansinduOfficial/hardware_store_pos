<?php
namespace App\Core;

use PDO;
use RuntimeException;

/**
 * Centralized tenant-scoped query helper to enforce strict multi-tenant data isolation.
 */
class TenantScope
{
    public static function id(PDO $pdo): int
    {
        return Tenant::activeId($pdo);
    }

    public static function find(PDO $pdo, string $table, int $id, ?int $tenantId = null): ?array
    {
        $tid = $tenantId ?? self::id($pdo);
        $safeTable = preg_replace('/[^a-zA-Z0-9_]/', '', $table);
        $st = $pdo->prepare("SELECT * FROM `{$safeTable}` WHERE id = ? AND tenant_id = ? LIMIT 1");
        $st->execute([$id, $tid]);
        return $st->fetch() ?: null;
    }

    public static function assertOwns(PDO $pdo, string $table, int $id, ?int $tenantId = null): array
    {
        $row = self::find($pdo, $table, $id, $tenantId);
        if (!$row) {
            throw new RuntimeException("Record #{$id} in {$table} not found for current tenant.");
        }
        return $row;
    }

    public static function toggleActive(PDO $pdo, string $table, int $id, ?int $tenantId = null): bool
    {
        $tid = $tenantId ?? self::id($pdo);
        $safeTable = preg_replace('/[^a-zA-Z0-9_]/', '', $table);
        $st = $pdo->prepare("
            UPDATE `{$safeTable}`
            SET is_active = CASE WHEN is_active = 1 THEN 0 ELSE 1 END
            WHERE id = ? AND tenant_id = ?
        ");
        $st->execute([$id, $tid]);
        return $st->rowCount() > 0;
    }
}
