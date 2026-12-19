<?php
declare(strict_types=1);

namespace Tests;

use App\Core\Money;
use App\Services\CashClosingService;
use App\Services\SaleService;
use App\Services\ShiftService;
use RuntimeException;

class SplitPaymentTest extends TestBase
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

    public function testCashAndCardSplitReconcilesShiftAndClosingAccurately(): void
    {
        $pdo = $this->pdo();
        $pdo->prepare("UPDATE store_settings SET setting_value = '0.00' WHERE tenant_id = 1 AND setting_key = 'tax_rate'")->execute();

        // Temporary cashier with open shift (Rs. 2,000 opening float)
        $roleId = (int)$pdo->query("SELECT id FROM roles WHERE name = 'Cashier' LIMIT 1")->fetchColumn();
        $pdo->prepare("INSERT INTO users (tenant_id, role_id, full_name, username, password_hash, is_active) VALUES (1, ?, 'Split Cashier', ?, ?, 1)")
            ->execute([$roleId, 'spl_cash_' . bin2hex(random_bytes(3)), password_hash('Secret123!', PASSWORD_DEFAULT)]);
        $uid = (int)$pdo->lastInsertId();

        ShiftService::openShift($pdo, $uid, 1, null, 2000.00);
        $shift = ShiftService::getOpenShift($pdo, $uid, 1);

        $pdo->prepare("INSERT INTO products (tenant_id, name, sku, cost_price, selling_price, stock_qty, is_active) VALUES (1, 'Angle Grinder', ?, 6000, 10000.00, 10, 1)")
            ->execute(['TEST-SPL-' . bin2hex(random_bytes(3))]);
        $pid = (int)$pdo->lastInsertId();

        // Bill = Rs. 10,000. Customer pays Rs. 7,000 Cash (handed 7000, applied 6000 -> change 1000) + Rs. 4,000 Card
        $res = SaleService::createSale($pdo, [
            'payment_method' => 'Split',
            'payments'       => [
                ['method' => 'Cash', 'amount' => 7000.00, 'reference' => ''],
                ['method' => 'Card', 'amount' => 4000.00, 'reference' => 'VISA-8841'],
            ],
            'items'          => [['product_id' => $pid, 'qty' => 1]],
        ], $uid, 1, null, 100.0);

        $this->assertSame('Split', $res['payment_method']);
        $this->assertSame(Money::toCents(10000.00), $res['net_cents']);
        $this->assertSame(Money::toCents(10000.00), $res['paid_cents']);
        $this->assertSame(0, $res['balance_cents']);
        $this->assertSame(Money::toCents(1000.00), $res['change_cents']);

        // Verify stored legs sum strictly to 10,000 (6,000 Cash + 4,000 Card)
        $legs = SaleService::getPayments($pdo, (int)$res['sale_id'], 1);
        $this->assertSame(2, count($legs));
        $this->assertSame('Cash', $legs[0]['payment_method']);
        $this->assertEquals(6000.0, (float)$legs[0]['amount']);
        $this->assertSame('Card', $legs[1]['payment_method']);
        $this->assertEquals(4000.0, (float)$legs[1]['amount']);
        $this->assertSame('VISA-8841', $legs[1]['reference_no']);

        // Shift summary MUST show Rs. 6,000 cash sales, Rs. 4,000 non-cash, and Rs. 8,000 expected drawer cash
        $shiftSum = ShiftService::summarizeShift($pdo, $shift);
        $this->assertEquals(6000.0, $shiftSum['cash_sales']);
        $this->assertEquals(4000.0, $shiftSum['non_cash_sales']);
        $this->assertEquals(8000.0, $shiftSum['expected_cash']);

        // Daily closing summary also includes the split tender breakdown
        $closing = CashClosingService::calculateSummary($pdo, date('Y-m-d'), 0.0, 1);
        $this->assertTrue($closing['cash_sales'] >= 6000.0);
        $this->assertTrue($closing['card_sales'] >= 4000.0);
    }

    public function testPartialCashAndCreditSplitChargesOnlyCreditPortionAndVoidsCleanly(): void
    {
        $pdo = $this->pdo();
        $pdo->prepare("UPDATE store_settings SET setting_value = '0.00' WHERE tenant_id = 1 AND setting_key = 'tax_rate'")->execute();

        // Admin user with PIN 7788
        $roleId = (int)$pdo->query("SELECT id FROM roles WHERE name = 'Admin' LIMIT 1")->fetchColumn();
        $pdo->prepare("INSERT INTO users (tenant_id, role_id, full_name, username, password_hash, manager_pin_hash, is_active) VALUES (1, ?, 'Split Admin', ?, ?, ?, 1)")
            ->execute([$roleId, 'spl_adm_' . bin2hex(random_bytes(3)), password_hash('Secret123!', PASSWORD_DEFAULT), password_hash('7788', PASSWORD_DEFAULT)]);
        $adminId = (int)$pdo->lastInsertId();

        // Contractor with Rs. 5,000 credit limit and Rs. 1,000 existing balance (Rs. 4,000 credit headroom)
        $pdo->prepare("INSERT INTO customers (tenant_id, name, customer_type, outstanding_balance, credit_limit, is_active) VALUES (1, 'Split Contractor', 'contractor', 1000.00, 5000.00, 1)")->execute();
        $cid = (int)$pdo->lastInsertId();

        $pdo->prepare("INSERT INTO products (tenant_id, name, sku, cost_price, selling_price, stock_qty, is_active) VALUES (1, 'Steel Rebar Bundle', ?, 7000, 10000.00, 10, 1)")
            ->execute(['TEST-RBR-' . bin2hex(random_bytes(3))]);
        $pid = (int)$pdo->lastInsertId();

        // Full Rs. 10,000 on credit would exceed Rs. 5,000 limit, BUT paying Rs. 7,000 Cash + Rs. 3,000 Credit leaves projected balance Rs. 4,000 <= Rs. 5,000 -> MUST SUCCEED!
        $res = SaleService::createSale($pdo, [
            'customer_id'    => $cid,
            'payment_method' => 'Split',
            'payments'       => [
                ['method' => 'Cash', 'amount' => 7000.00],
                ['method' => 'Outstanding', 'amount' => 3000.00],
            ],
            'items'          => [['product_id' => $pid, 'qty' => 1]],
        ], $adminId, 1, null, 100.0);

        $this->assertSame(Money::toCents(7000.00), $res['paid_cents']);
        $this->assertSame(Money::toCents(3000.00), $res['balance_cents']);
        $balAfter = (float)$pdo->query("SELECT outstanding_balance FROM customers WHERE id = {$cid}")->fetchColumn();
        $this->assertEquals(4000.0, $balAfter);

        // Voiding reverses ONLY the Rs. 3,000 credit leg -> balance returns strictly to Rs. 1,000
        SaleService::voidSale($pdo, (int)$res['sale_id'], 'Cancelled order', '7788', $adminId, 1);
        $balAfterVoid = (float)$pdo->query("SELECT outstanding_balance FROM customers WHERE id = {$cid}")->fetchColumn();
        $this->assertEquals(1000.0, $balAfterVoid);
    }

    public function testRejectsUnderpaidSplitPayment(): void
    {
        $pdo = $this->pdo();
        $pdo->prepare("UPDATE store_settings SET setting_value = '0.00' WHERE tenant_id = 1 AND setting_key = 'tax_rate'")->execute();
        $pdo->prepare("INSERT INTO products (tenant_id, name, sku, cost_price, selling_price, stock_qty, is_active) VALUES (1, 'Short Pay Item', ?, 500, 2000.00, 10, 1)")
            ->execute(['TEST-SHT-' . bin2hex(random_bytes(3))]);
        $pid = (int)$pdo->lastInsertId();

        $this->expectException(RuntimeException::class);
        SaleService::createSale($pdo, [
            'payment_method' => 'Split',
            'payments'       => [
                ['method' => 'Cash', 'amount' => 1000.00],
                ['method' => 'Card', 'amount' => 500.00],
            ],
            'items'          => [['product_id' => $pid, 'qty' => 1]],
        ], 1, 1, null, 100.0);
    }
}
