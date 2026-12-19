<?php
namespace App\Services;

use PDO;
use RuntimeException;

/**
 * Commercial SaaS Subscription Management:
 * - Plan lookup & usage tracking
 * - Server-side quota enforcement (max_branches, max_users, max_products)
 * - Feature-flag gating per subscription tier
 * - Active/suspended/expired tenant verification
 */
class SubscriptionService
{
    public static function getActiveSubscription(PDO $pdo, int $tenantId): ?array
    {
        $st = $pdo->prepare("
            SELECT ts.*, sp.code AS plan_code, sp.name AS plan_name,
                   sp.monthly_price, sp.yearly_price,
                   sp.max_branches, sp.max_users, sp.max_products,
                   sp.features_json, sp.feature_flags_json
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

    /**
     * Asserts that a tenant is active (not suspended and subscription not expired).
     */
    public static function assertTenantActive(PDO $pdo, int $tenantId): void
    {
        $st = $pdo->prepare("SELECT id, business_name, status, suspended_reason FROM tenants WHERE id = ? LIMIT 1");
        $st->execute([$tenantId]);
        $tenant = $st->fetch();
        if (!$tenant) {
            throw new RuntimeException('Store tenant account not found.');
        }
        if ($tenant['status'] === 'suspended') {
            $reason = trim((string)($tenant['suspended_reason'] ?? ''));
            throw new RuntimeException('Tenant account is suspended' . ($reason !== '' ? ": {$reason}" : '. Contact platform support.'));
        }

        $sub = self::getActiveSubscription($pdo, $tenantId);
        if ($sub) {
            if ($sub['status'] === 'expired' || $sub['status'] === 'cancelled') {
                throw new RuntimeException("Subscription ({$sub['plan_name']}) is {$sub['status']}. Renew your plan to continue.");
            }
            if (!empty($sub['expires_at']) && strtotime((string)$sub['expires_at']) < strtotime(date('Y-m-d'))) {
                throw new RuntimeException("Subscription ({$sub['plan_name']}) expired on {$sub['expires_at']}. Renew your plan to continue.");
            }
        }
    }

    /**
     * Enforces subscription plan quota before creating a new branch, user, or product.
     *
     * @param string $resource One of: 'branches', 'users', 'products'
     */
    public static function assertWithinQuota(PDO $pdo, int $tenantId, string $resource): void
    {
        self::assertTenantActive($pdo, $tenantId);

        $map = [
            'branches' => ['max_branches', 'branches'],
            'users'    => ['max_users', 'staff accounts'],
            'products' => ['max_products', 'active catalog SKUs'],
        ];
        if (!isset($map[$resource])) {
            throw new RuntimeException("Unknown quota resource: {$resource}");
        }

        $sub = self::getActiveSubscription($pdo, $tenantId);
        if (!$sub) {
            return;
        }

        [$col, $label] = $map[$resource];
        $limit = (int)($sub[$col] ?? 0);
        if ($limit <= 0 || $limit >= 999999) {
            return;
        }

        $usage = self::getUsage($pdo, $tenantId);
        $used = (int)($usage[$resource] ?? 0);
        if ($used >= $limit) {
            throw new RuntimeException("Plan quota reached: your {$sub['plan_name']} plan allows up to {$limit} {$label} (currently {$used}). Upgrade under SaaS -> Subscriptions.");
        }
    }

    /**
     * Returns whether a structured feature flag is enabled on the tenant's active subscription plan.
     */
    public static function hasFeature(PDO $pdo, int $tenantId, string $featureKey): bool
    {
        $sub = self::getActiveSubscription($pdo, $tenantId);
        if (!$sub) {
            return true;
        }
        $flags = json_decode((string)($sub['feature_flags_json'] ?? ''), true);
        if (!is_array($flags)) {
            return true;
        }
        return !empty($flags[$featureKey]);
    }

    public static function assertFeatureEnabled(PDO $pdo, int $tenantId, string $featureKey, string $humanName = ''): void
    {
        self::assertTenantActive($pdo, $tenantId);
        if (!self::hasFeature($pdo, $tenantId, $featureKey)) {
            $sub = self::getActiveSubscription($pdo, $tenantId);
            $plan = $sub ? $sub['plan_name'] : 'current';
            $label = $humanName ?: $featureKey;
            throw new RuntimeException("Feature '{$label}' is not included in the {$plan} plan. Upgrade your subscription to unlock it.");
        }
    }

    public static function changePlan(PDO $pdo, int $tenantId, int $planId, string $cycle = 'monthly'): string
    {
        $cycle = ($cycle === 'yearly') ? 'yearly' : 'monthly';
        $plStmt = $pdo->prepare("SELECT * FROM subscription_plans WHERE id = ?");
        $plStmt->execute([$planId]);
        $plan = $plStmt->fetch();
        if (!$plan) {
            throw new RuntimeException('Selected plan not found.');
        }

        $price = $cycle === 'yearly' ? (float)$plan['yearly_price'] : (float)$plan['monthly_price'];
        $interval = $cycle === 'yearly' ? 'INTERVAL 1 YEAR' : 'INTERVAL 1 MONTH';
        $invNo = 'SUB-' . date('Ymd') . '-' . str_pad((string)random_int(1000, 9999), 4, '0', STR_PAD_LEFT);

        $startedTx = !$pdo->inTransaction();
        if ($startedTx) $pdo->beginTransaction();
        try {
            $pdo->prepare("UPDATE tenant_subscriptions SET status = 'cancelled' WHERE tenant_id = ? AND status IN ('active','trial')")
                ->execute([$tenantId]);

            $pdo->prepare("
                INSERT INTO tenant_subscriptions (tenant_id, plan_id, billing_cycle, status, starts_at, expires_at, auto_renew)
                VALUES (?, ?, ?, 'active', CURDATE(), DATE_ADD(CURDATE(), {$interval}), 1)
            ")->execute([$tenantId, $planId, $cycle]);

            $pdo->prepare("UPDATE tenants SET status = 'active', suspended_reason = NULL WHERE id = ?")->execute([$tenantId]);

            $pdo->prepare("
                INSERT INTO subscription_invoices (tenant_id, plan_id, invoice_number, amount, status, billed_at, notes)
                VALUES (?, ?, ?, ?, 'paid', NOW(), ?)
            ")->execute([$tenantId, $planId, $invNo, $price, "{$plan['name']} ({$cycle}) subscription"]);

            if ($startedTx) $pdo->commit();
            return $invNo;
        } catch (\Throwable $e) {
            if ($startedTx && $pdo->inTransaction()) $pdo->rollBack();
            throw $e;
        }
    }
}
