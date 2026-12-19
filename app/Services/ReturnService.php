<?php
namespace App\Services;

use PDO;
use RuntimeException;

class ReturnService
{
    public static function getSaleWithReturnables(PDO $pdo, int $saleId): ?array
    {
        $stmt = $pdo->prepare("
            SELECT s.*, c.name AS customer_name, c.phone AS customer_phone
            FROM sales s
            LEFT JOIN customers c ON c.id = s.customer_id
            WHERE s.id = ?
        ");
        $stmt->execute([$saleId]);
        $sale = $stmt->fetch();
        if (!$sale) {
            return null;
        }

        $itemsStmt = $pdo->prepare("
            SELECT si.*, p.name AS product_name, p.sku,
                   COALESCE((
                       SELECT SUM(r.qty)
                       FROM returns r
                       WHERE r.sale_id = si.sale_id AND r.product_id = si.product_id
                   ), 0) AS already_returned
            FROM sale_items si
            JOIN products p ON p.id = si.product_id
            WHERE si.sale_id = ?
            ORDER BY si.id ASC
        ");
        $itemsStmt->execute([$saleId]);
        $sale['items'] = $itemsStmt->fetchAll();

        return $sale;
    }

    public static function processReturn(
        PDO $pdo,
        int $saleId,
        array $returnLines,
        string $reason,
        bool $restock = true,
        ?int $userId = null
    ): float {
        $sale = self::getSaleWithReturnables($pdo, $saleId);
        if (!$sale) {
            throw new RuntimeException("Sale #{$saleId} not found.");
        }

        $itemsByProduct = [];
        foreach ($sale['items'] as $item) {
            $itemsByProduct[(int)$item['product_id']] = $item;
        }

        $toProcess = [];
        $totalRefund = 0.0;

        foreach ($returnLines as $pid => $qty) {
            $pid = (int)$pid;
            $qty = (float)$qty;
            if ($qty <= 0) continue;

            if (!isset($itemsByProduct[$pid])) {
                throw new RuntimeException("Product #{$pid} was not part of Sale #{$saleId}.");
            }
            $orig = $itemsByProduct[$pid];
            $maxReturnable = max(0.0, (float)$orig['qty'] - (float)$orig['already_returned']);
            if ($qty > $maxReturnable + 0.0001) {
                throw new RuntimeException("Return qty for {$orig['product_name']} exceeds returnable quantity ({$maxReturnable}).");
            }

            // Proportional line refund (accounts for item discount)
            $effectiveUnitPrice = ((float)$orig['qty'] > 0)
                ? ((float)$orig['line_total'] / (float)$orig['qty'])
                : (float)$orig['unit_price'];
            $refundAmount = round($effectiveUnitPrice * $qty, 2);

            // Base qty conversion ratio for restocking
            $baseRatio = ((float)$orig['qty'] > 0 && !empty($orig['base_qty']))
                ? ((float)$orig['base_qty'] / (float)$orig['qty'])
                : 1.0;

            $toProcess[] = [
                'product_id'    => $pid,
                'qty'           => $qty,
                'base_qty'      => $qty * $baseRatio,
                'refund_amount' => $refundAmount,
            ];
            $totalRefund += $refundAmount;
        }

        if (empty($toProcess)) {
            throw new RuntimeException('Select at least one item quantity to return.');
        }

        $pdo->beginTransaction();
        try {
            $ins = $pdo->prepare("
                INSERT INTO returns (sale_id, product_id, qty, refund_amount, return_date, reason, restocked, user_id)
                VALUES (?, ?, ?, ?, NOW(), ?, ?, ?)
            ");

            foreach ($toProcess as $line) {
                $ins->execute([
                    $saleId,
                    $line['product_id'],
                    $line['qty'],
                    $line['refund_amount'],
                    $reason ?: 'Customer return',
                    $restock ? 1 : 0,
                    $userId,
                ]);
                $returnId = (int)$pdo->lastInsertId();

                if ($restock) {
                    InventoryService::recordMovement(
                        $pdo,
                        $line['product_id'],
                        'stock_in',
                        $line['base_qty'],
                        'return',
                        $returnId,
                        "Return from Sale #" . str_pad((string)$saleId, 5, '0', STR_PAD_LEFT) . ($reason ? " ({$reason})" : ''),
                        $userId
                    );
                }
            }

            // Check if all items on the sale are now returned
            $totalSold = (float)$pdo->query("SELECT COALESCE(SUM(qty), 0) FROM sale_items WHERE sale_id = {$saleId}")->fetchColumn();
            $totalRet  = (float)$pdo->query("SELECT COALESCE(SUM(qty), 0) FROM returns WHERE sale_id = {$saleId}")->fetchColumn();
            $newStatus = ($totalRet >= $totalSold - 0.0001) ? 'refunded' : 'partially_refunded';

            $pdo->prepare("UPDATE sales SET status = ? WHERE id = ?")->execute([$newStatus, $saleId]);

            // Reduce customer outstanding balance if original sale was credit/outstanding
            if (!empty($sale['customer_id']) && ($sale['status'] === 'outstanding' || $sale['payment_method'] === 'Outstanding')) {
                $pdo->prepare("
                    UPDATE customers SET outstanding_balance = GREATEST(0, outstanding_balance - ?) WHERE id = ?
                ")->execute([$totalRefund, (int)$sale['customer_id']]);
            }

            $pdo->commit();
            return $totalRefund;
        } catch (\Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
    }
}
