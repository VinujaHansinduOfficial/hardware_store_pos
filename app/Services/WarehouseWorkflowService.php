<?php
namespace App\Services;

use App\Core\TenantScope;
use PDO;
use RuntimeException;

/**
 * Multi-warehouse storage bins, controlled 4-stage transfer workflow
 * (Request -> Approve -> Dispatch -> Receive/Reconcile), and cycle count reconciliation.
 */
class WarehouseWorkflowService
{
    public static function createLocation(
        PDO $pdo,
        int $warehouseId,
        string $aisle,
        string $rack,
        string $binCode,
        string $label,
        int $tenantId
    ): int {
        TenantScope::assertOwns($pdo, 'warehouses', $warehouseId, $tenantId);
        $aisle   = strtoupper(trim($aisle));
        $rack    = strtoupper(trim($rack));
        $binCode = strtoupper(trim($binCode));
        if ($aisle === '' || $rack === '' || $binCode === '') {
            throw new RuntimeException('Aisle, rack, and bin code are required.');
        }

        $pdo->prepare("
            INSERT INTO warehouse_locations (tenant_id, warehouse_id, aisle, rack, bin_code, label, is_active)
            VALUES (?, ?, ?, ?, ?, ?, 1)
        ")->execute([$tenantId, $warehouseId, $aisle, $rack, $binCode, trim($label) ?: null]);

        return (int)$pdo->lastInsertId();
    }

    /**
     * Stage 1: Request transfer (does NOT move stock yet).
     */
    public static function requestTransfer(
        PDO $pdo,
        int $fromWarehouseId,
        int $toWarehouseId,
        array $items,
        string $notes,
        int $userId,
        int $tenantId
    ): int {
        if ($fromWarehouseId <= 0 || $toWarehouseId <= 0 || $fromWarehouseId === $toWarehouseId) {
            throw new RuntimeException('Source and destination warehouses must be different.');
        }
        TenantScope::assertOwns($pdo, 'warehouses', $fromWarehouseId, $tenantId);
        TenantScope::assertOwns($pdo, 'warehouses', $toWarehouseId, $tenantId);

        $clean = [];
        foreach ($items as $it) {
            $pid = (int)($it['product_id'] ?? 0);
            $qty = (float)($it['qty'] ?? 0);
            if ($pid > 0 && $qty > 0) {
                $clean[] = ['product_id' => $pid, 'qty' => $qty];
            }
        }
        if (empty($clean)) {
            throw new RuntimeException('Add at least one product with a positive quantity.');
        }

        $next = (int)$pdo->query("SELECT COALESCE(MAX(id), 0) + 1 FROM stock_transfers")->fetchColumn();
        $trNum = 'TRF-' . date('Ymd') . '-' . str_pad((string)$next, 4, '0', STR_PAD_LEFT);

        $startedTx = !$pdo->inTransaction();
        if ($startedTx) $pdo->beginTransaction();
        try {
            $pdo->prepare("
                INSERT INTO stock_transfers (tenant_id, transfer_number, from_warehouse_id, to_warehouse_id, status, notes, user_id)
                VALUES (?, ?, ?, ?, 'requested', ?, ?)
            ")->execute([$tenantId, $trNum, $fromWarehouseId, $toWarehouseId, trim($notes) ?: null, $userId]);
            $trId = (int)$pdo->lastInsertId();

            $ins = $pdo->prepare("INSERT INTO stock_transfer_items (transfer_id, product_id, qty) VALUES (?, ?, ?)");
            foreach ($clean as $c) {
                $ins->execute([$trId, $c['product_id'], $c['qty']]);
            }

            NotificationService::emit(
                $pdo,
                'transfer_approval',
                "Stock Transfer {$trNum} Requested",
                count($clean) . ' SKU(s) awaiting transfer approval.',
                '/modules/warehouses/transfers.php',
                $tenantId
            );

            if ($startedTx) $pdo->commit();
            return $trId;
        } catch (\Throwable $e) {
            if ($startedTx && $pdo->inTransaction()) $pdo->rollBack();
            throw $e;
        }
    }

    /**
     * Stage 2: Approve transfer request.
     */
    public static function approveTransfer(PDO $pdo, int $transferId, int $approverId, int $tenantId): void
    {
        $st = $pdo->prepare("SELECT * FROM stock_transfers WHERE id = ? AND tenant_id = ?");
        $st->execute([$transferId, $tenantId]);
        $tr = $st->fetch();
        if (!$tr || $tr['status'] !== 'requested') {
            throw new RuntimeException('Only requested transfers can be approved.');
        }
        $pdo->prepare("UPDATE stock_transfers SET status = 'approved', approved_by = ?, approved_at = NOW() WHERE id = ? AND tenant_id = ?")
            ->execute([$approverId, $transferId, $tenantId]);
        AuditService::log($pdo, 'transfer.approve', 'stock_transfer', $transferId, ['transfer_number' => $tr['transfer_number']], $approverId, $tenantId);
    }

    /**
     * Stage 3: Dispatch transfer — locks and deducts stock strictly from source warehouse.
     */
    public static function dispatchTransfer(PDO $pdo, int $transferId, int $dispatcherId, int $tenantId): void
    {
        $startedTx = !$pdo->inTransaction();
        if ($startedTx) $pdo->beginTransaction();
        try {
            $st = $pdo->prepare("SELECT * FROM stock_transfers WHERE id = ? AND tenant_id = ? FOR UPDATE");
            $st->execute([$transferId, $tenantId]);
            $tr = $st->fetch();
            if (!$tr || $tr['status'] !== 'approved') {
                throw new RuntimeException('Only approved transfers can be dispatched.');
            }

            $itSt = $pdo->prepare("SELECT * FROM stock_transfer_items WHERE transfer_id = ?");
            $itSt->execute([$transferId]);
            $items = $itSt->fetchAll();

            $txStmt = $pdo->prepare("
                INSERT INTO inventory_transactions
                    (tenant_id, product_id, warehouse_id, transaction_type, qty, reference_type, reference_id, notes, user_id, created_at)
                VALUES (?, ?, ?, 'stock_out', ?, 'transfer_dispatch', ?, ?, ?, NOW())
            ");

            foreach ($items as $line) {
                $pid = (int)$line['product_id'];
                $qty = (float)$line['qty'];

                $chk = $pdo->prepare("SELECT COALESCE(stock_qty, 0) FROM warehouse_stock WHERE warehouse_id = ? AND product_id = ? FOR UPDATE");
                $chk->execute([(int)$tr['from_warehouse_id'], $pid]);
                $avail = (float)$chk->fetchColumn();
                if ($avail < $qty - 0.0001) {
                    throw new RuntimeException("Insufficient source warehouse stock for product #{$pid} (Available: {$avail}, Requested: {$qty}).");
                }

                WarehouseService::adjustWarehouseStock($pdo, (int)$tr['from_warehouse_id'], $pid, -$qty);
                $txStmt->execute([$tenantId, $pid, (int)$tr['from_warehouse_id'], $qty, $transferId, "Dispatched {$tr['transfer_number']}", $dispatcherId]);
            }

            $pdo->prepare("UPDATE stock_transfers SET status = 'dispatched', dispatched_by = ?, dispatched_at = NOW() WHERE id = ? AND tenant_id = ?")
                ->execute([$dispatcherId, $transferId, $tenantId]);

            AuditService::log($pdo, 'transfer.dispatch', 'stock_transfer', $transferId, ['transfer_number' => $tr['transfer_number']], $dispatcherId, $tenantId);

            if ($startedTx) $pdo->commit();
        } catch (\Throwable $e) {
            if ($startedTx && $pdo->inTransaction()) $pdo->rollBack();
            throw $e;
        }
    }

    /**
     * Stage 4: Receive & Reconcile transfer at destination warehouse.
     * Credits destination warehouse strictly with received_qty; any transit loss adjusts global products.stock_qty accurately.
     */
    public static function receiveTransfer(PDO $pdo, int $transferId, array $receivedByProductId, int $receiverId, int $tenantId): array
    {
        $startedTx = !$pdo->inTransaction();
        if ($startedTx) $pdo->beginTransaction();
        try {
            $st = $pdo->prepare("SELECT * FROM stock_transfers WHERE id = ? AND tenant_id = ? FOR UPDATE");
            $st->execute([$transferId, $tenantId]);
            $tr = $st->fetch();
            if (!$tr || $tr['status'] !== 'dispatched') {
                throw new RuntimeException('Only dispatched transfers can be received.');
            }

            $itSt = $pdo->prepare("SELECT * FROM stock_transfer_items WHERE transfer_id = ?");
            $itSt->execute([$transferId]);
            $items = $itSt->fetchAll();

            $updItem = $pdo->prepare("UPDATE stock_transfer_items SET received_qty = ? WHERE id = ?");
            $txStmt = $pdo->prepare("
                INSERT INTO inventory_transactions
                    (tenant_id, product_id, warehouse_id, transaction_type, qty, reference_type, reference_id, notes, user_id, created_at)
                VALUES (?, ?, ?, 'stock_in', ?, 'transfer_receive', ?, ?, ?, NOW())
            ");

            $variances = [];
            foreach ($items as $line) {
                $pid = (int)$line['product_id'];
                $sent = (float)$line['qty'];
                $recv = isset($receivedByProductId[$pid]) ? max(0.0, min($sent, (float)$receivedByProductId[$pid])) : $sent;

                $updItem->execute([$recv, (int)$line['id']]);
                if ($recv > 0) {
                    WarehouseService::adjustWarehouseStock($pdo, (int)$tr['to_warehouse_id'], $pid, $recv);
                    $txStmt->execute([$tenantId, $pid, (int)$tr['to_warehouse_id'], $recv, $transferId, "Received {$tr['transfer_number']}", $receiverId]);
                }

                // If goods were lost/damaged in transit (recv < sent), deduct variance from global products.stock_qty cleanly
                $loss = round($sent - $recv, 4);
                if ($loss > 0.0001) {
                    $pdo->prepare("UPDATE products SET stock_qty = GREATEST(0, stock_qty - ?) WHERE id = ? AND tenant_id = ?")
                        ->execute([$loss, $pid, $tenantId]);
                    $pdo->prepare("
                        INSERT INTO inventory_transactions
                            (tenant_id, product_id, warehouse_id, transaction_type, qty, reference_type, reference_id, notes, user_id, created_at)
                        VALUES (?, ?, ?, 'adjustment', ?, 'transfer_loss', ?, ?, ?, NOW())
                    ")->execute([$tenantId, $pid, (int)$tr['to_warehouse_id'], -$loss, $transferId, "Transit variance on {$tr['transfer_number']}", $receiverId]);
                    $variances[$pid] = -$loss;
                }
            }

            $pdo->prepare("UPDATE stock_transfers SET status = 'reconciled', received_by = ?, received_at = NOW() WHERE id = ? AND tenant_id = ?")
                ->execute([$receiverId, $transferId, $tenantId]);

            AuditService::log($pdo, 'transfer.reconcile', 'stock_transfer', $transferId, [
                'transfer_number' => $tr['transfer_number'],
                'variances'       => $variances,
            ], $receiverId, $tenantId);

            if ($startedTx) $pdo->commit();
            return ['status' => 'reconciled', 'variances' => $variances];
        } catch (\Throwable $e) {
            if ($startedTx && $pdo->inTransaction()) $pdo->rollBack();
            throw $e;
        }
    }

    /**
     * Physical Warehouse Cycle Count & Stock Reconciliation.
     */
    public static function createAndReconcileCount(
        PDO $pdo,
        int $warehouseId,
        array $countedByProductId,
        string $notes,
        int $userId,
        int $tenantId
    ): int {
        TenantScope::assertOwns($pdo, 'warehouses', $warehouseId, $tenantId);
        if (empty($countedByProductId)) {
            throw new RuntimeException('Provide at least one product count.');
        }

        $next = (int)$pdo->query("SELECT COALESCE(MAX(id), 0) + 1 FROM stock_counts")->fetchColumn();
        $cntNo = 'CNT-' . date('Ymd') . '-' . str_pad((string)$next, 4, '0', STR_PAD_LEFT);

        $startedTx = !$pdo->inTransaction();
        if ($startedTx) $pdo->beginTransaction();
        try {
            $pdo->prepare("
                INSERT INTO stock_counts (tenant_id, warehouse_id, count_number, status, counted_by, reconciled_by, reconciled_at, notes)
                VALUES (?, ?, ?, 'reconciled', ?, ?, NOW(), ?)
            ")->execute([$tenantId, $warehouseId, $cntNo, $userId, $userId, trim($notes) ?: null]);
            $countId = (int)$pdo->lastInsertId();

            $ins = $pdo->prepare("
                INSERT INTO stock_count_items (count_id, product_id, system_qty, counted_qty, variance_qty)
                VALUES (?, ?, ?, ?, ?)
            ");

            foreach ($countedByProductId as $pid => $countedQty) {
                $pid = (int)$pid;
                $counted = max(0.0, (float)$countedQty);
                $sysStmt = $pdo->prepare("SELECT COALESCE(stock_qty, 0) FROM warehouse_stock WHERE warehouse_id = ? AND product_id = ?");
                $sysStmt->execute([$warehouseId, $pid]);
                $sysQty = (float)$sysStmt->fetchColumn();
                $var = round($counted - $sysQty, 4);

                $ins->execute([$countId, $pid, $sysQty, $counted, $var]);
                if (abs($var) > 0.0001) {
                    InventoryService::recordMovement(
                        $pdo,
                        $pid,
                        'adjustment',
                        $var,
                        'stock_count',
                        $countId,
                        "Cycle Count {$cntNo}" . ($notes ? " ({$notes})" : ''),
                        $userId,
                        $warehouseId,
                        null,
                        $tenantId,
                        true
                    );
                }
            }

            AuditService::log($pdo, 'inventory.cycle_count', 'stock_count', $countId, ['count_number' => $cntNo, 'warehouse_id' => $warehouseId], $userId, $tenantId);

            if ($startedTx) $pdo->commit();
            return $countId;
        } catch (\Throwable $e) {
            if ($startedTx && $pdo->inTransaction()) $pdo->rollBack();
            throw $e;
        }
    }
}
