<?php
namespace App\Services;

use App\Core\Money;
use App\Core\TenantScope;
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
        ?int $userId = null,
        ?int $tenantId = null,
        ?string $supplierInvoiceNo = null,
        ?string $dueDate = null
    ): int {
        if ($supplierId <= 0) {
            throw new RuntimeException('Please select a supplier.');
        }
        if (empty($items)) {
            throw new RuntimeException('Add at least one product to the Purchase Order.');
        }

        $tid = $tenantId ?? TenantScope::id($pdo);
        TenantScope::assertOwns($pdo, 'suppliers', $supplierId, $tid);

        $totalCents = 0;
        $preparedLines = [];
        foreach ($items as $item) {
            $pid  = (int)($item['product_id'] ?? 0);
            $qty  = (float)($item['qty'] ?? 0);
            $cost = (float)($item['unit_cost'] ?? 0);
            if ($pid <= 0 || $qty <= 0 || $cost < 0) {
                throw new RuntimeException('Invalid product, quantity, or unit cost in purchase items.');
            }
            $costCents = Money::toCents($cost);
            $lineCents = Money::mulQty($costCents, $qty);
            $totalCents += $lineCents;
            $preparedLines[] = [
                'product_id' => $pid,
                'qty'        => $qty,
                'cost_cents' => $costCents,
                'line_cents' => $lineCents,
            ];
        }

        $startedTx = !$pdo->inTransaction();
        if ($startedTx) {
            $pdo->beginTransaction();
        }
        try {
            $totalDec = Money::formatDecimal($totalCents);
            $stmt = $pdo->prepare("
                INSERT INTO purchases
                    (tenant_id, supplier_id, user_id, po_number, supplier_invoice_no, purchase_date, due_date, total_amount, paid_amount, outstanding_amount, status, notes)
                VALUES (?, ?, ?, ?, ?, NOW(), ?, ?, 0.00, ?, 'pending', ?)
            ");
            $stmt->execute([
                $tid,
                $supplierId,
                $userId,
                $poNumber,
                $supplierInvoiceNo ?: null,
                $dueDate ?: null,
                $totalDec,
                $totalDec,
                $notes ?: null,
            ]);
            $poId = (int)$pdo->lastInsertId();

            $itemStmt = $pdo->prepare("
                INSERT INTO purchase_items (purchase_id, product_id, qty, received_qty, unit_cost, line_total)
                VALUES (?, ?, ?, 0, ?, ?)
            ");
            foreach ($preparedLines as $line) {
                $itemStmt->execute([
                    $poId,
                    $line['product_id'],
                    $line['qty'],
                    Money::formatDecimal($line['cost_cents']),
                    Money::formatDecimal($line['line_cents']),
                ]);
            }

            if ($startedTx) {
                $pdo->commit();
            }
            return $poId;
        } catch (\Throwable $e) {
            if ($startedTx && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    /**
     * Receives goods against an existing Purchase Order (supports partial & full GRNs + supplier invoice number).
     * Updates product stock, logs inventory_transactions, updates PO status, and credits supplier outstanding balance.
     */
    public static function receiveGrn(
        PDO $pdo,
        int $purchaseId,
        array $receivedRows,
        float $paidNow = 0.0,
        string $notes = '',
        ?int $userId = null,
        ?string $supplierInvoiceNo = null,
        ?string $supplierInvoiceDate = null,
        ?int $tenantId = null
    ): int {
        $tid = $tenantId ?? TenantScope::id($pdo);
        $poStmt = $pdo->prepare("SELECT * FROM purchases WHERE id = ? AND tenant_id = ?");
        $poStmt->execute([$purchaseId, $tid]);
        $po = $poStmt->fetch();
        if (!$po) {
            throw new RuntimeException('Purchase Order not found.');
        }

        $validLines = [];
        $grnTotalCents = 0;

        foreach ($receivedRows as $row) {
            $qty = (float)($row['qty_received'] ?? 0);
            if ($qty <= 0) {
                continue;
            }
            $costCents = Money::toCents((float)($row['unit_cost'] ?? 0));
            $lineCents = Money::mulQty($costCents, $qty);
            $grnTotalCents += $lineCents;
            $validLines[] = [
                'purchase_item_id' => (int)$row['purchase_item_id'],
                'product_id'       => (int)$row['product_id'],
                'qty_received'     => $qty,
                'cost_cents'       => $costCents,
                'line_cents'       => $lineCents,
            ];
        }

        if (empty($validLines)) {
            throw new RuntimeException('Enter at least one received quantity greater than 0.');
        }

        $invNo = trim((string)($supplierInvoiceNo ?? ''));
        $invDate = ($supplierInvoiceDate && preg_match('/^\d{4}-\d{2}-\d{2}$/', $supplierInvoiceDate))
            ? $supplierInvoiceDate
            : date('Y-m-d');

        $startedTx = !$pdo->inTransaction();
        if ($startedTx) {
            $pdo->beginTransaction();
        }
        try {
            $grnNumber = self::generateGrnNumber($pdo);
            $pdo->prepare("
                INSERT INTO grns (tenant_id, purchase_id, grn_number, supplier_invoice_no, supplier_invoice_date, received_by, received_date, total_received_value, notes)
                VALUES (?, ?, ?, ?, ?, ?, NOW(), ?, ?)
            ")->execute([
                $tid,
                $purchaseId,
                $grnNumber,
                $invNo !== '' ? $invNo : null,
                $invDate,
                $userId,
                Money::formatDecimal($grnTotalCents),
                $notes ?: null,
            ]);
            $grnId = (int)$pdo->lastInsertId();

            $grnItemStmt = $pdo->prepare("
                INSERT INTO grn_items (grn_id, purchase_item_id, product_id, qty_received, unit_cost, line_total)
                VALUES (?, ?, ?, ?, ?, ?)
            ");
            $updPoItem = $pdo->prepare("
                UPDATE purchase_items SET received_qty = received_qty + ?, unit_cost = ? WHERE id = ?
            ");
            $updCost = $pdo->prepare("UPDATE products SET cost_price = ? WHERE id = ? AND tenant_id = ?");

            foreach ($validLines as $line) {
                $costDec = Money::formatDecimal($line['cost_cents']);
                $grnItemStmt->execute([
                    $grnId,
                    $line['purchase_item_id'],
                    $line['product_id'],
                    $line['qty_received'],
                    $costDec,
                    Money::formatDecimal($line['line_cents']),
                ]);
                $updPoItem->execute([$line['qty_received'], $costDec, $line['purchase_item_id']]);
                if ($line['cost_cents'] > 0) {
                    $updCost->execute([$costDec, $line['product_id'], $tid]);
                }

                InventoryService::recordMovement(
                    $pdo,
                    $line['product_id'],
                    'stock_in',
                    $line['qty_received'],
                    'grn',
                    $grnId,
                    "GRN {$grnNumber}" . ($invNo !== '' ? " [Inv {$invNo}]" : '') . " (PO {$po['po_number']})",
                    $userId,
                    null,
                    null,
                    $tid
                );
            }

            // Determine whether PO is fully or partially received
            $remStmt = $pdo->prepare("SELECT COUNT(*) FROM purchase_items WHERE purchase_id = ? AND received_qty < qty");
            $remStmt->execute([$purchaseId]);
            $remainingLines = (int)$remStmt->fetchColumn();
            $newStatus = $remainingLines === 0 ? 'received' : 'partial';

            $paidCents   = max(0, min(Money::toCents($paidNow), $grnTotalCents));
            $unpaidCents = max(0, $grnTotalCents - $paidCents);
            $paidDec     = Money::formatDecimal($paidCents);
            $unpaidDec   = Money::formatDecimal($unpaidCents);

            $pdo->prepare("
                UPDATE purchases
                SET status = ?,
                    supplier_invoice_no = COALESCE(NULLIF(?, ''), supplier_invoice_no),
                    paid_amount = paid_amount + ?,
                    outstanding_amount = GREATEST(0, total_amount - (paid_amount + ?))
                WHERE id = ? AND tenant_id = ?
            ")->execute([$newStatus, $invNo, $paidDec, $paidDec, $purchaseId, $tid]);

            // Add unpaid received goods value to supplier outstanding balance
            if ($unpaidCents > 0) {
                $pdo->prepare("
                    UPDATE suppliers SET outstanding_balance = outstanding_balance + ? WHERE id = ? AND tenant_id = ?
                ")->execute([$unpaidDec, (int)$po['supplier_id'], $tid]);
            }

            // Record immediate payment if supplier was paid on delivery
            if ($paidCents > 0) {
                $pdo->prepare("
                    INSERT INTO supplier_payments (tenant_id, supplier_id, amount, payment_method, payment_date, notes)
                    VALUES (?, ?, ?, 'Cash', NOW(), ?)
                ")->execute([
                    $tid,
                    (int)$po['supplier_id'],
                    $paidDec,
                    "Paid on GRN {$grnNumber}" . ($invNo !== '' ? " (Supplier Inv: {$invNo})" : ''),
                ]);
            }

            AuditService::log($pdo, 'purchase.grn', 'grn', $grnId, [
                'purchase_id'         => $purchaseId,
                'grn_number'          => $grnNumber,
                'supplier_invoice_no' => $invNo ?: null,
                'received_value'      => Money::fromCents($grnTotalCents),
                'paid_now'            => Money::fromCents($paidCents),
            ], $userId, $tid);

            if ($startedTx) {
                $pdo->commit();
            }
            return $grnId;
        } catch (\Throwable $e) {
            if ($startedTx && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    /**
     * Returns defective/excess received goods back to the supplier, deducts inventory,
     * records purchase_returns, and credits down the supplier's outstanding balance.
     */
    public static function processPurchaseReturn(
        PDO $pdo,
        int $purchaseId,
        int $productId,
        float $qty,
        string $reason,
        ?int $userId = null,
        ?int $tenantId = null
    ): float {
        if ($qty <= 0) {
            throw new RuntimeException('Return quantity must be greater than zero.');
        }

        $tid = $tenantId ?? TenantScope::id($pdo);

        $startedTx = !$pdo->inTransaction();
        if ($startedTx) {
            $pdo->beginTransaction();
        }
        try {
            $poStmt = $pdo->prepare("SELECT * FROM purchases WHERE id = ? AND tenant_id = ? FOR UPDATE");
            $poStmt->execute([$purchaseId, $tid]);
            $po = $poStmt->fetch();
            if (!$po) {
                throw new RuntimeException("Purchase Order #{$purchaseId} not found.");
            }

            $piStmt = $pdo->prepare("SELECT * FROM purchase_items WHERE purchase_id = ? AND product_id = ? LIMIT 1");
            $piStmt->execute([$purchaseId, $productId]);
            $pi = $piStmt->fetch();
            if (!$pi) {
                throw new RuntimeException("Product #{$productId} was not part of Purchase Order {$po['po_number']}.");
            }

            $retStmt = $pdo->prepare("SELECT COALESCE(SUM(qty), 0) FROM purchase_returns WHERE tenant_id = ? AND purchase_id = ? AND product_id = ?");
            $retStmt->execute([$tid, $purchaseId, $productId]);
            $alreadyReturned = (float)$retStmt->fetchColumn();
            $maxReturnable = max(0.0, (float)$pi['received_qty'] - $alreadyReturned);

            if ($qty > $maxReturnable + 0.0001) {
                throw new RuntimeException("Return qty exceeds received returnable qty ({$maxReturnable}).");
            }

            $unitCostCents = Money::toCents((float)$pi['unit_cost']);
            $refundCents   = Money::mulQty($unitCostCents, $qty);
            $refundDec     = Money::formatDecimal($refundCents);

            $pdo->prepare("
                INSERT INTO purchase_returns
                    (tenant_id, purchase_id, supplier_id, product_id, qty, unit_cost, refund_amount, reason, user_id, return_date)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())
            ")->execute([
                $tid,
                $purchaseId,
                (int)$po['supplier_id'],
                $productId,
                $qty,
                Money::formatDecimal($unitCostCents),
                $refundDec,
                trim($reason) ?: 'Returned to supplier',
                $userId,
            ]);
            $prId = (int)$pdo->lastInsertId();

            InventoryService::recordMovement(
                $pdo,
                $productId,
                'stock_out',
                $qty,
                'purchase_return',
                $prId,
                "Purchase Return on {$po['po_number']}" . ($reason ? " ({$reason})" : ''),
                $userId,
                null,
                null,
                $tid
            );

            $pdo->prepare("UPDATE purchases SET outstanding_amount = GREATEST(0, outstanding_amount - ?) WHERE id = ? AND tenant_id = ?")
                ->execute([$refundDec, $purchaseId, $tid]);
            $pdo->prepare("UPDATE suppliers SET outstanding_balance = GREATEST(0, outstanding_balance - ?) WHERE id = ? AND tenant_id = ?")
                ->execute([$refundDec, (int)$po['supplier_id'], $tid]);

            AuditService::log($pdo, 'purchase.return', 'purchase_return', $prId, [
                'purchase_id'   => $purchaseId,
                'product_id'    => $productId,
                'qty'           => $qty,
                'refund_amount' => Money::fromCents($refundCents),
                'reason'        => $reason,
            ], $userId, $tid);

            if ($startedTx) {
                $pdo->commit();
            }
            return Money::fromCents($refundCents);
        } catch (\Throwable $e) {
            if ($startedTx && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }
}
