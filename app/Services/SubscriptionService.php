<?php
namespace App\Services;

use PDO;

class SubscriptionService
{
    public static function getActiveSubscription(PDO $pdo, int $tenantId): ?array
    {
        $st = $pdo->prepare("
            SELECT ts.*, sp.code AS plan_code, sp.name AS plan_name,
                   sp.monthly_price, sp.yearly_price,
                   sp.max_branches, sp.max_users, sp.max_products, sp.features_json
            FROM tenant_subscriptions ts
            JOIN subscription_plans sp ON sp.id = ts.plan_id
            WHERE ts.tenant_id = ?
            ORDER BY ts.id DESC
            LIMIT 1
        ");
        $st->execute([$tenantId]);
        return $st->fetch() ?: null;
    }

    public static function getUsage(PDO $pdo, int $tenantId): array
    {
        $b = $pdo->prepare("SELECT COUNT(*) FROM branches WHERE tenant_id = ? AND is_active = 1");
        $b->execute([$tenantId]);
        $u = $pdo->prepare("SELECT COUNT(*) FROM users WHERE tenant_id = ? AND is_active = 1");
        $u->execute([$tenantId]);
        $p = $pdo->prepare("SELECT COUNT(*) FROM products WHERE tenant_id = ? AND is_active = 1");
        $p->execute([$tenantId]);

        return [
            'branches' => (int)$b->fetchColumn(),
            'users'    => (int)$u->fetchColumn(),
            'products' => (int)$p->fetchColumn(),
        ];
    }

    public static function changePlan(PDO $pdo, int $tenantId, int $planId, string $cycle = 'monthly'): string
    {
        $cycle = ($cycle === 'yearly') ? 'yearly' : 'monthly';
        $plStmt = $pdo->prepare("SELECT * FROM subscription_plans WHERE id = ?");
        $plStmt->execute([$planId]);
        $plan = $plStmt->fetch();
        if (!$plan) {
            throw new \RuntimeException('Selected plan not found.');
        }

        $price = $cycle === 'yearly' ? (float)$plan['yearly_price'] : (float)$plan['monthly_price'];
        $interval = $cycle === 'yearly' ? 'INTERVAL 1 YEAR' : 'INTERVAL 1 MONTH';
        $invNo = 'SUB-' . date('Ymd') . '-' . str_pad((string)random_int(1000, 9999), 4, '0', STR_PAD_LEFT);

        $pdo->beginTransaction();
        try {
            $pdo->prepare("UPDATE tenant_subscriptions SET status = 'cancelled' WHERE tenant_id = ? AND status IN ('active','trial')")
                ->execute([$tenantId]);

            $pdo->prepare("
                INSERT INTO tenant_subscriptions (tenant_id, plan_id, billing_cycle, status, starts_at, expires_at, auto_renew)
                VALUES (?, ?, ?, 'active', CURDATE(), DATE_ADD(CURDATE(), {$interval}), 1)
            ")->execute([$tenantId, $planId, $cycle]);

            $pdo->prepare("UPDATE tenants SET status = 'active' WHERE id = ?")->execute([$tenantId]);

            $pdo->prepare("
                INSERT INTO subscription_invoices (tenant_id, plan_id, invoice_number, amount, status, billed_at, notes)
                VALUES (?, ?, ?, ?, 'paid', NOW(), ?)
            ")->execute([$tenantId, $planId, $invNo, $price, "{$plan['name']} ({$cycle}) subscription"]);

            $pdo->commit();
            return $invNo;
        } catch (\Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
    }
}
