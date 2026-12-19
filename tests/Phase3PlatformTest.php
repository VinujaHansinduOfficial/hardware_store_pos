<?php
declare(strict_types=1);

namespace Tests;

use App\Core\CustomerPortalAuth;
use App\Core\Money;
use App\Services\AiAnalyticsAssistantService;
use App\Services\BranchPricingService;
use App\Services\DemandForecastService;
use App\Services\NotificationDispatcherService;
use App\Services\OnlineOrderService;
use App\Services\PricingService;
use RuntimeException;

class Phase3PlatformTest extends TestBase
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
        CustomerPortalAuth::logout();
    }

    public function testBranchSpecificPricingAndAvailabilityOverride(): void
    {
        $pdo = $this->pdo();
        $suffix = strtoupper(bin2hex(random_bytes(3)));

        $pdo->prepare("INSERT INTO branches (tenant_id, code, name, is_default, is_active) VALUES (1, ?, 'Colombo Flagship', 0, 1)")
            ->execute(['BR-A-' . $suffix]);
        $branchA = (int)$pdo->lastInsertId();

        $pdo->prepare("INSERT INTO branches (tenant_id, code, name, is_default, is_active) VALUES (1, ?, 'Galle Depot', 0, 1)")
            ->execute(['BR-B-' . $suffix]);
        $branchB = (int)$pdo->lastInsertId();

        $pdo->prepare("INSERT INTO products (tenant_id, name, sku, cost_price, selling_price, wholesale_price, stock_qty, is_active, is_public) VALUES (1, 'PVC Conduit 20mm', ?, 180.00, 300.00, 260.00, 100, 1, 1)")
            ->execute(['TEST-PVC-' . $suffix]);
        $pid = (int)$pdo->lastInsertId();

        // Branch A charges 340.00; Branch B marks SKU unavailable
        BranchPricingService::setBranchPrice($pdo, $branchA, $pid, 340.00, 290.00, true, 1, 1);
        BranchPricingService::setBranchPrice($pdo, $branchB, $pid, null, null, false, 1, 1);

        $pBase = PricingService::resolveLinePricing($pdo, 1, $pid, null, null, 2, 'retail', null, null);
        $this->assertSame(Money::toCents(300.00), $pBase['unit_cents']);

        $pBranchA = PricingService::resolveLinePricing($pdo, 1, $pid, null, null, 2, 'retail', null, $branchA);
        $this->assertSame(Money::toCents(340.00), $pBranchA['unit_cents']);

        $blocked = false;
        try {
            PricingService::resolveLinePricing($pdo, 1, $pid, null, null, 2, 'retail', null, $branchB);
        } catch (RuntimeException $e) {
            $blocked = str_contains($e->getMessage(), 'not available');
        }
        $this->assertTrue($blocked, 'Unavailable SKU at Branch B must be rejected.');
    }

    public function testCustomerPortalStrictIsolationBetweenCustomers(): void
    {
        $pdo = $this->pdo();
        $suffix = bin2hex(random_bytes(4));

        $accA = CustomerPortalAuth::register($pdo, 1, 'Customer Alpha', "alpha_{$suffix}@example.com", '0771000001', 'StrongPass123!', 'Colombo 1');
        $accB = CustomerPortalAuth::register($pdo, 1, 'Customer Beta', "beta_{$suffix}@example.com", '0771000002', 'StrongPass123!', 'Colombo 2');

        $this->assertTrue($accA['customer_id'] !== $accB['customer_id']);

        // Create a support ticket owned by Customer A
        $pdo->prepare("INSERT INTO customer_support_tickets (tenant_id, customer_id, subject, message, status) VALUES (1, ?, 'Private Order Issue', 'Details', 'open')")
            ->execute([$accA['customer_id']]);
        $ticketId = (int)$pdo->lastInsertId();

        // Customer A can access their own ticket
        $own = CustomerPortalAuth::assertOwnsRecord($pdo, 'customer_support_tickets', $ticketId, $accA['customer_id'], 1);
        $this->assertSame('Private Order Issue', $own['subject']);

        // Customer B MUST be denied access to Customer A's ticket
        $denied = false;
        try {
            CustomerPortalAuth::assertOwnsRecord($pdo, 'customer_support_tickets', $ticketId, $accB['customer_id'], 1);
        } catch (RuntimeException $e) {
            $denied = str_contains($e->getMessage(), 'access denied');
        }
        $this->assertTrue($denied, 'Customer B must never access Customer A records.');
    }

    public function testOnlineOrderServerPricingAndAtomicSingleStockDeductionOnPosSync(): void
    {
        $pdo = $this->pdo();
        $pdo->prepare("UPDATE store_settings SET setting_value = '0.00' WHERE tenant_id = 1 AND setting_key = 'tax_rate'")->execute();
        $branchId = (int)$pdo->query("SELECT id FROM branches WHERE tenant_id = 1 AND is_active = 1 LIMIT 1")->fetchColumn();
        $suffix = bin2hex(random_bytes(3));

        $pdo->prepare("INSERT INTO products (tenant_id, name, sku, cost_price, selling_price, stock_qty, is_active, is_public) VALUES (1, 'Sandpaper Pack', ?, 200.00, 500.00, 30.00, 1, 1)")
            ->execute(['TEST-WEB-' . $suffix]);
        $pid = (int)$pdo->lastInsertId();

        // Place online order for 4 units -> server prices at 4 * 500 = 2,000 (stock NOT deducted yet!)
        $ord = OnlineOrderService::createOrder($pdo, [
            'branch_id'        => $branchId,
            'customer_name'    => 'Kamal Builder',
            'customer_phone'   => '0775556667',
            'fulfillment_type' => 'delivery',
            'delivery_address' => '22 Galle Rd, Dehiwala',
            'items'            => [['product_id' => $pid, 'qty' => 4]],
        ], 1);
        $this->assertSame(Money::toCents(2000.00), $ord['total_cents']);
        $this->assertEquals(30.0, (float)$pdo->query("SELECT stock_qty FROM products WHERE id = {$pid}")->fetchColumn());

        // Confirm and sync to POS -> stock drops ONCE from 30 to 26 and delivery is auto-scheduled
        OnlineOrderService::updateStatus($pdo, $ord['order_id'], 'confirmed', 1, 1);
        $sync = OnlineOrderService::syncOrderToPosSale($pdo, $ord['order_id'], 'Cash', 1, 1);
        $this->assertTrue($sync['sale_id'] > 0 && $sync['delivery_id'] > 0);
        $this->assertEquals(26.0, (float)$pdo->query("SELECT stock_qty FROM products WHERE id = {$pid}")->fetchColumn());

        // Attempting a second sync MUST be blocked (zero double inventory deduction!)
        $doubleBlocked = false;
        try {
            OnlineOrderService::syncOrderToPosSale($pdo, $ord['order_id'], 'Cash', 1, 1);
        } catch (RuntimeException $e) {
            $doubleBlocked = str_contains($e->getMessage(), 'already synced');
        }
        $this->assertTrue($doubleBlocked, 'Duplicate POS sync of an online order must be prevented.');
        $this->assertEquals(26.0, (float)$pdo->query("SELECT stock_qty FROM products WHERE id = {$pid}")->fetchColumn());
    }

    public function testDemandForecastingWalkForwardValidationConfidenceAndRecommendations(): void
    {
        $pdo = $this->pdo();
        $suffix = bin2hex(random_bytes(3));
        $branchId = (int)$pdo->query("SELECT id FROM branches WHERE tenant_id = 1 LIMIT 1")->fetchColumn();

        $pdo->prepare("INSERT INTO products (tenant_id, name, sku, cost_price, selling_price, stock_qty, reorder_level, is_active) VALUES (1, 'Masonry Cement 50kg', ?, 1800.00, 2300.00, 15.00, 20, 1)")
            ->execute(['TEST-FC-' . $suffix]);
        $pid = (int)$pdo->lastInsertId();

        // Seed 35 days of realistic daily sales (5 units/day) so model has high statistical history
        $sIns = $pdo->prepare("INSERT INTO sales (tenant_id, branch_id, user_id, payment_method, total_amount, net_amount, paid_amount, sale_date, status) VALUES (1, ?, 1, 'Cash', 11500.00, 11500.00, 11500.00, ?, 'completed')");
        $siIns = $pdo->prepare("INSERT INTO sale_items (sale_id, product_id, qty, base_qty, unit_price, line_total) VALUES (?, ?, 5.0, 5.0, 2300.00, 11500.00)");
        for ($d = 35; $d >= 1; $d--) {
            $dt = date('Y-m-d 10:00:00', strtotime("-{$d} days"));
            $sIns->execute([$branchId, $dt]);
            $sid = (int)$pdo->lastInsertId();
            $siIns->execute([$sid, $pid]);
        }

        $fc = DemandForecastService::forecastProduct($pdo, 1, $pid, 14, null, true);
        // 14 days * ~5/day = ~70 units predicted
        $this->assertTrue($fc['predicted_qty'] >= 55.0 && $fc['predicted_qty'] <= 85.0, 'Expected ~70 units predicted, got ' . $fc['predicted_qty']);
        $this->assertSame('high', $fc['confidence_level']);
        $this->assertTrue($fc['recommended_reorder_qty'] > 0, 'With 15 on hand and ~70 forecasted, reorder qty must be positive.');
        $this->assertTrue($fc['lower_bound'] <= $fc['predicted_qty'] && $fc['predicted_qty'] <= $fc['upper_bound']);

        // Sparse product with zero history must be explicitly flagged low confidence with warning
        $pdo->prepare("INSERT INTO products (tenant_id, name, sku, cost_price, selling_price, stock_qty, reorder_level, is_active) VALUES (1, 'Rare Brass Hinge', ?, 500.00, 800.00, 5.00, 5, 1)")
            ->execute(['TEST-SPARSE-' . $suffix]);
        $sparseId = (int)$pdo->lastInsertId();
        $fcSparse = DemandForecastService::forecastProduct($pdo, 1, $sparseId, 14, null, false);
        $this->assertSame('low', $fcSparse['confidence_level']);
        $this->assertTrue(!empty($fcSparse['warning']));
    }

    public function testAiBusinessAssistantEnforcesRbacBranchScopeAndAuditLogging(): void
    {
        $pdo = $this->pdo();

        // 1. User WITHOUT reports.view must be blocked from asking financial/profit questions
        $denied = false;
        try {
            AiAnalyticsAssistantService::ask($pdo, 'Which products generated the highest gross profit?', 1, 1, ['pos.access'], null);
        } catch (RuntimeException $e) {
            $denied = str_contains($e->getMessage(), 'Access denied');
        }
        $this->assertTrue($denied, 'Cashier without reports.view must be denied financial queries.');

        // 2. Authorized manager gets verified historical revenue answer + audit log entry
        $res = AiAnalyticsAssistantService::ask($pdo, 'How has revenue changed compared with last month?', 1, 1, ['reports.view'], null);
        $this->assertSame('historical_fact', $res['data_source']);
        $this->assertSame('sales_monthly_comparison', $res['intent']);

        // 3. Purchase question is explicitly tagged ai_prediction with caveat
        $pred = AiAnalyticsAssistantService::ask($pdo, 'What should we purchase this week?', 1, 1, ['purchases.manage'], null);
        $this->assertSame('ai_prediction', $pred['data_source']);
        $this->assertTrue(!empty($pred['caveat']));

        // 4. Verify audit_logs captured assistant queries
        $auditCnt = (int)$pdo->query("SELECT COUNT(*) FROM audit_logs WHERE action = 'ai_assistant.query'")->fetchColumn();
        $this->assertTrue($auditCnt >= 3, 'AI assistant queries must be recorded in audit_logs.');
    }

    public function testNotificationTemplatesAndOutboxDispatch(): void
    {
        $pdo = $this->pdo();

        $rendered = NotificationDispatcherService::renderTemplate('Order {{order_number}} for {{customer_name}}', [
            'order_number'  => 'WEB-2026-0001',
            'customer_name' => 'Sunil',
        ]);
        $this->assertSame('Order WEB-2026-0001 for Sunil', $rendered);

        // Enqueue order_confirmed (email channel is disabled by default -> status must be skipped_disabled, never crashes)
        $queued = NotificationDispatcherService::enqueueEvent($pdo, 1, 'order_confirmed', 'sunil@example.com', [
            'order_number'  => 'WEB-2026-0001',
            'customer_name' => 'Sunil',
            'total_amount'  => '12500.00',
        ]);
        $this->assertTrue($queued >= 1);

        $st = (string)$pdo->query("SELECT status FROM notification_outbox WHERE recipient = 'sunil@example.com' ORDER BY id DESC LIMIT 1")->fetchColumn();
        $this->assertSame('skipped_disabled', $st);
    }
}
