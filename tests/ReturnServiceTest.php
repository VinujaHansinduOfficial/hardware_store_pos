<?php
declare(strict_types=1);

namespace Tests;

use App\Services\ReturnService;
use App\Services\SaleService;
use RuntimeException;

class ReturnServiceTest extends TestBase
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

    public function testPartialFullReturnAndOverReturnGuard(): void
    {
        $pdo = $this->pdo();
        $pdo->prepare("UPDATE store_settings SET setting_value = '0.00' WHERE tenant_id = 1 AND setting_key = 'tax_rate'")->execute();
        $pdo->prepare("INSERT INTO products (tenant_id, name, sku, cost_price, selling_price, stock_qty, is_active) VALUES (1, 'Return Wrench', ?, 300, 500.00, 10, 1)")
            ->execute(['TEST-RET-' . bin2hex(random_bytes(3))]);
        $pid = (int)$pdo->lastInsertId();

        $sale = SaleService::createSale($pdo, [
            'payment_method' => 'Cash',
            'items'          => [['product_id' => $pid, 'qty' => 4]],
        ], 1, 1, null, 100.0);
        $saleId = (int)$sale['sale_id'];
        $this->assertEquals(6.0, (float)$pdo->query("SELECT stock_qty FROM products WHERE id = {$pid}")->fetchColumn());

        // Partial return of 1 unit -> Rs. 500 refund, stock back to 7, status partially_refunded
        $ref1 = ReturnService::processReturn($pdo, $saleId, [$pid => 1], 'Extra unit', true, 1, 1);
        $this->assertEquals(500.0, $ref1);
        $this->assertEquals(7.0, (float)$pdo->query("SELECT stock_qty FROM products WHERE id = {$pid}")->fetchColumn());
        $this->assertSame('partially_refunded', $pdo->query("SELECT status FROM sales WHERE id = {$saleId}")->fetchColumn());

        // Attempting to return 4 more (only 3 left) must throw
        $overBlocked = false;
        try {
            ReturnService::processReturn($pdo, $saleId, [$pid => 4], 'Too many', true, 1, 1);
        } catch (RuntimeException $e) {
            $overBlocked = str_contains($e->getMessage(), 'exceeds returnable');
        }
        $this->assertTrue($overBlocked);

        // Return remaining 3 units -> Rs. 1500 refund, stock back to 10, status refunded
        $ref2 = ReturnService::processReturn($pdo, $saleId, [$pid => 3], 'Remaining units', true, 1, 1);
        $this->assertEquals(1500.0, $ref2);
        $this->assertEquals(10.0, (float)$pdo->query("SELECT stock_qty FROM products WHERE id = {$pid}")->fetchColumn());
        $this->assertSame('refunded', $pdo->query("SELECT status FROM sales WHERE id = {$saleId}")->fetchColumn());
    }
}
