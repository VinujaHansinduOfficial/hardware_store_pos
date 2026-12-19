<?php
declare(strict_types=1);

namespace Tests;

use App\Services\PricingService;

class PricingServiceTest extends TestBase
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

    public function testRetailWholesaleBulkAndContractorPricing(): void
    {
        $pdo = $this->pdo();
        $sku = 'TEST-PRC-' . bin2hex(random_bytes(3));
        $pdo->prepare("
            INSERT INTO products (tenant_id, name, sku, cost_price, selling_price, wholesale_price, wholesale_min_qty, stock_qty, is_active)
            VALUES (1, 'PVC Pipe 2in', ?, 600.00, 1000.00, 850.00, 10, 100, 1)
        ")->execute([$sku]);
        $pid = (int)$pdo->lastInsertId();

        // Add bulk tier: 20+ units -> 750.00 each
        $pdo->prepare("INSERT INTO product_bulk_prices (product_id, min_qty, unit_price, label) VALUES (?, 20, 750.00, 'Bulk 20+')")
            ->execute([$pid]);

        // 1. Standard retail (qty 2) -> Rs. 1000.00 (100000 cents)
        $r1 = PricingService::resolveLinePricing($pdo, 1, $pid, null, null, 2, 'retail', null);
        $this->assertSame(100000, $r1['unit_cents']);
        $this->assertSame(200000, $r1['gross_cents']);

        // 2. Wholesale mode (qty 5) -> Rs. 850.00 (85000 cents)
        $r2 = PricingService::resolveLinePricing($pdo, 1, $pid, null, null, 5, 'wholesale', null);
        $this->assertSame(85000, $r2['unit_cents']);
        $this->assertSame('wholesale', $r2['tier_tag']);

        // 3. Bulk tier (qty 25) beats wholesale -> Rs. 750.00 (75000 cents)
        $r3 = PricingService::resolveLinePricing($pdo, 1, $pid, null, null, 25, 'retail', null);
        $this->assertSame(75000, $r3['unit_cents']);
        $this->assertSame('Bulk 20+', $r3['tier_tag']);

        // 4. Contractor standing discount (10% off retail on qty 2 -> Rs. 900.00)
        $contractor = ['customer_type' => 'contractor', 'contractor_discount_pct' => 10.0];
        $r4 = PricingService::resolveLinePricing($pdo, 1, $pid, null, null, 2, 'retail', $contractor);
        $this->assertSame(90000, $r4['unit_cents']);
    }
}
