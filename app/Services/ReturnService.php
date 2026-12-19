<?php
namespace App\Services;

use App\Core\Auth;
use App\Core\Money;
use App\Core\TenantScope;
use PDO;
use RuntimeException;

class ReturnService
{
    public static function getSaleWithReturnables(PDO $pdo, int $saleId, ?int $tenantId = null): ?array
    {
        $tid = $tenantId ?? TenantScope::id($pdo);
        $stmt = $pdo->prepare("
            SELECT s.*, c.name AS customer_name, c.phone AS customer_phone
            FROM sales s
            LEFT JOIN customers c ON c.id = s.customer_id
            WHERE s.id = ? AND s.tenant_id = ?
        ");
        $stmt->execute([$saleId, $tid]);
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
        ?int $userId = null,
        ?int $tenantId = null,
        ?string $managerPin = null,
        bool $requirePin = false
    ): float {
        $tid = $tenantId ?? TenantScope::id($pdo);
        $approver = null;
        if ($requirePin) {
            $approver = $managerPin ? Auth::verifyManagerPin($pdo, $managerPin, $tid) : null;
            if (!$approver) {
                throw new RuntimeException('Manager PIN is required to authorize this refund.');
            }
        }

        $sale = self::getSaleWithReturnables($pdo, $saleId, $tid);
        if (!$sale) {
            throw new RuntimeException("Sale #{$saleId} not found.");
        }
        if ($sale['status'] === 'voided') {
            throw new RuntimeException("Sale #{$saleId} has already been voided.");
        }

        $itemsByProduct = [];
        foreach ($sale['items'] as $item) {
            $itemsByProduct[(int)$item['product_id']] = $item;
        }

        $toProcess = [];
        $totalRefundCents = 0;

        foreach ($returnLines as $pid => $qty) {
            $pid = (int)$pid;
            $qty = (float)$qty;
            if ($qty <= 0) {
                continue;
            }

            if (!isset($itemsByProduct[$pid])) {
                throw new RuntimeException("Product #{$pid} was not part of Sale #{$saleId}.");
            }
            $orig = $itemsByProduct[$pid];
            $maxReturnable = max(0.0, (float)$orig['qty'] - (float)$orig['already_returned']);
            if ($qty > $maxReturnable + 0.0001) {
                throw new RuntimeException("Return qty for {$orig['product_name']} exceeds returnable quantity ({$maxReturnable}).");
            }

            $origLineCents = Money::toCents((float)$orig['line_total']);
            $origQty = (float)$orig['qty'];
            $refundCents = $origQty > 0
                ? (int)round($origLineCents * ($qty / $origQty), 0, PHP_ROUND_HALF_UP)
                : Money::mulQty(Money::toCents((float)$orig['unit_price']), $qty);

            $baseRatio = ($origQty > 0 && !empty($orig['base_qty']))
                ? ((float)$orig['base_qty'] / $origQty)
                : 1.0;

            $toProcess[] = [
                'product_id'   => $pid,
                'variant_id'   => !empty($orig['variant_id']) ? (int)$orig['variant_id'] : null,
                'qty'          => $qty,
                'base_qty'     => round($qty * $baseRatio, 4),
                'refund_cents' => $refundCents,
            ];
            $totalRefundCents += $refundCents;
        }

        if (empty($toProcess)) {
            throw new RuntimeException('Select at least one item quantity to return.');
        }

        $startedTx = !$pdo->inTransaction();
        if ($startedTx) {
            $pdo->beginTransaction();
        }

        try {
            $ins = $pdo->prepare("
                INSERT INTO returns (tenant_id, sale_id, product_id, qty, refund_amount, return_date, reason, restocked, user_id)
                VALUES (?, ?, ?, ?, ?, NOW(), ?, ?, ?)
            ");

            foreach ($toProcess as $line) {
                $ins->execute([
                    $tid,
                    $saleId,
                    $line['product_id'],
                    $line['qty'],
                    Money::formatDecimal($line['refund_cents']),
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
                        $userId,
                        !empty($sale['warehouse_id']) ? (int)$sale['warehouse_id'] : null,
                        $line['variant_id'],
                        $tid
                    );
                }
            }

            // Prepared statements (no SQL integer interpolation)
            $soldStmt = $pdo->prepare("SELECT COALESCE(SUM(qty), 0) FROM sale_items WHERE sale_id = ?");
            $soldStmt->execute([$saleId]);
            $totalSold = (float)$soldStmt->fetchColumn();

            $retStmt = $pdo->prepare("SELECT COALESCE(SUM(qty), 0) FROM returns WHERE sale_id = ?");
            $retStmt->execute([$saleId]);
            $totalRet = (float)$retStmt->fetchColumn();

            $newStatus = ($totalRet >= $totalSold - 0.0001) ? 'refunded' : 'partially_refunded';

            $pdo->prepare("UPDATE sales SET status = ? WHERE id = ? AND tenant_id = ?")
                ->execute([$newStatus, $saleId, $tid]);

            if (!empty($sale['customer_id']) && ($sale['status'] === 'outstanding' || $sale['payment_method'] === 'Outstanding')) {
                $pdo->prepare("
                    UPDATE customers
                    SET outstanding_balance = GREATEST(0, outstanding_balance - ?)
                    WHERE id = ? AND tenant_id = ?
                ")->execute([Money::formatDecimal($totalRefundCents), (int)$sale['customer_id'], $tid]);
            }

            AuditService::log($pdo, 'sale.refund', 'sale', $saleId, [
                'refund_amount' => Money::fromCents($totalRefundCents),
                'restocked'     => $restock,
                'reason'        => $reason,
                'approved_by'   => $approver['username'] ?? null,
            ], $userId, $tid);

            if ($startedTx) {
                $pdo->commit();
            }
            return Money::fromCents($totalRefundCents);
        } catch (\Throwable $e) {
            if ($startedTx && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }
}
