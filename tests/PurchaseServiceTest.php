<?php
declare(strict_types=1);

namespace Tests;

use App\Services\PurchaseService;

class PurchaseServiceTest extends TestBase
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

    public function testPoAndPartialGrnWithSupplierInvoiceAndPayables(): void
    {
        $pdo = $this->pdo();

        $pdo->prepare("INSERT INTO suppliers (tenant_id, name, phone, outstanding_balance, is_active) VALUES (1, 'Lanka Hardware Distributors', '0112223334', 0.00, 1)")->execute();
        $supId = (int)$pdo->lastInsertId();

        $pdo->prepare("INSERT INTO products (tenant_id, name, sku, cost_price, selling_price, stock_qty, is_active) VALUES (1, 'Copper Wire Roll', ?, 4000.00, 5500.00, 2, 1)")
            ->execute(['TEST-PO-' . bin2hex(random_bytes(3))]);
        $pid = (int)$pdo->lastInsertId();

        // Create PO for 10 rolls @ Rs. 4,200 = Rs. 42,000
        $poNum = 'PO-TEST-' . bin2hex(random_bytes(3));
        $poId = PurchaseService::createPurchaseOrder($pdo, $supId, $poNum, [
            ['product_id' => $pid, 'qty' => 10, 'unit_cost' => 4200.00],
        ], 'Urgent wire order', 1, 1);

        $piId = (int)$pdo->query("SELECT id FROM purchase_items WHERE purchase_id = {$poId} LIMIT 1")->fetchColumn();

        // Receive 4 rolls (Rs. 16,800) with Supplier Invoice INV-9910, paying Rs. 6,800 on delivery -> Rs. 10,000 unpaid
        $grnId = PurchaseService::receiveGrn(
            $pdo,
            $poId,
            [['purchase_item_id' => $piId, 'product_id' => $pid, 'qty_received' => 4, 'unit_cost' => 4200.00]],
            6800.00,
            'First batch',
            1,
            'INV-9910',
            date('Y-m-d'),
            1
        );

        $this->assertTrue($grnId > 0);
        $this->assertSame('partial', $pdo->query("SELECT status FROM purchases WHERE id = {$poId}")->fetchColumn());
        $this->assertSame('INV-9910', $pdo->query("SELECT supplier_invoice_no FROM grns WHERE id = {$grnId}")->fetchColumn());
        $this->assertEquals(6.0, (float)$pdo->query("SELECT stock_qty FROM products WHERE id = {$pid}")->fetchColumn());
        $this->assertEquals(4200.0, (float)$pdo->query("SELECT cost_price FROM products WHERE id = {$pid}")->fetchColumn());
        $this->assertEquals(10000.0, (float)$pdo->query("SELECT outstanding_balance FROM suppliers WHERE id = {$supId}")->fetchColumn());

        // Receive remaining 6 rolls (Rs. 25,200) on credit -> PO becomes 'received', supplier payable becomes 35,200
        PurchaseService::receiveGrn(
            $pdo,
            $poId,
            [['purchase_item_id' => $piId, 'product_id' => $pid, 'qty_received' => 6, 'unit_cost' => 4200.00]],
            0.00,
            'Final batch',
            1,
            'INV-9925',
            date('Y-m-d'),
            1
        );

        $this->assertSame('received', $pdo->query("SELECT status FROM purchases WHERE id = {$poId}")->fetchColumn());
        $this->assertEquals(12.0, (float)$pdo->query("SELECT stock_qty FROM products WHERE id = {$pid}")->fetchColumn());
        $this->assertEquals(35200.0, (float)$pdo->query("SELECT outstanding_balance FROM suppliers WHERE id = {$supId}")->fetchColumn());
    }
}
