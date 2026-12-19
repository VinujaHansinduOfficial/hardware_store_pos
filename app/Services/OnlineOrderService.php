<?php
namespace App\Services;

use App\Core\Money;
use App\Core\TenantScope;
use PDO;
use RuntimeException;

/**
 * Online Ordering & POS Synchronization Service.
 * - Server-authoritative pricing via PricingService (with branch-specific price overrides).
 * - Live stock validation before order creation.
 * - Atomic syncOrderToPosSale() locked with FOR UPDATE + UNIQUE synced_sale_id to guarantee
 *   an online order can NEVER deduct inventory twice when processed through the POS.
 */
class OnlineOrderService
{
    public static function createOrder(PDO $pdo, array $payload, int $tenantId): array
    {
        $branchId = (int)($payload['branch_id'] ?? 0);
        if ($branchId <= 0) {
            $bSt = $pdo->prepare("SELECT id FROM branches WHERE tenant_id = ? AND is_active = 1 ORDER BY is_default DESC, id ASC LIMIT 1");
            $bSt->execute([$tenantId]);
            $branchId = (int)$bSt->fetchColumn();
        }
        TenantScope::assertOwns($pdo, 'branches', $branchId, $tenantId);

        $customerId    = !empty($payload['customer_id']) ? (int)$payload['customer_id'] : null;
        $customerName  = trim((string)($payload['customer_name'] ?? ''));
        $customerPhone = trim((string)($payload['customer_phone'] ?? ''));
        $customerEmail = trim((string)($payload['customer_email'] ?? ''));
        $fulfillment   = ($payload['fulfillment_type'] ?? 'collection') === 'delivery' ? 'delivery' : 'collection';
        $address       = trim((string)($payload['delivery_address'] ?? ''));
        $paymentPolicy = trim((string)($payload['payment_policy'] ?? 'Pay on Delivery / Collection'));
        $notes         = trim((string)($payload['notes'] ?? ''));
        $rawItems      = (array)($payload['items'] ?? []);

        if ($customerName === '' || $customerPhone === '') {
            throw new RuntimeException('Customer name and phone number are required.');
        }
        if ($fulfillment === 'delivery' && $address === '') {
            throw new RuntimeException('Delivery address is required for delivery orders.');
        }
        if (empty($rawItems)) {
            throw new RuntimeException('Your cart is empty. Add at least one product.');
        }

        $customerRow = null;
        if ($customerId) {
            $customerRow = TenantScope::find($pdo, 'customers', $customerId, $tenantId);
        }

        $pricedLines = [];
        $subtotalCents = 0;

        foreach ($rawItems as $item) {
            $pid = (int)($item['product_id'] ?? 0);
            $uid = !empty($item['unit_id']) ? (int)$item['unit_id'] : null;
            $qty = (float)($item['qty'] ?? 0);
            if ($pid <= 0 || $qty <= 0) continue;

            // Verify product is public & active
            $pChk = $pdo->prepare("SELECT id, name, stock_qty, is_public FROM products WHERE id = ? AND tenant_id = ? AND is_active = 1 LIMIT 1");
            $pChk->execute([$pid, $tenantId]);
            $prod = $pChk->fetch();
            if (!$prod || (int)$prod['is_public'] !== 1) {
                throw new RuntimeException("Product #{$pid} is not available for online ordering.");
            }

            $pricing = PricingService::resolveLinePricing($pdo, $tenantId, $pid, null, $uid, $qty, 'retail', $customerRow, $branchId);
            if ((float)$prod['stock_qty'] < $pricing['base_qty'] - 0.0001) {
                throw new RuntimeException("Insufficient stock for {$prod['name']} (Available: " . (float)$prod['stock_qty'] . ").");
            }

            $subtotalCents += $pricing['gross_cents'];
            $pricedLines[] = [
                'product_id' => $pid,
                'unit_id'    => $pricing['unit_id'],
                'qty'        => $qty,
                'unit_cents' => $pricing['unit_cents'],
                'line_cents' => $pricing['gross_cents'],
            ];
        }

        if (empty($pricedLines)) {
            throw new RuntimeException('No valid products found in order.');
        }

        $next = (int)$pdo->query("SELECT COALESCE(MAX(id), 0) + 1 FROM online_orders")->fetchColumn();
        $orderNo = 'WEB-' . date('Ymd') . '-' . str_pad((string)$next, 4, '0', STR_PAD_LEFT);

        $startedTx = !$pdo->inTransaction();
        if ($startedTx) $pdo->beginTransaction();
        try {
            $pdo->prepare("
                INSERT INTO online_orders
                    (tenant_id, order_number, branch_id, customer_id, customer_name, customer_phone, customer_email,
                     fulfillment_type, delivery_address, payment_policy, subtotal, total_amount, status, notes)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'pending_confirmation', ?)
            ")->execute([
                $tenantId,
                $orderNo,
                $branchId,
                $customerId,
                $customerName,
                $customerPhone,
                $customerEmail ?: null,
                $fulfillment,
                $address ?: null,
                $paymentPolicy,
                Money::formatDecimal($subtotalCents),
                Money::formatDecimal($subtotalCents),
                $notes ?: null,
            ]);
            $orderId = (int)$pdo->lastInsertId();

