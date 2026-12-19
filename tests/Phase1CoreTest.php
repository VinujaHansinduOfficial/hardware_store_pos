<?php
declare(strict_types=1);

namespace Tests;

use App\Core\Money;
use App\Services\BoqService;
use App\Services\CustomerPaymentService;
use App\Services\PurchaseService;
use App\Services\QuotationService;
use App\Services\SaleService;
use App\Services\ShiftService;
use RuntimeException;

class Phase1CoreTest extends TestBase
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

    public function testUnitConversionCableRollToMetreOnBackend(): void
    {
        $pdo = $this->pdo();
        $pdo->prepare("UPDATE store_settings SET setting_value = '0.00' WHERE tenant_id = 1 AND setting_key = 'tax_rate'")->execute();

        $metreId = (int)$pdo->query("SELECT id FROM units WHERE short_name = 'm' LIMIT 1")->fetchColumn();
        $rollId  = (int)$pdo->query("SELECT id FROM units WHERE short_name = 'roll' LIMIT 1")->fetchColumn();
        $this->assertTrue($metreId > 0 && $rollId > 0, 'Metre and Roll units must be seeded.');

        // Electrical cable stocked in Metres (200 m on hand), Rs. 150 / m; 1 Roll = 100 m @ Rs. 14,000
        $pdo->prepare("INSERT INTO products (tenant_id, name, sku, unit_id, cost_price, selling_price, stock_qty, is_active) VALUES (1, '2.5mm Copper Cable', ?, ?, 100.00, 150.00, 200.00, 1)")
            ->execute(['TEST-CBL-' . bin2hex(random_bytes(3)), $metreId]);
        $pid = (int)$pdo->lastInsertId();

        $pdo->prepare("INSERT INTO product_units (product_id, unit_id, conversion_factor, selling_price) VALUES (?, ?, 100.0000, 14000.00)")
            ->execute([$pid, $rollId]);

        // Sell 5.5 metres -> deducts 5.5 m, charges 5.5 * 150 = 825.00
        $s1 = SaleService::createSale($pdo, [
            'payment_method' => 'Cash',
            'items' => [['product_id' => $pid, 'unit_id' => $metreId, 'qty' => 5.5]],
        ], 1, 1, null, 100.0);
        $this->assertSame(Money::toCents(825.00), $s1['net_cents']);
        $this->assertEquals(194.5, (float)$pdo->query("SELECT stock_qty FROM products WHERE id = {$pid}")->fetchColumn());

        // Sell 1 Roll -> deducts 100 m (backend conversion), charges 14,000.00
        $s2 = SaleService::createSale($pdo, [
            'payment_method' => 'Cash',
            'items' => [['product_id' => $pid, 'unit_id' => $rollId, 'qty' => 1]],
        ], 1, 1, null, 100.0);
        $this->assertSame(Money::toCents(14000.00), $s2['net_cents']);
        $this->assertEquals(94.5, (float)$pdo->query("SELECT stock_qty FROM products WHERE id = {$pid}")->fetchColumn());
    }

    public function testPriceOverrideAndMinSellingPriceRequireManagerPin(): void
    {
        $pdo = $this->pdo();
        $pdo->prepare("UPDATE store_settings SET setting_value = '0.00' WHERE tenant_id = 1 AND setting_key = 'tax_rate'")->execute();

        $roleId = (int)$pdo->query("SELECT id FROM roles WHERE name = 'Manager' LIMIT 1")->fetchColumn();
        $pdo->prepare("INSERT INTO users (tenant_id, role_id, full_name, username, password_hash, manager_pin_hash, is_active) VALUES (1, ?, 'Floor Manager', ?, ?, ?, 1)")
            ->execute([$roleId, 'mgr_ovr_' . bin2hex(random_bytes(3)), password_hash('MgrPass123!', PASSWORD_DEFAULT), password_hash('2468', PASSWORD_DEFAULT)]);
        $mgrId = (int)$pdo->lastInsertId();

        // Product retail Rs. 1,000, minimum selling price Rs. 850
        $pdo->prepare("INSERT INTO products (tenant_id, name, sku, cost_price, selling_price, min_selling_price, stock_qty, is_active) VALUES (1, 'Floor Tile Box', ?, 700, 1000.00, 850.00, 20, 1)")
            ->execute(['TEST-MIN-' . bin2hex(random_bytes(3))]);
        $pid = (int)$pdo->lastInsertId();

        // 1. Attempting price override without PIN must fail
        $blocked = false;
        try {
            SaleService::createSale($pdo, [
                'payment_method' => 'Cash',
                'items' => [['product_id' => $pid, 'qty' => 1, 'override_price' => 800.00]],
            ], $mgrId, 1, null, 100.0);
        } catch (RuntimeException $e) {
            $blocked = str_contains($e->getMessage(), 'Manager PIN');
        }
        $this->assertTrue($blocked, 'Expected price override without PIN to be rejected.');

        // 2. With valid Manager PIN (2468), override succeeds and logs override_price & override_by
        $res = SaleService::createSale($pdo, [
            'payment_method' => 'Cash',
            'manager_pin'    => '2468',
            'items'          => [['product_id' => $pid, 'qty' => 2, 'override_price' => 800.00]],
        ], $mgrId, 1, null, 100.0);
        $this->assertSame(Money::toCents(1600.00), $res['net_cents']);
        $siRow = $pdo->query("SELECT override_price, override_by FROM sale_items WHERE sale_id = {$res['sale_id']} LIMIT 1")->fetch();
        $this->assertEquals(800.0, (float)$siRow['override_price']);
        $this->assertSame($mgrId, (int)$siRow['override_by']);
    }

    public function testBoqToQuotationToSaleEndToEndWorkflow(): void
    {
        $pdo = $this->pdo();
        $pdo->prepare("UPDATE store_settings SET setting_value = '0.00' WHERE tenant_id = 1 AND setting_key = 'tax_rate'")->execute();

        $pdo->prepare("INSERT INTO products (tenant_id, name, sku, cost_price, selling_price, stock_qty, is_active) VALUES (1, 'Cement 50kg Bag', ?, 1800, 2200.00, 100, 1)")
            ->execute(['TEST-BOQ-' . bin2hex(random_bytes(3))]);
        $pid = (int)$pdo->lastInsertId();

        // 1. Create BOQ for 10 bags @ 2,200 = Rs. 22,000
        $boqId = BoqService::create($pdo, [
            'title'         => 'Foundation Material Schedule',
            'customer_name' => 'Builder Co',
            'project_name'  => 'Site A',
        ], [[
            'product_id'          => $pid,
            'item_name'           => 'Cement 50kg Bag',
            'unit_label'          => 'bag',
            'qty'                 => 10,
            'estimated_unit_cost' => 2200.00,
        ]], 1, 1);

        $boq = BoqService::getWithItems($pdo, $boqId, 1);
        $this->assertEquals(22000.0, (float)$boq['estimated_total']);

        // 2. Convert BOQ -> Quotation with Rs. 1,500 transport & 10% tax (22,000 + 2,200 tax + 1,500 transport = 25,700)
        $qid = BoqService::convertToQuotation($pdo, $boqId, date('Y-m-d', strtotime('+14 days')), 1500.00, 10.0, 1, 1);
        $qt = QuotationService::getWithItems($pdo, $qid, 1);
        $this->assertEquals(25700.0, (float)$qt['total_amount']);
        $this->assertSame('converted', $pdo->query("SELECT status FROM boqs WHERE id = {$boqId}")->fetchColumn());

        // 3. Convert Quotation -> Sale
        $saleRes = QuotationService::convertToSale($pdo, $qid, ['payment_method' => 'Cash'], 1, 1, 100.0);
        $this->assertTrue($saleRes['sale_id'] > 0);
        $this->assertEquals(90.0, (float)$pdo->query("SELECT stock_qty FROM products WHERE id = {$pid}")->fetchColumn());
        $this->assertSame('converted', $pdo->query("SELECT status FROM quotations WHERE id = {$qid}")->fetchColumn());
    }

    public function testCustomerPaymentFifoAllocationPurchaseReturnAndShiftCashMovements(): void
    {
        $pdo = $this->pdo();
        $pdo->prepare("UPDATE store_settings SET setting_value = '0.00' WHERE tenant_id = 1 AND setting_key = 'tax_rate'")->execute();

        // 1. Customer with two unpaid credit invoices (Rs. 60,000 and Rs. 40,000)
        $pdo->prepare("INSERT INTO customers (tenant_id, name, outstanding_balance, credit_limit, is_active) VALUES (1, 'Alloc Builder', 0.00, 500000.00, 1)")->execute();
        $cid = (int)$pdo->lastInsertId();

        $pdo->prepare("INSERT INTO products (tenant_id, name, sku, cost_price, selling_price, stock_qty, is_active) VALUES (1, 'Steel Beam', ?, 8000, 10000.00, 50, 1)")
            ->execute(['TEST-ALC-' . bin2hex(random_bytes(3))]);
        $pid = (int)$pdo->lastInsertId();

        $inv1 = SaleService::createSale($pdo, [
            'customer_id' => $cid, 'payment_method' => 'Outstanding', 'is_outstanding' => 1,
            'items' => [['product_id' => $pid, 'qty' => 6]],
        ], 1, 1, null, 100.0);
        $inv2 = SaleService::createSale($pdo, [
            'customer_id' => $cid, 'payment_method' => 'Outstanding', 'is_outstanding' => 1,
            'items' => [['product_id' => $pid, 'qty' => 4]],
        ], 1, 1, null, 100.0);

        // Record Rs. 75,000 payment -> settles Invoice 1 (60k -> completed) and reduces Invoice 2 (40k -> 25k due)
        $payRes = CustomerPaymentService::recordPayment($pdo, $cid, 75000.00, 'Bank Transfer', 'Ref-75k', [], 1, 1);
        $this->assertSame(2, $payRes['allocated_count']);
        $this->assertSame('completed', $pdo->query("SELECT status FROM sales WHERE id = {$inv1['sale_id']}")->fetchColumn());
        $this->assertEquals(0.0, (float)$pdo->query("SELECT balance_due FROM sales WHERE id = {$inv1['sale_id']}")->fetchColumn());
        $this->assertSame('outstanding', $pdo->query("SELECT status FROM sales WHERE id = {$inv2['sale_id']}")->fetchColumn());
        $this->assertEquals(25000.0, (float)$pdo->query("SELECT balance_due FROM sales WHERE id = {$inv2['sale_id']}")->fetchColumn());
        $this->assertEquals(25000.0, (float)$pdo->query("SELECT outstanding_balance FROM customers WHERE id = {$cid}")->fetchColumn());

        // 2. Purchase Return deducts stock and credits supplier payable
        $pdo->prepare("INSERT INTO suppliers (tenant_id, name, outstanding_balance, is_active) VALUES (1, 'Return Vendor', 0.00, 1)")->execute();
        $supId = (int)$pdo->lastInsertId();
        $poId = PurchaseService::createPurchaseOrder($pdo, $supId, 'PO-PR-' . bin2hex(random_bytes(3)), [
            ['product_id' => $pid, 'qty' => 10, 'unit_cost' => 8000.00],
        ], '', 1, 1);
        $piId = (int)$pdo->query("SELECT id FROM purchase_items WHERE purchase_id = {$poId} LIMIT 1")->fetchColumn();
        PurchaseService::receiveGrn($pdo, $poId, [
            ['purchase_item_id' => $piId, 'product_id' => $pid, 'qty_received' => 10, 'unit_cost' => 8000.00],
        ], 0.0, '', 1, 'SINV-1', date('Y-m-d'), 1);
        // Stock was 40 + 10 = 50; supplier balance = 80,000
        $credit = PurchaseService::processPurchaseReturn($pdo, $poId, $pid, 3, 'Bent beams', 1, 1);
        $this->assertEquals(24000.0, $credit);
        $this->assertEquals(47.0, (float)$pdo->query("SELECT stock_qty FROM products WHERE id = {$pid}")->fetchColumn());
        $this->assertEquals(56000.0, (float)$pdo->query("SELECT outstanding_balance FROM suppliers WHERE id = {$supId}")->fetchColumn());

        // 3. Shift Cash Additions & Drawer Expenses
        $roleId = (int)$pdo->query("SELECT id FROM roles WHERE name = 'Cashier' LIMIT 1")->fetchColumn();
        $pdo->prepare("INSERT INTO users (tenant_id, role_id, full_name, username, password_hash, is_active) VALUES (1, ?, 'Shift Cash Tester', ?, ?, 1)")
            ->execute([$roleId, 'shf_mv_' . bin2hex(random_bytes(3)), password_hash('Secret123!', PASSWORD_DEFAULT)]);
        $uid = (int)$pdo->lastInsertId();

        $shiftId = ShiftService::openShift($pdo, $uid, 1, null, 5000.00);
        ShiftService::recordCashMovement($pdo, $shiftId, 'in', 1000.00, 'Added small change', $uid, 1);
        ShiftService::recordCashMovement($pdo, $shiftId, 'out', 400.00, 'Loader tips', $uid, 1);

        $shift = ShiftService::getOpenShift($pdo, $uid, 1);
        $sum = ShiftService::summarizeShift($pdo, $shift);
        $this->assertEquals(1000.0, $sum['cash_additions']);
        $this->assertEquals(400.0, $sum['cash_expenses']);
        $this->assertEquals(5600.0, $sum['expected_cash']);
    }
}
