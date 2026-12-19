<?php
declare(strict_types=1);

namespace Tests;

use App\Services\SaleService;
use App\Services\ShiftService;

class ShiftServiceTest extends TestBase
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

    public function testShiftOpenSalesAndCashDrawerReconciliation(): void
    {
        $pdo = $this->pdo();
        $pdo->prepare("UPDATE store_settings SET setting_value = '0.00' WHERE tenant_id = 1 AND setting_key = 'tax_rate'")->execute();

        // Create temporary cashier user so we never collide with an open admin shift
        $roleId = (int)$pdo->query("SELECT id FROM roles WHERE name = 'Cashier' LIMIT 1")->fetchColumn();
        $uname = 'shift_cash_' . bin2hex(random_bytes(3));
        $pdo->prepare("INSERT INTO users (tenant_id, role_id, full_name, username, password_hash, is_active) VALUES (1, ?, 'Shift Cashier', ?, ?, 1)")
            ->execute([$roleId, $uname, password_hash('CashPass123!', PASSWORD_DEFAULT)]);
        $uid = (int)$pdo->lastInsertId();

        // Open shift with Rs. 5,000 float
        $shiftId = ShiftService::openShift($pdo, $uid, 1, null, 5000.00, 'Morning counter');
        $shift = ShiftService::getOpenShift($pdo, $uid, 1);
        $this->assertNotNull($shift);
        $this->assertSame($shiftId, (int)$shift['id']);

        // Record a Rs. 1,500 cash sale during this shift
        $pdo->prepare("INSERT INTO products (tenant_id, name, sku, cost_price, selling_price, stock_qty, is_active) VALUES (1, 'Shift Tape', ?, 500, 1500.00, 10, 1)")
            ->execute(['TEST-SHF-' . bin2hex(random_bytes(3))]);
        $pid = (int)$pdo->lastInsertId();

        SaleService::createSale($pdo, [
            'payment_method' => 'Cash',
            'items'          => [['product_id' => $pid, 'qty' => 1]],
        ], $uid, 1, null, 100.0);

        // Expected cash in drawer = 5000 + 1500 = 6500
        $summary = ShiftService::summarizeShift($pdo, $shift);
        $this->assertEquals(6500.0, $summary['expected_cash']);

        // Close shift with Rs. 6,450 counted -> variance = -50.00
        $closed = ShiftService::closeShift($pdo, $shiftId, $uid, 1, 6450.00, 'Short Rs 50');
        $this->assertEquals(6500.0, $closed['expected_cash']);
        $this->assertEquals(6450.0, $closed['actual_cash']);
        $this->assertEquals(-50.0, $closed['variance']);
        $this->assertNull(ShiftService::getOpenShift($pdo, $uid, 1));
    }
}