            $ins = $pdo->prepare("
                INSERT INTO online_order_items (order_id, product_id, unit_id, qty, unit_price, line_total)
                VALUES (?, ?, ?, ?, ?, ?)
            ");
            foreach ($pricedLines as $ln) {
                $ins->execute([
                    $orderId,
                    $ln['product_id'],
                    $ln['unit_id'],
                    $ln['qty'],
                    Money::formatDecimal($ln['unit_cents']),
                    Money::formatDecimal($ln['line_cents']),
                ]);
            }

            NotificationService::emit(
                $pdo,
                'online_order',
                "New Online Order {$orderNo}",
                "{$customerName} ({$fulfillment}) — " . Money::formatDecimal($subtotalCents),
                '/modules/online_orders/index.php',
                $tenantId
            );

            if ($startedTx) $pdo->commit();
            return [
                'order_id'     => $orderId,
                'order_number' => $orderNo,
                'total_cents'  => $subtotalCents,
                'status'       => 'pending_confirmation',
            ];
        } catch (\Throwable $e) {
            if ($startedTx && $pdo->inTransaction()) $pdo->rollBack();
            throw $e;
        }
    }

    public static function updateStatus(PDO $pdo, int $orderId, string $status, int $userId, int $tenantId): void
    {
        $allowed = ['pending_confirmation', 'confirmed', 'processing', 'completed', 'cancelled'];
        if (!in_array($status, $allowed, true)) {
            throw new RuntimeException('Invalid order status.');
        }
        $order = TenantScope::assertOwns($pdo, 'online_orders', $orderId, $tenantId);
        if ($order['status'] === 'synced_to_pos' && $status === 'cancelled') {
            throw new RuntimeException('Order is already synced to POS Sale #' . $order['synced_sale_id'] . '. Void or refund the POS sale instead.');
        }

        $pdo->prepare("UPDATE online_orders SET status = ? WHERE id = ? AND tenant_id = ?")
            ->execute([$status, $orderId, $tenantId]);

        AuditService::log($pdo, 'online_order.status', 'online_order', $orderId, [
            'order_number' => $order['order_number'],
            'status'       => $status,
        ], $userId, $tenantId);

        if ($status === 'confirmed' && !empty($order['customer_email'])) {
            NotificationDispatcherService::enqueueEvent($pdo, $tenantId, 'order_confirmed', (string)$order['customer_email'], [
                'order_number'  => $order['order_number'],
                'customer_name' => $order['customer_name'],
                'total_amount'  => $order['total_amount'],
            ]);
        }
    }

    /**
     * Atomically converts a confirmed online order into a POS sale (deducting stock ONCE).
     * Calling this twice on the same order is strictly rejected via row lock + synced_sale_id guard.
     */
    public static function syncOrderToPosSale(
        PDO $pdo,
        int $orderId,
        string $paymentMethod,
        int $userId,
        int $tenantId
    ): array {
        $startedTx = !$pdo->inTransaction();
        if ($startedTx) $pdo->beginTransaction();
        try {
            $st = $pdo->prepare("SELECT * FROM online_orders WHERE id = ? AND tenant_id = ? FOR UPDATE");
            $st->execute([$orderId, $tenantId]);
            $order = $st->fetch();
            if (!$order) {
                throw new RuntimeException("Online order #{$orderId} not found.");
            }
            if (!empty($order['synced_sale_id']) || $order['status'] === 'synced_to_pos') {
                throw new RuntimeException("Order {$order['order_number']} is already synced to POS Sale #{$order['synced_sale_id']}. Double stock deduction prevented.");
            }
            if ($order['status'] === 'cancelled') {
                throw new RuntimeException('Cancelled online orders cannot be synced to POS.');
            }

            $liSt = $pdo->prepare("SELECT * FROM online_order_items WHERE order_id = ?");
            $liSt->execute([$orderId]);
            $items = $liSt->fetchAll();
            if (empty($items)) {
                throw new RuntimeException('Online order contains no items.');
            }

            $saleItems = [];
            foreach ($items as $li) {
                $saleItems[] = [
                    'product_id' => (int)$li['product_id'],
                    'unit_id'    => !empty($li['unit_id']) ? (int)$li['unit_id'] : null,
                    'qty'        => (float)$li['qty'],
                ];
            }

            // Use branch's default warehouse for stock deduction
            $wSt = $pdo->prepare("SELECT id FROM warehouses WHERE tenant_id = ? AND branch_id = ? AND is_active = 1 ORDER BY is_default DESC, id ASC LIMIT 1");
            $wSt->execute([$tenantId, (int)$order['branch_id']]);
            $warehouseId = (int)$wSt->fetchColumn() ?: null;

            $saleRes = SaleService::createSale($pdo, [
                'customer_id'    => $order['customer_id'] ? (int)$order['customer_id'] : null,
                'payment_method' => $paymentMethod ?: 'Cash',
                'branch_id'      => (int)$order['branch_id'],
                'warehouse_id'   => $warehouseId,
                'notes'          => 'Synced from Online Order ' . $order['order_number'],
                'items'          => $saleItems,
            ], $userId, $tenantId, null, 100.0);

            $saleId = (int)$saleRes['sale_id'];
            $pdo->prepare("UPDATE online_orders SET status = 'synced_to_pos', synced_sale_id = ? WHERE id = ? AND tenant_id = ?")
                ->execute([$saleId, $orderId, $tenantId]);

            // Auto-create delivery order if fulfillment is delivery
            $deliveryId = null;
            if ($order['fulfillment_type'] === 'delivery') {
                $deliveryId = DeliveryService::create($pdo, [
                    'sale_id'          => $saleId,
                    'customer_id'      => $order['customer_id'],
                    'customer_name'    => $order['customer_name'],
                    'customer_phone'   => $order['customer_phone'],
                    'delivery_address' => $order['delivery_address'],
                    'status'           => 'scheduled',
                    'notes'            => 'Online Order ' . $order['order_number'],
                ], $userId, $tenantId);
            }

            AuditService::log($pdo, 'online_order.sync_pos', 'online_order', $orderId, [
                'order_number' => $order['order_number'],
                'sale_id'      => $saleId,
                'delivery_id'  => $deliveryId,
            ], $userId, $tenantId);

            if ($startedTx) $pdo->commit();
            return [
                'order_id'    => $orderId,
                'sale_id'     => $saleId,
                'delivery_id' => $deliveryId,
                'net_cents'   => $saleRes['net_cents'],
            ];
        } catch (\Throwable $e) {
            if ($startedTx && $pdo->inTransaction()) $pdo->rollBack();
            throw $e;
        }
    }
}
