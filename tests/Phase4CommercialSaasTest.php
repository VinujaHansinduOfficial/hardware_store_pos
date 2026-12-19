<?php
declare(strict_types=1);

namespace Tests;

use App\Core\Auth;
use App\Core\Tenant;
use App\Services\BackupService;
use App\Services\SubscriptionService;
use RuntimeException;

class Phase4CommercialSaasTest extends TestBase
{
    protected function setUp(): void
    {
        $this->pdo()->beginTransaction();
    }

    protected function tearDown(): void
    {
        if ($this->pdo()->inTransaction()) {
            $this->pdo()->rollBack();
        }
        unset($_SESSION['auth_user']);
    }

    public function testQuotaEnforcementBlocksOverLimitOnStarterAndAllowsAfterEnterpriseUpgrade(): void
    {
        $pdo = $this->pdo();
        $starterId = (int)$pdo->query("SELECT id FROM subscription_plans WHERE code = 'starter' LIMIT 1")->fetchColumn();
        $entId     = (int)$pdo->query("SELECT id FROM subscription_plans WHERE code = 'enterprise' LIMIT 1")->fetchColumn();
        $this->assertTrue($starterId > 0 && $entId > 0);

        $suffix = bin2hex(random_bytes(3));
        $tid = Tenant::provision($pdo, 'Quota Test Store', 'quota-' . $suffix, "owner_{$suffix}@test.lk", '0770000001', $starterId, 'qadmin_' . $suffix, 'StrongPass123!');

        // Starter allows max_branches = 1, and Tenant::provision already created 1 default branch -> 2nd branch must be blocked
        $blocked = false;
        try {
            SubscriptionService::assertWithinQuota($pdo, $tid, 'branches');
        } catch (RuntimeException $e) {
            $blocked = str_contains($e->getMessage(), 'Plan quota reached');
        }
        $this->assertTrue($blocked, 'Starter tenant with 1/1 branches must be blocked from creating another branch.');

        // Upgrade to Enterprise -> quota check now passes!
        $inv = SubscriptionService::changePlan($pdo, $tid, $entId, 'monthly');
        $this->assertTrue(str_starts_with($inv, 'SUB-'));
        SubscriptionService::assertWithinQuota($pdo, $tid, 'branches');
        $this->assertTrue(true);
    }

    public function testPlanFeatureFlagGatingByTier(): void
    {
        $pdo = $this->pdo();
        $starterId = (int)$pdo->query("SELECT id FROM subscription_plans WHERE code = 'starter' LIMIT 1")->fetchColumn();
        $entId     = (int)$pdo->query("SELECT id FROM subscription_plans WHERE code = 'enterprise' LIMIT 1")->fetchColumn();

        $suffix = bin2hex(random_bytes(3));
        $tid = Tenant::provision($pdo, 'Feature Flag Store', 'feat-' . $suffix, "feat_{$suffix}@test.lk", '0770000002', $starterId, 'fadmin_' . $suffix, 'StrongPass123!');

        $this->assertTrue(SubscriptionService::hasFeature($pdo, $tid, 'core_pos'));
        $this->assertTrue(!SubscriptionService::hasFeature($pdo, $tid, 'ai_forecasting'));
        $this->assertTrue(!SubscriptionService::hasFeature($pdo, $tid, 'rest_api'));

        $gated = false;
        try {
            SubscriptionService::assertFeatureEnabled($pdo, $tid, 'ai_forecasting', 'AI Demand Forecasting');
        } catch (RuntimeException $e) {
            $gated = str_contains($e->getMessage(), 'not included');
        }
        $this->assertTrue($gated, 'Starter plan must be gated out of ai_forecasting.');

        // Upgrade to Enterprise -> AI Forecasting & REST API unlocked
        SubscriptionService::changePlan($pdo, $tid, $entId, 'yearly');
        $this->assertTrue(SubscriptionService::hasFeature($pdo, $tid, 'ai_forecasting'));
        $this->assertTrue(SubscriptionService::hasFeature($pdo, $tid, 'rest_api'));
    }

