<?php
/**
 * Migration 012: Phase 4 — Commercial SaaS Production Hardening
 * - Structured plan feature_flags_json on subscription_plans
 * - Backup verification metadata (verified_at, verification_status) on backup_logs
 * - Tenant trial_ends_at and suspended_reason on tenants
 * - Guarantees Tenant #1 has an active Enterprise subscription
 */
return static function (PDO $pdo, callable $columnExists): array {
    $log = [];

    if (!$columnExists($pdo, 'subscription_plans', 'feature_flags_json')) {
        $pdo->exec("ALTER TABLE subscription_plans ADD COLUMN feature_flags_json TEXT NULL AFTER features_json");
        $log[] = '012: Added subscription_plans.feature_flags_json';
    }

    if (!$columnExists($pdo, 'backup_logs', 'verified_at')) {
        $pdo->exec("ALTER TABLE backup_logs ADD COLUMN verified_at DATETIME NULL AFTER notes");
        $log[] = '012: Added backup_logs.verified_at';
    }
    if (!$columnExists($pdo, 'backup_logs', 'verification_status')) {
        $pdo->exec("ALTER TABLE backup_logs ADD COLUMN verification_status VARCHAR(40) NULL AFTER verified_at");
        $log[] = '012: Added backup_logs.verification_status';
    }

    if (!$columnExists($pdo, 'tenants', 'trial_ends_at')) {
        $pdo->exec("ALTER TABLE tenants ADD COLUMN trial_ends_at DATE NULL AFTER status");
        $log[] = '012: Added tenants.trial_ends_at';
    }
    if (!$columnExists($pdo, 'tenants', 'suspended_reason')) {
        $pdo->exec("ALTER TABLE tenants ADD COLUMN suspended_reason VARCHAR(255) NULL AFTER trial_ends_at");
        $log[] = '012: Added tenants.suspended_reason';
    }

    // Seed structured feature flags per plan tier
    $flagSets = [
        'starter' => json_encode([
            'core_pos'              => true,
            'multi_branch'          => false,
            'procurement_approvals' => false,
            'online_store'          => false,
            'mobile_pwa'            => false,
            'ai_forecasting'        => false,
            'rest_api'              => false,
            'encrypted_backups'     => false,
        ]),
        'business' => json_encode([
            'core_pos'              => true,
            'multi_branch'          => true,
            'procurement_approvals' => true,
            'online_store'          => true,
            'mobile_pwa'            => true,
            'ai_forecasting'        => false,
            'rest_api'              => true,
            'encrypted_backups'     => true,
        ]),
        'enterprise' => json_encode([
            'core_pos'              => true,
            'multi_branch'          => true,
            'procurement_approvals' => true,
            'online_store'          => true,
            'mobile_pwa'            => true,
            'ai_forecasting'        => true,
            'rest_api'              => true,
            'encrypted_backups'     => true,
        ]),
    ];

    $upd = $pdo->prepare("UPDATE subscription_plans SET feature_flags_json = ? WHERE code = ? AND (feature_flags_json IS NULL OR feature_flags_json = '')");
    foreach ($flagSets as $code => $json) {
        $upd->execute([$json, $code]);
    }

    // Ensure Tenant #1 has an active Enterprise subscription
    $hasSub = (int)$pdo->query("SELECT COUNT(*) FROM tenant_subscriptions WHERE tenant_id = 1 AND status IN ('active','trial')")->fetchColumn();
    if ($hasSub === 0) {
        $entId = (int)$pdo->query("SELECT id FROM subscription_plans WHERE code = 'enterprise' LIMIT 1")->fetchColumn() ?: 1;
        $pdo->prepare("
            INSERT INTO tenant_subscriptions (tenant_id, plan_id, billing_cycle, status, starts_at, expires_at, auto_renew)
            VALUES (1, ?, 'yearly', 'active', CURDATE(), DATE_ADD(CURDATE(), INTERVAL 1 YEAR), 1)
        ")->execute([$entId]);
        $log[] = '012: Assigned active Enterprise subscription to Tenant #1';
    }

    $log[] = '012: Applied Phase 4 Commercial SaaS Hardening schema.';
    return $log;
};
