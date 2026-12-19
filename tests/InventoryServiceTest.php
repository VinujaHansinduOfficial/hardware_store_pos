<?php
declare(strict_types=1);

namespace Tests;

use App\Services\InventoryService;
use RuntimeException;

class InventoryServiceTest extends TestBase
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

    public function testBlocksNegativeStockByDefault(): void
    {
        $pdo = $this->pdo();
        $pdo->prepare("INSERT INTO products (tenant_id, name, sku, cost_price, selling_price, stock_qty, reorder_level, is_active) VALUES (1, 'Test Hammer', ?, 500, 800, 5, 2, 1)")
            ->execute(['TEST-INV-' . bin2hex(random_bytes(3))]);
        $pid = (int)$pdo->lastInsertId();

        $this->expectException(RuntimeException::class);
        InventoryService::recordMovement($pdo, $pid, 'stock_out', 6, 'sale', null, 'Over-sell test', null, null, null, 1, false);
    }

    public function testProductAndVariantStockStaySynchronized(): void
    {
        $pdo = $this->pdo();
        $sku = 'TEST-VAR-' . bin2hex(random_bytes(3));
        $pdo->prepare("INSERT INTO products (tenant_id, name, sku, cost_price, selling_price, stock_qty, reorder_level, is_active) VALUES (1, 'Test Paint', ?, 1000, 1500, 10, 2, 1)")
            ->execute([$sku]);
        $pid = (int)$pdo->lastInsertId();

        $pdo->prepare("INSERT INTO product_variants (product_id, variant_name, sku, cost_price, selling_price, wholesale_price, stock_qty, is_active) VALUES (?, '5L White', ?, 1000, 1500, 1300, 3, 1)")
            ->execute([$pid, $sku . '-5L']);
        $vid = (int)$pdo->lastInsertId();

        // Attempting to sell 4 of variant (only 3 variant stock even though product has 10) must fail without mutating either
        $failed = false;
        try {
            InventoryService::recordMovement($pdo, $pid, 'stock_out', 4, 'sale', null, 'Variant over-sell', null, null, $vid, 1, false);
        } catch (RuntimeException $e) {
            $failed = true;
            $this->assertStringContainsString('Insufficient stock', $e->getMessage());
        }
        $this->assertTrue($failed, 'Expected variant insufficient stock rejection.');

        // Verify product stock was NOT mutated
        $pQty = (float)$pdo->query("SELECT stock_qty FROM products WHERE id = {$pid}")->fetchColumn();
        $vQty = (float)$pdo->query("SELECT stock_qty FROM product_variants WHERE id = {$vid}")->fetchColumn();
        $this->assertEquals(10.0, $pQty);
        $this->assertEquals(3.0, $vQty);

        // Valid deduction of 2 units updates both identically
        $newBal = InventoryService::recordMovement($pdo, $pid, 'stock_out', 2, 'sale', null, 'Valid sale', null, null, $vid, 1, false);
        $this->assertEquals(8.0, $newBal);
        $vQtyAfter = (float)$pdo->query("SELECT stock_qty FROM product_variants WHERE id = {$vid}")->fetchColumn();
        $this->assertEquals(1.0, $vQtyAfter);
    }
}
