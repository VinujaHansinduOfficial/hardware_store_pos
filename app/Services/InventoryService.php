<?php
namespace App\Services;

use App\Core\TenantScope;
use PDO;
use RuntimeException;

class InventoryService
{
    /**
     * Checks whether negative stock is allowed for this tenant (store_settings overrides config default).
     */
    public static function allowNegativeStock(PDO $pdo, int $tenantId): bool
    {
        try {
            $st = $pdo->prepare("SELECT setting_value FROM store_settings WHERE tenant_id = ? AND setting_key = 'allow_negative_stock' LIMIT 1");
            $st->execute([$tenantId]);
            $val = $st->fetchColumn();
            if ($val !== false) {
                return (int)$val === 1;
            }
        } catch (\Throwable $e) {
            // Fall back to config constant if table isn't ready
        }
        return defined('ALLOW_NEGATIVE_STOCK') ? (bool)ALLOW_NEGATIVE_STOCK : false;
    }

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
        ?int $variantId = null,
        ?int $tenantId = null,
        ?bool $allowNegativeOverride = null
    ): float {
        if ($qty <= 0 && $type !== 'adjustment') {
            throw new RuntimeException('Movement quantity must be greater than zero.');
        }

        $tid = $tenantId ?? TenantScope::id($pdo);

        $lock = $pdo->prepare("SELECT name, stock_qty FROM products WHERE id = ? AND tenant_id = ? FOR UPDATE");
        $lock->execute([$productId, $tid]);
        $row = $lock->fetch();
        if (!$row) {
            throw new RuntimeException("Product #{$productId} not found for current tenant.");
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

        $allowNeg = $allowNegativeOverride ?? self::allowNegativeStock($pdo, $tid);

        // Lock variant row if applicable BEFORE mutating either table so product & variant stock never drift
        $variantRow = null;
        if ($variantId && $variantId > 0) {
            $vLock = $pdo->prepare("SELECT variant_name, stock_qty FROM product_variants WHERE id = ? AND product_id = ? FOR UPDATE");
            $vLock->execute([$variantId, $productId]);
            $variantRow = $vLock->fetch();
            if (!$variantRow) {
                throw new RuntimeException("Variant #{$variantId} not found for product #{$productId}.");
            }
        }

        $newBalance = round($current + $delta, 4);
        if (!$allowNeg && $delta < 0 && $newBalance < -0.0001) {
            throw new RuntimeException(
                "Insufficient stock for {$row['name']}. Available: " . rtrim(rtrim(number_format($current, 2, '.', ''), '0'), '.') .
                ", requested: " . rtrim(rtrim(number_format(abs($delta), 2, '.', ''), '0'), '.') . "."
            );
        }

        if ($variantRow !== null) {
            $variantNew = round((float)$variantRow['stock_qty'] + $delta, 4);
            if (!$allowNeg && $delta < 0 && $variantNew < -0.0001) {
                throw new RuntimeException(
                    "Insufficient stock for variant '{$variantRow['variant_name']}'. Available: " .
                    rtrim(rtrim(number_format((float)$variantRow['stock_qty'], 2, '.', ''), '0'), '.') .
                    ", requested: " . rtrim(rtrim(number_format(abs($delta), 2, '.', ''), '0'), '.') . "."
                );
            }
            $pdo->prepare("UPDATE product_variants SET stock_qty = ? WHERE id = ? AND product_id = ?")
                ->execute([$variantNew, $variantId, $productId]);
        }

        $pdo->prepare("UPDATE products SET stock_qty = ? WHERE id = ? AND tenant_id = ?")
            ->execute([$newBalance, $productId, $tid]);

        $whId = $warehouseId ?: WarehouseService::getDefaultWarehouseId($pdo);
        if ($whId > 0) {
            WarehouseService::adjustWarehouseStock($pdo, $whId, $productId, $delta);
        }

        $pdo->prepare("
            INSERT INTO inventory_transactions
                (tenant_id, product_id, warehouse_id, variant_id, transaction_type, qty, balance_after, reference_type, reference_id, notes, user_id, created_at)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())
        ")->execute([
            $tid,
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

        if ($referenceType === 'manual') {
            AuditService::log($pdo, 'inventory.' . $type, 'product', $productId, [
                'delta'         => $delta,
                'balance_after' => $newBalance,
                'variant_id'    => $variantId,
                'notes'         => $notes,
            ], $userId, $tid);
        }

        return $newBalance;
    }
}
