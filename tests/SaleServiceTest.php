<?php
declare(strict_types=1);

namespace Tests;

use App\Core\Money;
use App\Services\SaleService;
use RuntimeException;

class SaleServiceTest extends TestBase
{
    public function testIgnoresClientPriceTamperingAndComputesServerTotal(): void
    {
        $pdo = $this->pdo();
        $pdo->beginTransaction();
        try {
            // Ensure store tax rate = 0 for deterministic price assertion
            $pdo->prepare("UPDATE store_settings SET setting_value = '0.00' WHERE tenant_id = 1 AND setting_key = 'tax_rate'")->execute();

            $pdo->prepare("INSERT INTO products (tenant_id, name, sku, cost_price, selling_price, stock_qty, is_active) VALUES (1, 'Power Drill', ?, 8000, 12500.00, 10, 1)")
                ->execute(['TEST-DRL-' . bin2hex(random_bytes(3))]);
            $pid = (int)$pdo->lastInsertId();

            // Client attempts to tamper price down to Rs. 1.00!
            $res = SaleService::createSale($pdo, [
                'payment_method' => 'Cash',
                'price_tier'     => 'retail',
                'items'          => [[
                    'product_id' => $pid,
                    'qty'        => 2,
                    'unit_price' => 1.00,
                    'line_total' => 2.00,
                ]],
            ], 1, 1, null, 100.0);

            // Server MUST charge 2 * 12500.00 = 25000.00 (2500000 cents)
            $this->assertSame(Money::toCents(25000.00), $res['net_cents']);
            $stockAfter = (float)$pdo->query("SELECT stock_qty FROM products WHERE id = {$pid}")->fetchColumn();
            $this->assertEquals(8.0, $stockAfter);
        } finally {
            if ($pdo->inTransaction()) $pdo->rollBack();
        }
    }

    public function testEnforcesDiscountCapAndAtomicCreditLimit(): void
    {
        $pdo = $this->pdo();
        $pdo->beginTransaction();
        try {
            $pdo->prepare("UPDATE store_settings SET setting_value = '0.00' WHERE tenant_id = 1 AND setting_key = 'tax_rate'")->execute();
            $pdo->prepare("INSERT INTO products (tenant_id, name, sku, cost_price, selling_price, stock_qty, is_active) VALUES (1, 'Cement Bag', ?, 1500, 2000.00, 50, 1)")
                ->execute(['TEST-CEM-' . bin2hex(random_bytes(3))]);
            $pid = (int)$pdo->lastInsertId();

            // Cashier capped at 5% tries to give 50% discount without Manager PIN -> MUST reject
            $rejected = false;
            try {
                SaleService::createSale($pdo, [
                    'payment_method' => 'Cash',
                    'bill_discount'  => 1000.00,
                    'items'          => [['product_id' => $pid, 'qty' => 1]],
                ], 1, 1, null, 5.0);
            } catch (RuntimeException $e) {
                $rejected = str_contains($e->getMessage(), 'Manager PIN');
            }
            $this->assertTrue($rejected, 'Expected excessive discount without Manager PIN to be rejected.');

            // Credit limit enforcement: customer has Rs. 3000 limit, Rs. 2000 outstanding, attempts Rs. 2000 credit sale
            $pdo->prepare("INSERT INTO customers (tenant_id, name, outstanding_balance, credit_limit, is_active) VALUES (1, 'Credit Test Cust', 2000.00, 3000.00, 1)")->execute();
            $cid = (int)$pdo->lastInsertId();

            $creditRejected = false;
            try {
                SaleService::createSale($pdo, [
                    'customer_id'    => $cid,
                    'payment_method' => 'Outstanding',
                    'is_outstanding' => 1,
                    'items'          => [['product_id' => $pid, 'qty' => 1]],
                ], 1, 1, null, 100.0);
            } catch (RuntimeException $e) {
                $creditRejected = str_contains($e->getMessage(), 'Credit limit exceeded');
            }
            $this->assertTrue($creditRejected, 'Expected credit limit exceeded exception.');
        } finally {
            if ($pdo->inTransaction()) $pdo->rollBack();
        }
    }

