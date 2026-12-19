<?php
namespace App\Services;

use App\Core\Auth;
use App\Core\Security;
use App\Core\Tenant;
use PDO;

class AuditService
{
    public static function log(
        PDO $pdo,
        string $action,
        string $entityType,
        ?int $entityId = null,
        array $details = [],
        ?int $userId = null,
        ?int $tenantId = null
    ): void {
        try {
            $uid = $userId ?? Auth::id();
            $tid = $tenantId ?? Tenant::activeId($pdo);
            $pdo->prepare("
                INSERT INTO audit_logs (tenant_id, user_id, action, entity_type, entity_id, ip_address, details_json, created_at)
                VALUES (?, ?, ?, ?, ?, ?, ?, NOW())
            ")->execute([
                $tid,
                $uid,
                $action,
                $entityType,
                $entityId,
                Security::clientIp(),
                $details ? json_encode($details, JSON_UNESCAPED_SLASHES) : null,
            ]);
        } catch (\Throwable $e) {
            // Audit log failures should never crash primary business flow; log to file
            \App\Core\ErrorHandler::log('AUDIT_ERR', $e->getMessage());
        }
    }
}