    public function testSuspendedTenantAndExpiredSubscriptionBlockAccessAndLogin(): void
    {
        $pdo = $this->pdo();
        $starterId = (int)$pdo->query("SELECT id FROM subscription_plans WHERE code = 'starter' LIMIT 1")->fetchColumn();
        $suffix = bin2hex(random_bytes(3));
        $user = 'sadmin_' . $suffix;

        $tid = Tenant::provision($pdo, 'Suspend Store', 'susp-' . $suffix, "susp_{$suffix}@test.lk", '0770000003', $starterId, $user, 'StrongPass123!');

        // Suspend tenant -> Auth::attempt MUST return false even with correct password
        $pdo->prepare("UPDATE tenants SET status = 'suspended', suspended_reason = 'Non-payment' WHERE id = ?")->execute([$tid]);
        $loginOk = Auth::attempt($pdo, $user, 'StrongPass123!');
        $this->assertTrue(!$loginOk, 'Suspended tenant user must be blocked from signing in.');

        $locked = false;
        try {
            SubscriptionService::assertTenantActive($pdo, $tid);
        } catch (RuntimeException $e) {
            $locked = str_contains($e->getMessage(), 'suspended');
        }
        $this->assertTrue($locked);

        // Reactivate tenant but backdate subscription expiry -> expired check must block
        $pdo->prepare("UPDATE tenants SET status = 'active' WHERE id = ?")->execute([$tid]);
        $pdo->prepare("UPDATE tenant_subscriptions SET expires_at = DATE_SUB(CURDATE(), INTERVAL 5 DAY) WHERE tenant_id = ?")->execute([$tid]);

        $expBlocked = false;
        try {
            SubscriptionService::assertTenantActive($pdo, $tid);
        } catch (RuntimeException $e) {
            $expBlocked = str_contains($e->getMessage(), 'expired');
        }
        $this->assertTrue($expBlocked, 'Expired subscription must block tenant operations.');
    }

    public function testEncryptedBackupVerificationAndSha256TamperDetection(): void
    {
        $pdo = $this->pdo();
        $created = BackupService::createBackup($pdo, true, 'phpunit_verify', 30);
        $path = BackupService::backupDir() . DIRECTORY_SEPARATOR . basename($created['filename']);

        try {
            $this->assertTrue($created['encrypted'] === true);
            $this->assertTrue(is_file($path));

            // 1. Clean backup passes SHA-256 + AES-256-CBC decryption + SQL boundary verification
            $ver = BackupService::verifyBackup($pdo, $created['filename']);
            $this->assertTrue($ver['verified'] === true);
            $this->assertTrue($ver['table_creates'] >= 10);

            $st = $pdo->prepare("SELECT verification_status FROM backup_logs WHERE filename = ? ORDER BY id DESC LIMIT 1");
            $st->execute([$created['filename']]);
            $this->assertSame('verified_ok', (string)$st->fetchColumn());

            // 2. Flip 1 byte on disk -> verifyBackup MUST detect SHA-256 tampering and fail!
            $raw = file_get_contents($path);
            $tampered = substr($raw, 0, -1) . chr((ord($raw[strlen($raw) - 1]) + 1) % 256);
            file_put_contents($path, $tampered);

            $tamperCaught = false;
            try {
                BackupService::verifyBackup($pdo, $created['filename']);
            } catch (RuntimeException $e) {
                $tamperCaught = str_contains($e->getMessage(), 'SHA-256 checksum mismatch');
            }
            $this->assertTrue($tamperCaught, 'Tampered backup file must fail SHA-256 verification.');
        } finally {
            if (is_file($path)) {
                @unlink($path);
            }
        }
    }

    public function testTenantProvisioningSeedsIsolatedBranchWarehouseSettingsAndTrial(): void
    {
        $pdo = $this->pdo();
        $busId = (int)$pdo->query("SELECT id FROM subscription_plans WHERE code = 'business' LIMIT 1")->fetchColumn();
        $suffix = bin2hex(random_bytes(3));

        $tid = Tenant::provision($pdo, 'Onboard Hardware', 'onb-' . $suffix, "onb_{$suffix}@test.lk", '0770000004', $busId, 'oadmin_' . $suffix, 'StrongPass123!');
        $this->assertTrue($tid > 1);

        $usage = SubscriptionService::getUsage($pdo, $tid);
        $this->assertSame(1, $usage['branches']);
        $this->assertSame(1, $usage['users']);

        $settingsCnt = (int)$pdo->query("SELECT COUNT(*) FROM store_settings WHERE tenant_id = {$tid}")->fetchColumn();
        $this->assertTrue($settingsCnt >= 2, 'Provisioned tenant must receive default store_settings.');

        $sub = SubscriptionService::getActiveSubscription($pdo, $tid);
        $this->assertSame('trial', $sub['status']);
        $this->assertSame('business', $sub['plan_code']);
    }
}
