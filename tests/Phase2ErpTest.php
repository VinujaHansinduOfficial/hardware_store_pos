<?php
declare(strict_types=1);

namespace Tests;

use App\Core\Money;
use App\Services\ApiTokenService;
use App\Services\DeliveryService;
use App\Services\NotificationService;
use App\Services\PricingService;
use App\Services\ProcurementService;
use App\Services\WarehouseService;
use App\Services\WarehouseWorkflowService;
use RuntimeException;

class Phase2ErpTest extends TestBase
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
    }

    public function testProcurementRequisitionApprovalThresholdAndSupplierQuote(): void
    {
        $pdo = $this->pdo();

        // Set PO value approval threshold to 50,000.00
        $pdo->prepare("
            INSERT INTO store_settings (tenant_id, setting_key, setting_value)
            VALUES (1, 'po_approval_threshold', '50000.00')
            ON DUPLICATE KEY UPDATE setting_value = '50000.00'
        ")->execute();

        $pdo->prepare("INSERT INTO suppliers (tenant_id, name, phone, is_active) VALUES (1, 'Steel Depot Ltd', '0112223334', 1)")->execute();
        $supId = (int)$pdo->lastInsertId();

        $pdo->prepare("INSERT INTO products (tenant_id, name, sku, cost_price, selling_price, stock_qty, is_active) VALUES (1, '12mm Tor Steel Bar', ?, 2000.00, 2500.00, 10, 1)")
            ->execute(['TEST-STL-' . bin2hex(random_bytes(3))]);
        $pid = (int)$pdo->lastInsertId();

        // 1. Save supplier catalog quote
        ProcurementService::saveSupplierQuote($pdo, $supId, $pid, 1950.00, 25, 3, date('Y-m-d', strtotime('+30 days')), 1);
        $qPrice = (float)$pdo->query("SELECT quoted_price FROM supplier_catalog_prices WHERE supplier_id = {$supId} AND product_id = {$pid}")->fetchColumn();
        $this->assertEquals(1950.0, $qPrice);

        // 2. Create requisition worth 30 * 2,000 = 60,000 (> 50,000 threshold)
        $reqId = ProcurementService::createRequisition($pdo, [
            ['product_id' => $pid, 'qty' => 30, 'estimated_unit_cost' => 2000.00, 'preferred_supplier_id' => $supId],
        ], 'Procurement', 'Urgent site restock', 1, 1);
        $this->assertTrue($reqId > 0);

        // Cannot convert unapproved requisition
        $blocked = false;
        try {
            ProcurementService::convertRequisitionToPo($pdo, $reqId, $supId, 1, 1);
        } catch (RuntimeException $e) {
            $blocked = true;
        }
        $this->assertTrue($blocked, 'Unapproved requisition must not convert to PO.');

        // 3. Approve requisition and convert to PO -> must require value approval
        ProcurementService::approveRequisition($pdo, $reqId, true, 1, 1);
        $poId = ProcurementService::convertRequisitionToPo($pdo, $reqId, $supId, 1, 1);
        $this->assertTrue($poId > 0);

        $poApproval = (string)$pdo->query("SELECT approval_status FROM purchases WHERE id = {$poId}")->fetchColumn();
        $this->assertSame('pending', $poApproval);

        // 4. Approve high-value PO
        ProcurementService::approvePurchaseOrder($pdo, $poId, true, 1, 1);
        $poApprovalAfter = (string)$pdo->query("SELECT approval_status FROM purchases WHERE id = {$poId}")->fetchColumn();
        $this->assertSame('approved', $poApprovalAfter);
    }

    public function testFourStageWarehouseTransferPreventsDuplicationAndLogsTransitLoss(): void
    {
        $pdo = $this->pdo();
        $branchId = (int)$pdo->query("SELECT id FROM branches WHERE tenant_id = 1 LIMIT 1")->fetchColumn();
        $this->assertTrue($branchId > 0);

        $suffix = strtoupper(bin2hex(random_bytes(3)));
        $pdo->prepare("INSERT INTO warehouses (tenant_id, branch_id, code, name, is_default, is_active) VALUES (1, ?, ?, 'Yard A', 0, 1)")
            ->execute([$branchId, 'YDA-' . $suffix]);
        $whA = (int)$pdo->lastInsertId();

        $pdo->prepare("INSERT INTO warehouses (tenant_id, branch_id, code, name, is_default, is_active) VALUES (1, ?, ?, 'Yard B', 0, 1)")
            ->execute([$branchId, 'YDB-' . $suffix]);
        $whB = (int)$pdo->lastInsertId();

        $pdo->prepare("INSERT INTO products (tenant_id, name, sku, cost_price, selling_price, stock_qty, is_active) VALUES (1, 'Roofing Sheet 8ft', ?, 1200.00, 1600.00, 50.00, 1)")
            ->execute(['TEST-RF-' . $suffix]);
        $pid = (int)$pdo->lastInsertId();
        WarehouseService::adjustWarehouseStock($pdo, $whA, $pid, 50.0);

        // Stage 1: Request transfer of 20 units (no stock movement yet)
        $trId = WarehouseWorkflowService::requestTransfer($pdo, $whA, $whB, [
            ['product_id' => $pid, 'qty' => 20],
        ], 'Lorry #12', 1, 1);
        $this->assertEquals(50.0, (float)$pdo->query("SELECT stock_qty FROM warehouse_stock WHERE warehouse_id = {$whA} AND product_id = {$pid}")->fetchColumn());

        // Stage 2: Approve (still no stock movement)
        WarehouseWorkflowService::approveTransfer($pdo, $trId, 1, 1);
        $this->assertSame('approved', (string)$pdo->query("SELECT status FROM stock_transfers WHERE id = {$trId}")->fetchColumn());

        // Stage 3: Dispatch (deducts 20 from Yard A; Yard B still 0)
        WarehouseWorkflowService::dispatchTransfer($pdo, $trId, 1, 1);
        $this->assertEquals(30.0, (float)$pdo->query("SELECT stock_qty FROM warehouse_stock WHERE warehouse_id = {$whA} AND product_id = {$pid}")->fetchColumn());
        $this->assertEquals(0.0, (float)$pdo->query("SELECT COALESCE(stock_qty, 0) FROM warehouse_stock WHERE warehouse_id = {$whB} AND product_id = {$pid}")->fetchColumn());

        // Stage 4: Receive 18 (2 damaged in transit) -> Yard B gets 18, global stock becomes 48 (30 + 18)
        $res = WarehouseWorkflowService::receiveTransfer($pdo, $trId, [$pid => 18.0], 1, 1);
        $this->assertSame('reconciled', $res['status']);
        $this->assertEquals(-2.0, $res['variances'][$pid]);
        $this->assertEquals(18.0, (float)$pdo->query("SELECT stock_qty FROM warehouse_stock WHERE warehouse_id = {$whB} AND product_id = {$pid}")->fetchColumn());
        $this->assertEquals(48.0, (float)$pdo->query("SELECT stock_qty FROM products WHERE id = {$pid}")->fetchColumn());
    }

    public function testWarehouseStorageLocationAndCycleCountReconciliation(): void
    {
        $pdo = $this->pdo();
        $whId = (int)$pdo->query("SELECT id FROM warehouses WHERE tenant_id = 1 LIMIT 1")->fetchColumn();
        $this->assertTrue($whId > 0);

        $suffix = strtoupper(bin2hex(random_bytes(3)));
        $locId = WarehouseWorkflowService::createLocation($pdo, $whId, 'A1', 'R2', 'B-' . $suffix, 'Fasteners Shelf', 1);
        $this->assertTrue($locId > 0);

        $pdo->prepare("INSERT INTO products (tenant_id, name, sku, cost_price, selling_price, stock_qty, is_active) VALUES (1, '4-inch Nails Box', ?, 300.00, 450.00, 40.00, 1)")
            ->execute(['TEST-NL-' . $suffix]);
        $pid = (int)$pdo->lastInsertId();
        WarehouseService::adjustWarehouseStock($pdo, $whId, $pid, 40.0);

        // Physical cycle count finds 37 (variance -3)
        $cntId = WarehouseWorkflowService::createAndReconcileCount($pdo, $whId, [$pid => 37.0], 'Monthly audit', 1, 1);
        $this->assertTrue($cntId > 0);

        $var = (float)$pdo->query("SELECT variance_qty FROM stock_count_items WHERE count_id = {$cntId} AND product_id = {$pid}")->fetchColumn();
        $this->assertEquals(-3.0, $var);

        $whQty = (float)$pdo->query("SELECT stock_qty FROM warehouse_stock WHERE warehouse_id = {$whId} AND product_id = {$pid}")->fetchColumn();
        $this->assertEquals(37.0, $whQty);
    }

    public function testDeliveryTenStatusWorkflowWithFleetAndProofOfDelivery(): void
    {
        $pdo = $this->pdo();
        $suffix = strtoupper(bin2hex(random_bytes(3)));

        $pdo->prepare("INSERT INTO delivery_drivers (tenant_id, name, phone, license_no, is_active) VALUES (1, 'Nimal Perera', '0771112223', 'LIC-998', 1)")->execute();
        $driverId = (int)$pdo->lastInsertId();

        $pdo->prepare("INSERT INTO delivery_vehicles (tenant_id, vehicle_no, vehicle_type, capacity_kg, is_active) VALUES (1, ?, 'Tipper Lorry', 4500.00, 1)")
            ->execute(['WP-LK-' . $suffix]);
        $vehicleId = (int)$pdo->lastInsertId();

        $dlvId = DeliveryService::create($pdo, [
            'customer_name'    => 'Site Engineer Silva',
            'customer_phone'   => '0719998887',
            'delivery_address' => 'Plot 14, Kottawa Construction Site',
            'driver_id'        => $driverId,
            'vehicle_id'       => $vehicleId,
            'delivery_fee'     => 3500.00,
            'status'           => 'scheduled',
        ], 1, 1);
        $this->assertTrue($dlvId > 0);

        DeliveryService::updateStatus($pdo, $dlvId, 'picking', null, null, 1);
        DeliveryService::updateStatus($pdo, $dlvId, 'packed', null, null, 1);
        DeliveryService::updateStatus($pdo, $dlvId, 'dispatched', null, null, 1);
        DeliveryService::updateStatus($pdo, $dlvId, 'delivered', 'Eng. Silva', 'POD-SIGNED-441', 1);

        $row = $pdo->query("SELECT * FROM deliveries WHERE id = {$dlvId}")->fetch();
        $this->assertSame('delivered', $row['status']);
        $this->assertSame('Nimal Perera', $row['driver_name']);
        $this->assertSame('WP-LK-' . $suffix, $row['vehicle_no']);
        $this->assertSame('Eng. Silva', $row['received_by_name']);
        $this->assertSame('POD-SIGNED-441', $row['proof_of_delivery']);
        $this->assertTrue(!empty($row['delivered_at']));
    }

    public function testPriorityPricingPromotionsAndCustomerContractOverride(): void
    {
        $pdo = $this->pdo();
        $suffix = bin2hex(random_bytes(3));

        $pdo->prepare("INSERT INTO products (tenant_id, name, sku, cost_price, selling_price, wholesale_price, stock_qty, is_active) VALUES (1, 'Emulsion Paint 10L', ?, 6000.00, 10000.00, 9200.00, 50, 1)")
            ->execute(['TEST-PNT-' . $suffix]);
        $pid = (int)$pdo->lastInsertId();

        $pdo->prepare("INSERT INTO customers (tenant_id, name, phone, customer_type, is_active) VALUES (1, 'Apex Builders', '0770001112', 'contractor', 1)")->execute();
        $custId = (int)$pdo->lastInsertId();

        // Active 15% promo on this product (10,000 -> 8,500)
        $pdo->prepare("
            INSERT INTO promotions (tenant_id, name, promo_type, product_id, discount_value, min_qty, priority, starts_at, ends_at, is_active)
            VALUES (1, 'Monsoon Paint Sale', 'percent', ?, 15.00, 1, 10, DATE_SUB(NOW(), INTERVAL 1 DAY), DATE_ADD(NOW(), INTERVAL 7 DAY), 1)
        ")->execute([$pid]);

        // Retail buyer gets promo price Rs. 8,500
        $r1 = PricingService::resolveLinePricing($pdo, 1, $pid, null, null, 1, 'retail', null);
        $this->assertSame(Money::toCents(8500.00), $r1['unit_cents']);
        $this->assertTrue(str_contains($r1['tier_tag'], 'Promo'));

        // Customer-specific contract price Rs. 8,100 takes highest priority over promo
        $pdo->prepare("
            INSERT INTO customer_product_prices (tenant_id, customer_id, product_id, custom_price, valid_until)
            VALUES (1, ?, ?, 8100.00, DATE_ADD(CURDATE(), INTERVAL 30 DAY))
        ")->execute([$custId, $pid]);

        $r2 = PricingService::resolveLinePricing($pdo, 1, $pid, null, null, 1, 'retail', ['id' => $custId, 'customer_type' => 'contractor']);
        $this->assertSame(Money::toCents(8100.00), $r2['unit_cents']);
        $this->assertSame('Customer Contract', $r2['tier_tag']);
    }

    public function testNotificationsAndApiTokenAuthScopesAndRateLimit(): void
    {
        $pdo = $this->pdo();

        // 1. Notifications lifecycle
        $before = NotificationService::unreadCount($pdo, 1, 1);
        $nid = NotificationService::emit($pdo, 'po_approval', 'Test Approval Alert', 'PO pending review', '/modules/purchases/requisitions.php', 1, 1);
        $this->assertTrue($nid > 0);
        $this->assertSame($before + 1, NotificationService::unreadCount($pdo, 1, 1));
        NotificationService::markAllRead($pdo, 1, 1);
        $this->assertSame(0, NotificationService::unreadCount($pdo, 1, 1));

        // 2. API Token generation, SHA-256 verification, scope guard, rate limiting, revocation
        $tok = ApiTokenService::generateToken($pdo, 1, 'ERP Sync Test', ['products:read', 'inventory:read'], 1);
        $this->assertTrue(str_starts_with($tok['token'], 'hpos_'));

        $authOk = ApiTokenService::authenticate($pdo, $tok['token'], 'products:read');
        $this->assertTrue($authOk !== null && (int)$authOk['tenant_id'] === 1);

        // Unscoped resource must be rejected
        $authDenied = ApiTokenService::authenticate($pdo, $tok['token'], 'purchases:read');
        $this->assertTrue($authDenied === null, 'Token without purchases:read scope must be denied.');

        // Rate limit enforcement (limit = 2 per minute for fast verification)
        $hash = (string)$authOk['token_hash'];
        $rl1 = ApiTokenService::checkRateLimit($pdo, $hash, 2);
        $rl2 = ApiTokenService::checkRateLimit($pdo, $hash, 2);
        $rl3 = ApiTokenService::checkRateLimit($pdo, $hash, 2);
        $this->assertTrue($rl1['allowed'] && $rl2['allowed']);
        $this->assertTrue(!$rl3['allowed'], '3rd request must exceed rate limit of 2/min.');

        // Revocation must immediately invalidate token
        ApiTokenService::revokeToken($pdo, (int)$tok['id'], 1, 1);
        $afterRevoke = ApiTokenService::authenticate($pdo, $tok['token'], 'products:read');
        $this->assertTrue($afterRevoke === null, 'Revoked API token must fail authentication.');
    }
}
