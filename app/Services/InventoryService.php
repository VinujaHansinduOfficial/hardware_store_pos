<?php
namespace App\Services;

use PDO;
use RuntimeException;

class InventoryService
{
    public static function recordMovement(
        PDO $pdo,
        int $productId,
        string $type,
        float $qty,
        string $referenceType = 'manual',
        ?int $referenceId = null,
        string $notes = '',
        ?int $userId = null,
        ?int $warehouseId = null,
        ?int $variantId = null
    ): float {
        if ($qty <= 0 && $type !== 'adjustment') {
            throw new RuntimeException('Movement quantity must be greater than zero.');
        }

        $lock = $pdo->prepare("SELECT stock_qty FROM products WHERE id = ? FOR UPDATE");
        $lock->execute([$productId]);
        $row = $lock->fetch();
        if (!$row) {
            throw new RuntimeException("Product #{$productId} not found.");
        }

        $current = (float)$row['stock_qty'];
        if ($type === 'stock_in') {
            $delta = abs($qty);
            $logQty = abs($qty);
        } elseif ($type === 'stock_out') {
            $delta = -abs($qty);
            $logQty = abs($qty);
        } elseif ($type === 'adjustment') {
            $delta = $qty;
            $logQty = $qty;
        } else {
            throw new RuntimeException("Invalid inventory transaction type: {$type}");
        }

        $newBalance = $current + $delta;

        $pdo->prepare("UPDATE products SET stock_qty = ? WHERE id = ?")
            ->execute([$newBalance, $productId]);

        if ($variantId && $variantId > 0) {
            $pdo->prepare("UPDATE product_variants SET stock_qty = GREATEST(0, stock_qty + ?) WHERE id = ?")
                ->execute([$delta, $variantId]);
        }

        $whId = $warehouseId ?: WarehouseService::getDefaultWarehouseId($pdo);
        if ($whId > 0) {
            WarehouseService::adjustWarehouseStock($pdo, $whId, $productId, $delta);
        }

        $pdo->prepare("
            INSERT INTO inventory_transactions
                (product_id, warehouse_id, variant_id, transaction_type, qty, balance_after, reference_type, reference_id, notes, user_id, created_at)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())
        ")->execute([
            $productId,
            $whId ?: null,
            $variantId ?: null,
            $type,
            $logQty,
            $newBalance,
            $referenceType,
            $referenceId,
            $notes,
            $userId,
        ]);

        return $newBalance;
    }
}
