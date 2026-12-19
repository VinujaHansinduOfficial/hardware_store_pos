<?php
namespace App\Services;

use PDO;
use RuntimeException;

class WarehouseService
{
    public static function getDefaultBranchId(PDO $pdo): int
    {
        return (int)($pdo->query("SELECT id FROM branches WHERE is_default = 1 AND is_active = 1 LIMIT 1")->fetchColumn()
            ?: $pdo->query("SELECT id FROM branches WHERE is_active = 1 ORDER BY id ASC LIMIT 1")->fetchColumn());
    }

    public static function getDefaultWarehouseId(PDO $pdo, ?int $branchId = null): int
    {
        if ($branchId) {
            $st = $pdo->prepare("SELECT id FROM warehouses WHERE branch_id = ? AND is_active = 1 ORDER BY is_default DESC, id ASC LIMIT 1");
            $st->execute([$branchId]);
            $found = (int)$st->fetchColumn();
            if ($found > 0) return $found;
        }
        return (int)($pdo->query("SELECT id FROM warehouses WHERE is_default = 1 AND is_active = 1 LIMIT 1")->fetchColumn()
            ?: $pdo->query("SELECT id FROM warehouses WHERE is_active = 1 ORDER BY id ASC LIMIT 1")->fetchColumn());
    }

    public static function adjustWarehouseStock(PDO $pdo, int $warehouseId, int $productId, float $delta): void
    {
        if ($warehouseId <= 0) return;
        $pdo->prepare("
            INSERT INTO warehouse_stock (warehouse_id, product_id, stock_qty)
            VALUES (?, ?, ?)
            ON DUPLICATE KEY UPDATE stock_qty = stock_qty + VALUES(stock_qty)
        ")->execute([$warehouseId, $productId, $delta]);
    }

    public static function transfer(
        PDO $pdo,
        int $fromWarehouseId,
        int $toWarehouseId,
        array $items,
        string $notes = '',
        ?int $userId = null
    ): string {
        if ($fromWarehouseId <= 0 || $toWarehouseId <= 0 || $fromWarehouseId === $toWarehouseId) {
            throw new RuntimeException('Source and destination warehouses must be different.');
        }

        $clean = [];
        foreach ($items as $it) {
            $pid = (int)($it['product_id'] ?? 0);
            $qty = (float)($it['qty'] ?? 0);
            if ($pid > 0 && $qty > 0) $clean[] = ['product_id' => $pid, 'qty' => $qty];
        }
        if (empty($clean)) {
            throw new RuntimeException('Add at least one product with quantity greater than 0.');
        }

        $next = (int)$pdo->query("SELECT COALESCE(MAX(id), 0) + 1 FROM stock_transfers")->fetchColumn();
        $trNumber = 'TRF-' . date('Ymd') . '-' . str_pad((string)$next, 4, '0', STR_PAD_LEFT);

        $pdo->beginTransaction();
        try {
            $pdo->prepare("
                INSERT INTO stock_transfers (transfer_number, from_warehouse_id, to_warehouse_id, status, notes, user_id)
                VALUES (?, ?, ?, 'completed', ?, ?)
            ")->execute([$trNumber, $fromWarehouseId, $toWarehouseId, $notes ?: null, $userId]);
            $trId = (int)$pdo->lastInsertId();

            $itStmt = $pdo->prepare("INSERT INTO stock_transfer_items (transfer_id, product_id, qty) VALUES (?, ?, ?)");
            $txStmt = $pdo->prepare("
                INSERT INTO inventory_transactions
                    (product_id, warehouse_id, transaction_type, qty, reference_type, reference_id, notes, user_id, created_at)
                VALUES (?, ?, ?, ?, 'transfer', ?, ?, ?, NOW())
            ");

            foreach ($clean as $line) {
                // Verify source warehouse has enough stock
                $chk = $pdo->prepare("SELECT COALESCE(stock_qty, 0) FROM warehouse_stock WHERE warehouse_id = ? AND product_id = ?");
                $chk->execute([$fromWarehouseId, $line['product_id']]);
                $avail = (float)$chk->fetchColumn();
                if ($avail < $line['qty'] - 0.0001) {
                    throw new RuntimeException("Insufficient stock in source warehouse for product #{$line['product_id']} (Available: {$avail}).");
                }

                $itStmt->execute([$trId, $line['product_id'], $line['qty']]);
                self::adjustWarehouseStock($pdo, $fromWarehouseId, $line['product_id'], -$line['qty']);
                self::adjustWarehouseStock($pdo, $toWarehouseId, $line['product_id'], $line['qty']);

                $txStmt->execute([$line['product_id'], $fromWarehouseId, 'stock_out', $line['qty'], $trId, "Transfer {$trNumber} out", $userId]);
                $txStmt->execute([$line['product_id'], $toWarehouseId, 'stock_in', $line['qty'], $trId, "Transfer {$trNumber} in", $userId]);
            }

            $pdo->commit();
            return $trNumber;
        } catch (\Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
    }
}