    public function testAtomicOfflineSyncIdempotencyAndManagerPinVoid(): void
    {
        $pdo = $this->pdo();
        $uuid = 'test-uuid-' . bin2hex(random_bytes(8));
        $pid = 0;
        $saleId = 0;
        $adminId = 0;

        try {
            // Create temporary admin with known PIN 4829
            $uname = 'pin_mgr_' . bin2hex(random_bytes(3));
            $roleId = (int)$pdo->query("SELECT id FROM roles WHERE name = 'Admin' LIMIT 1")->fetchColumn();
            $pdo->prepare("INSERT INTO users (tenant_id, role_id, full_name, username, password_hash, manager_pin_hash, is_active) VALUES (1, ?, 'PIN Tester', ?, ?, ?, 1)")
                ->execute([$roleId, $uname, password_hash('SecretPass123!', PASSWORD_DEFAULT), password_hash('4829', PASSWORD_DEFAULT)]);
            $adminId = (int)$pdo->lastInsertId();

            $pdo->prepare("INSERT INTO products (tenant_id, name, sku, cost_price, selling_price, stock_qty, is_active) VALUES (1, 'Sync Bolt', ?, 50, 100.00, 10, 1)")
                ->execute(['TEST-SYN-' . bin2hex(random_bytes(3))]);
            $pid = (int)$pdo->lastInsertId();

            $payload = [
                'client_tx_uuid' => $uuid,
                'payment_method' => 'Cash',
                'items'          => [['product_id' => $pid, 'qty' => 3]],
            ];

            // First sync succeeds and deducts 3 -> 7 remaining
            $first = SaleService::createSale($pdo, $payload, $adminId, 1, null, 100.0);
            $this->assertSame('synced', $first['status']);
            $saleId = (int)$first['sale_id'];
            $this->assertEquals(7.0, (float)$pdo->query("SELECT stock_qty FROM products WHERE id = {$pid}")->fetchColumn());

            // Duplicate replay with same UUID returns duplicate and does NOT deduct stock again
            $second = SaleService::createSale($pdo, $payload, $adminId, 1, null, 100.0);
            $this->assertSame('duplicate', $second['status']);
            $this->assertSame($saleId, (int)$second['sale_id']);
            $this->assertEquals(7.0, (float)$pdo->query("SELECT stock_qty FROM products WHERE id = {$pid}")->fetchColumn());

            // Wrong Manager PIN must fail to void
            $badPinFailed = false;
            try {
                SaleService::voidSale($pdo, $saleId, 'Duplicate bill', '0000', $adminId, 1);
            } catch (RuntimeException $e) {
                $badPinFailed = str_contains($e->getMessage(), 'Invalid Manager PIN');
            }
            $this->assertTrue($badPinFailed);

            // Valid Manager PIN voids the sale and restocks 3 -> back to 10
            SaleService::voidSale($pdo, $saleId, 'Customer cancelled', '4829', $adminId, 1);
            $this->assertSame('voided', $pdo->query("SELECT status FROM sales WHERE id = {$saleId}")->fetchColumn());
            $this->assertEquals(10.0, (float)$pdo->query("SELECT stock_qty FROM products WHERE id = {$pid}")->fetchColumn());
        } finally {
            if ($saleId > 0) {
                $pdo->prepare("DELETE FROM offline_sync_logs WHERE client_tx_uuid = ?")->execute([$uuid]);
                $pdo->prepare("DELETE FROM inventory_transactions WHERE reference_id = ?")->execute([$saleId]);
                $pdo->prepare("DELETE FROM sale_items WHERE sale_id = ?")->execute([$saleId]);
                $pdo->prepare("DELETE FROM audit_logs WHERE entity_id = ? AND entity_type = 'sale'")->execute([$saleId]);
                $pdo->prepare("DELETE FROM sales WHERE id = ?")->execute([$saleId]);
            }
            if ($pid > 0) {
                $pdo->prepare("DELETE FROM warehouse_stock WHERE product_id = ?")->execute([$pid]);
                $pdo->prepare("DELETE FROM products WHERE id = ?")->execute([$pid]);
            }
            if ($adminId > 0) {
                $pdo->prepare("DELETE FROM users WHERE id = ?")->execute([$adminId]);
            }
        }
    }
}
