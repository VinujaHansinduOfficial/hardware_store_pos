<?php
namespace App\Services;

use PDO;
use RuntimeException;

class PurchaseService
{
    public static function generatePoNumber(PDO $pdo): string
    {
        $next = (int)$pdo->query("SELECT COALESCE(MAX(id), 0) + 1 FROM purchases")->fetchColumn();
        return 'PO-' . date('Ymd') . '-' . str_pad((string)$next, 4, '0', STR_PAD_LEFT);
    }

    public static function generateGrnNumber(PDO $pdo): string
    {
        $next = (int)$pdo->query("SELECT COALESCE(MAX(id), 0) + 1 FROM grns")->fetchColumn();
        return 'GRN-' . date('Ymd') . '-' . str_pad((string)$next, 4, '0', STR_PAD_LEFT);
    }

    public static function createPurchaseOrder(
        PDO $pdo,
        int $supplierId,
        string $poNumber,
        array $items,
        string $notes = '',
        ?int $userId = null
    ): int {
        if ($supplierId <= 0) {
            throw new RuntimeException('Please select a supplier.');
        }
        if (empty($items)) {
            throw new RuntimeException('Add at least one product to the Purchase Order.');
        }

        $total = 0.0;
        foreach ($items as $item) {
            $qty  = (float)($item['qty'] ?? 0);
            $cost = (float)($item['unit_cost'] ?? 0);
            if ($qty <= 0 || $cost < 0) {
                throw new RuntimeException('Invalid quantity or unit cost in purchase items.');
            }
            $total += $qty * $cost;
        }

        $pdo->beginTransaction();
        try {
            $stmt = $pdo->prepare("
                INSERT INTO purchases
                    (supplier_id, user_id, po_number, purchase_date, total_amount, paid_amount, outstanding_amount, status, notes)
                VALUES (?, ?, ?, NOW(), ?, 0, ?, 'pending', ?)
            ");
            $stmt->execute([$supplierId, $userId, $poNumber, $total, $total, $notes]);
            $poId = (int)$pdo->lastInsertId();

            $itemStmt = $pdo->prepare("
                INSERT INTO purchase_items (purchase_id, product_id, qty, received_qty, unit_cost, line_total)
                VALUES (?, ?, ?, 0, ?, ?)
            ");
            foreach ($items as $item) {
                $pid  = (int)$item['product_id'];
                $qty  = (float)$item['qty'];
                $cost = (float)$item['unit_cost'];
                $itemStmt->execute([$poId, $pid, $qty, $cost, $qty * $cost]);
            }

            $pdo->commit();
            return $poId;
        } catch (\Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
    }

    /**
     * Receives goods against an existing Purchase Order (supports partial & full GRNs).
     * Updates product stock, logs inventory_transactions, updates PO status, and credits supplier outstanding balance.
     */
    public static function receiveGrn(
        PDO $pdo,
        int $purchaseId,
        array $receivedRows,
        float $paidNow = 0.0,
        string $notes = '',
        ?int $userId = null
    ): int {
        $poStmt = $pdo->prepare("SELECT * FROM purchases WHERE id = ?");
        $poStmt->execute([$purchaseId]);
        $po = $poStmt->fetch();
        if (!$po) {
            throw new RuntimeException('Purchase Order not found.');
        }

        $validLines = [];
        $grnTotal = 0.0;

        foreach ($receivedRows as $row) {
            $qty = (float)($row['qty_received'] ?? 0);
            if ($qty <= 0) continue;
            $cost = (float)($row['unit_cost'] ?? 0);
            $line = $qty * $cost;
            $grnTotal += $line;
            $validLines[] = [
                'purchase_item_id' => (int)$row['purchase_item_id'],
                'product_id'       => (int)$row['product_id'],
                'qty_received'     => $qty,
                'unit_cost'        => $cost,
                'line_total'       => $line,
            ];
        }

        if (empty($validLines)) {
            throw new RuntimeException('Enter at least one received quantity greater than 0.');
        }

        $pdo->beginTransaction();
        try {
            $grnNumber = self::generateGrnNumber($pdo);
            $pdo->prepare("
                INSERT INTO grns (purchase_id, grn_number, received_by, received_date, total_received_value, notes)
                VALUES (?, ?, ?, NOW(), ?, ?)
            ")->execute([$purchaseId, $grnNumber, $userId, $grnTotal, $notes]);
            $grnId = (int)$pdo->lastInsertId();

            $grnItemStmt = $pdo->prepare("
                INSERT INTO grn_items (grn_id, purchase_item_id, product_id, qty_received, unit_cost, line_total)
                VALUES (?, ?, ?, ?, ?, ?)
            ");
            $updPoItem = $pdo->prepare("
                UPDATE purchase_items SET received_qty = received_qty + ?, unit_cost = ? WHERE id = ?
            ");
            $updCost = $pdo->prepare("UPDATE products SET cost_price = ? WHERE id = ?");

            foreach ($validLines as $line) {
                $grnItemStmt->execute([
                    $grnId,
                    $line['purchase_item_id'],
                    $line['product_id'],
                    $line['qty_received'],
                    $line['unit_cost'],
                    $line['line_total'],
                ]);
                $updPoItem->execute([$line['qty_received'], $line['unit_cost'], $line['purchase_item_id']]);
                if ($line['unit_cost'] > 0) {
                    $updCost->execute([$line['unit_cost'], $line['product_id']]);
                }

                InventoryService::recordMovement(
                    $pdo,
                    $line['product_id'],
                    'stock_in',
                    $line['qty_received'],
                    'grn',
                    $grnId,
                    "GRN {$grnNumber} (PO {$po['po_number']})",
                    $userId
                );
            }

            // Determine whether PO is fully or partially received
            $remStmt = $pdo->prepare("SELECT COUNT(*) FROM purchase_items WHERE purchase_id = ? AND received_qty < qty");
            $remStmt->execute([$purchaseId]);
            $remainingLines = (int)$remStmt->fetchColumn();
            $newStatus = $remainingLines === 0 ? 'received' : 'partial';

            $paidDelta = max(0.0, min($paidNow, $grnTotal));
            $unpaidDelta = max(0.0, $grnTotal - $paidDelta);

            $pdo->prepare("
                UPDATE purchases
                SET status = ?,
                    paid_amount = paid_amount + ?,
                    outstanding_amount = GREATEST(0, total_amount - (paid_amount + ?))
                WHERE id = ?
            ")->execute([$newStatus, $paidDelta, $paidDelta, $purchaseId]);

            // Add unpaid received goods value to supplier outstanding balance
            if ($unpaidDelta > 0) {
                $pdo->prepare("
                    UPDATE suppliers SET outstanding_balance = outstanding_balance + ? WHERE id = ?
                ")->execute([$unpaidDelta, (int)$po['supplier_id']]);
            }

            // Record immediate payment if supplier was paid on delivery
            if ($paidDelta > 0) {
                $pdo->prepare("
                    INSERT INTO supplier_payments (supplier_id, amount, payment_method, payment_date, notes)
                    VALUES (?, ?, 'Cash', NOW(), ?)
                ")->execute([(int)$po['supplier_id'], $paidDelta, "Paid on GRN {$grnNumber}"]);
            }

            $pdo->commit();
            return $grnId;
        } catch (\Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
    }
}
