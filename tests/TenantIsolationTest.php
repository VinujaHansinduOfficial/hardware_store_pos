<?php
declare(strict_types=1);

namespace Tests;

use App\Core\TenantScope;
use App\Services\InventoryService;
use App\Services\SaleService;
use RuntimeException;

/**
 * Proves strict multi-tenant data isolation: Tenant B cannot read, toggle, sell,
 * or adjust inventory belonging to Tenant A.
 */
class TenantIsolationTest extends TestBase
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

    public function testTenantBCannotReadToggleOrMutateTenantAData(): void
    {
        $pdo = $this->pdo();

        // Create Tenant A and Tenant B
        $slugA = 'tenant-a-' . bin2hex(random_bytes(3));
        $slugB = 'tenant-b-' . bin2hex(random_bytes(3));
        $pdo->prepare("INSERT INTO tenants (business_name, slug, status) VALUES ('Store Alpha', ?, 'active')")->execute([$slugA]);
        $tenantA = (int)$pdo->lastInsertId();
        $pdo->prepare("INSERT INTO tenants (business_name, slug, status) VALUES ('Store Beta', ?, 'active')")->execute([$slugB]);
        $tenantB = (int)$pdo->lastInsertId();

        // Seed a product and customer owned strictly by Tenant A
        $pdo->prepare("INSERT INTO products (tenant_id, name, sku, cost_price, selling_price, stock_qty, is_active) VALUES (?, 'Alpha Secret Steel', ?, 100, 200, 25, 1)")
            ->execute([$tenantA, 'ISO-' . bin2hex(random_bytes(3))]);
        $prodA = (int)$pdo->lastInsertId();

        $pdo->prepare("INSERT INTO customers (tenant_id, name, phone, is_active) VALUES (?, 'Alpha Private Client', '0771234567', 1)")
            ->execute([$tenantA]);
        $custA = (int)$pdo->lastInsertId();

        // 1. Tenant A CAN find its own product & customer
        $this->assertNotNull(TenantScope::find($pdo, 'products', $prodA, $tenantA));
        $this->assertNotNull(TenantScope::find($pdo, 'customers', $custA, $tenantA));

        // 2. Tenant B CANNOT find Tenant A's product or customer
        $this->assertNull(TenantScope::find($pdo, 'products', $prodA, $tenantB));
        $this->assertNull(TenantScope::find($pdo, 'customers', $custA, $tenantB));

        // 3. Tenant B CANNOT toggle Tenant A's product active status
        $toggled = TenantScope::toggleActive($pdo, 'products', $prodA, $tenantB);
        $this->assertFalse($toggled);
        $this->assertSame(1, (int)$pdo->query("SELECT is_active FROM products WHERE id = {$prodA}")->fetchColumn());

        // 4. Tenant B CANNOT deduct inventory on Tenant A's product
        $invBlocked = false;
        try {
            InventoryService::recordMovement($pdo, $prodA, 'stock_out', 5, 'manual', null, 'Cross-tenant probe', null, null, null, $tenantB);
        } catch (RuntimeException $e) {
            $invBlocked = true;
        }
        $this->assertTrue($invBlocked, 'Tenant B must not be able to mutate Tenant A stock.');
        $this->assertEquals(25.0, (float)$pdo->query("SELECT stock_qty FROM products WHERE id = {$prodA}")->fetchColumn());

        // 5. Tenant B CANNOT sell Tenant A's product via SaleService
        $saleBlocked = false;
        try {
            SaleService::createSale($pdo, [
                'payment_method' => 'Cash',
                'items'          => [['product_id' => $prodA, 'qty' => 1]],
            ], 1, $tenantB, null, 100.0);
        } catch (RuntimeException $e) {
            $saleBlocked = true;
        }
        $this->assertTrue($saleBlocked, 'Tenant B must not be able to sell Tenant A product.');
    }
}
