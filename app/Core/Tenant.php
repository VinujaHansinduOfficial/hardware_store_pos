<?php
namespace App\Core;

use PDO;
use RuntimeException;

class Tenant
{
    public static function activeId(PDO $pdo): int
    {
        if (session_status() === PHP_SESSION_NONE) {
            session_start();
        }
        if (!empty($_SESSION['active_tenant_id'])) {
            return (int)$_SESSION['active_tenant_id'];
        }
        $u = Auth::user();
        if (!empty($u['tenant_id'])) {
            $_SESSION['active_tenant_id'] = (int)$u['tenant_id'];
            return (int)$u['tenant_id'];
        }
        $_SESSION['active_tenant_id'] = 1;
        return 1;
    }

    public static function setActive(int $tenantId): void
    {
        if (session_status() === PHP_SESSION_NONE) {
            session_start();
        }
        $_SESSION['active_tenant_id'] = $tenantId;
    }

    public static function current(PDO $pdo): ?array
    {
        $st = $pdo->prepare("SELECT * FROM tenants WHERE id = ?");
        $st->execute([self::activeId($pdo)]);
        return $st->fetch() ?: null;
    }

    /**
     * Provisions a brand-new SaaS hardware store tenant with default branch, warehouse, admin user, and trial subscription.
     */
    public static function provision(
        PDO $pdo,
        string $businessName,
        string $slug,
        string $ownerEmail,
        string $phone,
        int $planId,
        string $adminUsername,
        string $adminPassword
    ): int {
        $slug = strtolower(preg_replace('/[^a-z0-9-]+/', '-', trim($slug)));
        if ($businessName === '' || $slug === '' || $adminUsername === '' || strlen($adminPassword) < 6) {
            throw new RuntimeException('Business name, slug, admin username, and password (6+ chars) are required.');
        }

        $adminRoleId = (int)$pdo->query("SELECT id FROM roles WHERE name = 'Admin' LIMIT 1")->fetchColumn();

        $startedTx = !$pdo->inTransaction();
        if ($startedTx) $pdo->beginTransaction();
        try {
            $pdo->prepare("
                INSERT INTO tenants (slug, business_name, owner_email, phone, currency, timezone, status, trial_ends_at)
                VALUES (?, ?, ?, ?, ?, 'Asia/Colombo', 'trial', DATE_ADD(CURDATE(), INTERVAL 14 DAY))
            ")->execute([$slug, $businessName, $ownerEmail ?: null, $phone ?: null, CURRENCY]);
            $tid = (int)$pdo->lastInsertId();

            $bCode = strtoupper('BR-' . substr($slug, 0, 12) . '-' . $tid);
            $pdo->prepare("
                INSERT INTO branches (tenant_id, code, name, phone, address, is_default, is_active)
                VALUES (?, ?, ?, ?, 'Headquarters', 1, 1)
            ")->execute([$tid, $bCode, $businessName . ' — Main', $phone ?: null]);
            $bid = (int)$pdo->lastInsertId();

            $wCode = strtoupper('WH-' . substr($slug, 0, 12) . '-' . $tid);
            $pdo->prepare("
                INSERT INTO warehouses (tenant_id, branch_id, code, name, location, is_default, is_active)
                VALUES (?, ?, ?, 'Main Store & Yard', 'Ground Floor', 1, 1)
            ")->execute([$tid, $bid, $wCode]);

            $pdo->prepare("
                INSERT INTO users (tenant_id, role_id, branch_id, full_name, username, email, password_hash, is_active)
                VALUES (?, ?, ?, ?, ?, ?, ?, 1)
            ")->execute([$tid, $adminRoleId, $bid, $businessName . ' Owner', $adminUsername, $ownerEmail ?: null, password_hash($adminPassword, PASSWORD_DEFAULT)]);

            $pdo->prepare("
                INSERT INTO tenant_subscriptions (tenant_id, plan_id, billing_cycle, status, starts_at, expires_at, auto_renew)
                VALUES (?, ?, 'monthly', 'trial', CURDATE(), DATE_ADD(CURDATE(), INTERVAL 14 DAY), 1)
            ")->execute([$tid, $planId]);

            // Seed default settings & notification channel for the newly provisioned tenant
            $pdo->prepare("INSERT IGNORE INTO store_settings (tenant_id, setting_key, setting_value) VALUES (?, 'tax_rate', '0.00'), (?, 'po_approval_threshold', '100000.00')")
                ->execute([$tid, $tid]);
            $pdo->prepare("INSERT IGNORE INTO notification_channels (tenant_id, channel, is_enabled, config_json) VALUES (?, 'in_app', 1, '{}')")
                ->execute([$tid]);

            if ($startedTx) $pdo->commit();
            return $tid;
        } catch (\Throwable $e) {
            if ($startedTx && $pdo->inTransaction()) $pdo->rollBack();
            throw $e;
        }
    }
}
