<?php
namespace App\Services;

use App\Core\Money;
use PDO;
use RuntimeException;

/**
 * End-to-end Procurement workflow:
 * Purchase Requisition -> Approval -> Supplier Catalog Quote -> PO -> Value-Threshold PO Approval -> GRN.
 */
class ProcurementService
{
    public static function getPoApprovalThreshold(PDO $pdo, int $tenantId): float
    {
        try {
            $st = $pdo->prepare("SELECT setting_value FROM store_settings WHERE tenant_id = ? AND setting_key = 'po_approval_threshold' LIMIT 1");
            $st->execute([$tenantId]);
            $v = $st->fetchColumn();
            if ($v !== false) {
                return max(0.0, (float)$v);
            }
        } catch (\Throwable $e) {}
        return 100000.0;
    }

    public static function createRequisition(
        PDO $pdo,
        array $items,
        string $department,
        string $notes,
        int $userId,
        int $tenantId
    ): int {
        $clean = [];
        $estTotalCents = 0;
        foreach ($items as $it) {
            $pid  = (int)($it['product_id'] ?? 0);
            $qty  = (float)($it['qty'] ?? 0);
            $cost = max(0.0, (float)($it['estimated_unit_cost'] ?? 0));
            $sup  = !empty($it['preferred_supplier_id']) ? (int)$it['preferred_supplier_id'] : null;
            if ($pid <= 0 || $qty <= 0) continue;
            $cCents = Money::toCents($cost);
            $estTotalCents += Money::mulQty($cCents, $qty);
            $clean[] = ['product_id' => $pid, 'qty' => $qty, 'cost_cents' => $cCents, 'supplier_id' => $sup];
        }
        if (empty($clean)) {
            throw new RuntimeException('Add at least one valid item to the purchase requisition.');
        }

        $next = (int)$pdo->query("SELECT COALESCE(MAX(id), 0) + 1 FROM purchase_requisitions")->fetchColumn();
        $reqNo = 'PR-' . date('Ymd') . '-' . str_pad((string)$next, 4, '0', STR_PAD_LEFT);

        $startedTx = !$pdo->inTransaction();
        if ($startedTx) $pdo->beginTransaction();
        try {
            $pdo->prepare("
                INSERT INTO purchase_requisitions (tenant_id, req_number, requested_by, department, status, estimated_total, notes)
                VALUES (?, ?, ?, ?, 'pending_approval', ?, ?)
            ")->execute([$tenantId, $reqNo, $userId ?: null, trim($department) ?: 'General', Money::formatDecimal($estTotalCents), trim($notes) ?: null]);
            $reqId = (int)$pdo->lastInsertId();

            $ins = $pdo->prepare("
                INSERT INTO purchase_requisition_items (requisition_id, product_id, qty, estimated_unit_cost, preferred_supplier_id)
                VALUES (?, ?, ?, ?, ?)
            ");
            foreach ($clean as $c) {
                $ins->execute([$reqId, $c['product_id'], $c['qty'], Money::formatDecimal($c['cost_cents']), $c['supplier_id']]);
            }

            NotificationService::emit(
                $pdo,
                'po_approval',
                "Requisition {$reqNo} Pending Approval",
                'Estimated value: ' . Money::formatDecimal($estTotalCents),
                '/modules/purchases/requisitions.php',
                $tenantId
            );

            if ($startedTx) $pdo->commit();
            return $reqId;
        } catch (\Throwable $e) {
            if ($startedTx && $pdo->inTransaction()) $pdo->rollBack();
            throw $e;
        }
    }

    public static function approveRequisition(PDO $pdo, int $reqId, bool $approve, int $approverId, int $tenantId): void
    {
        $st = $pdo->prepare("SELECT * FROM purchase_requisitions WHERE id = ? AND tenant_id = ?");
        $st->execute([$reqId, $tenantId]);
        $req = $st->fetch();
        if (!$req) {
            throw new RuntimeException("Purchase requisition #{$reqId} not found.");
        }
        if ($req['status'] !== 'pending_approval' && $req['status'] !== 'draft') {
            throw new RuntimeException("Requisition is already {$req['status']}.");
        }
        $newStatus = $approve ? 'approved' : 'rejected';
        $pdo->prepare("UPDATE purchase_requisitions SET status = ?, approved_by = ?, approved_at = NOW() WHERE id = ? AND tenant_id = ?")
            ->execute([$newStatus, $approverId, $reqId, $tenantId]);

        AuditService::log($pdo, 'requisition.' . $newStatus, 'purchase_requisition', $reqId, ['req_number' => $req['req_number']], $approverId, $tenantId);
    }

    public static function convertRequisitionToPo(PDO $pdo, int $reqId, int $supplierId, int $userId, int $tenantId): int
    {
        $st = $pdo->prepare("SELECT * FROM purchase_requisitions WHERE id = ? AND tenant_id = ?");
        $st->execute([$reqId, $tenantId]);
        $req = $st->fetch();
        if (!$req) {
            throw new RuntimeException("Requisition #{$reqId} not found.");
        }
        if ($req['status'] !== 'approved') {
            throw new RuntimeException('Requisition must be approved before converting to a Purchase Order.');
        }

        $itSt = $pdo->prepare("SELECT * FROM purchase_requisition_items WHERE requisition_id = ?");
        $itSt->execute([$reqId]);
        $reqItems = $itSt->fetchAll();

        $poItems = [];
        $totalEst = 0.0;
        foreach ($reqItems as $ri) {
            $poItems[] = [
                'product_id' => (int)$ri['product_id'],
                'qty'        => (float)$ri['qty'],
                'unit_cost'  => (float)$ri['estimated_unit_cost'],
            ];
            $totalEst += (float)$ri['qty'] * (float)$ri['estimated_unit_cost'];
        }

        $startedTx = !$pdo->inTransaction();
        if ($startedTx) $pdo->beginTransaction();
        try {
            $poNumber = PurchaseService::generatePoNumber($pdo);
            $poId = PurchaseService::createPurchaseOrder($pdo, $supplierId, $poNumber, $poItems, 'From ' . $req['req_number'], $userId, $tenantId);

            // Enforce value-based PO approval threshold
            $threshold = self::getPoApprovalThreshold($pdo, $tenantId);
            $needsApproval = ($threshold > 0 && $totalEst >= $threshold);
            $pdo->prepare("UPDATE purchases SET approval_status = ? WHERE id = ? AND tenant_id = ?")
                ->execute([$needsApproval ? 'pending' : 'not_required', $poId, $tenantId]);

            $pdo->prepare("UPDATE purchase_requisitions SET status = 'converted', converted_po_id = ? WHERE id = ? AND tenant_id = ?")
                ->execute([$poId, $reqId, $tenantId]);

            if ($needsApproval) {
                NotificationService::emit(
                    $pdo,
                    'po_approval',
                    "PO {$poNumber} Requires Value Approval",
                    "Order value exceeds threshold (" . number_format($threshold, 2) . ").",
                    '/modules/purchases/requisitions.php',
                    $tenantId
                );
            }

            AuditService::log($pdo, 'requisition.convert_po', 'purchase_requisition', $reqId, [
                'po_id' => $poId,
                'needs_po_approval' => $needsApproval,
            ], $userId, $tenantId);

            if ($startedTx) $pdo->commit();
            return $poId;
        } catch (\Throwable $e) {
            if ($startedTx && $pdo->inTransaction()) $pdo->rollBack();
            throw $e;
        }
    }

    public static function approvePurchaseOrder(PDO $pdo, int $poId, bool $approve, int $approverId, int $tenantId): void
    {
        $st = $pdo->prepare("SELECT id, po_number, approval_status FROM purchases WHERE id = ? AND tenant_id = ?");
        $st->execute([$poId, $tenantId]);
        $po = $st->fetch();
        if (!$po) {
            throw new RuntimeException("Purchase Order #{$poId} not found.");
        }
        $newSt = $approve ? 'approved' : 'rejected';
        $pdo->prepare("UPDATE purchases SET approval_status = ?, approved_by = ?, approved_at = NOW() WHERE id = ? AND tenant_id = ?")
            ->execute([$newSt, $approverId, $poId, $tenantId]);

        AuditService::log($pdo, 'purchase.' . $newSt, 'purchase', $poId, ['po_number' => $po['po_number']], $approverId, $tenantId);
    }

    public static function saveSupplierQuote(
        PDO $pdo,
        int $supplierId,
        int $productId,
        float $quotedPrice,
        float $minOrderQty,
        int $leadTimeDays,
        ?string $validUntil,
        int $tenantId
    ): void {
        if ($supplierId <= 0 || $productId <= 0 || $quotedPrice <= 0) {
            throw new RuntimeException('Supplier, product, and positive quoted price are required.');
        }
        $pdo->prepare("
            INSERT INTO supplier_catalog_prices (tenant_id, supplier_id, product_id, quoted_price, min_order_qty, lead_time_days, valid_until)
            VALUES (?, ?, ?, ?, ?, ?, ?)
            ON DUPLICATE KEY UPDATE
                quoted_price = VALUES(quoted_price),
                min_order_qty = VALUES(min_order_qty),
                lead_time_days = VALUES(lead_time_days),
                valid_until = VALUES(valid_until)
        ")->execute([
            $tenantId,
            $supplierId,
            $productId,
            Money::formatDecimal(Money::toCents($quotedPrice)),
            max(1.0, $minOrderQty),
            max(0, $leadTimeDays),
            ($validUntil && preg_match('/^\d{4}-\d{2}-\d{2}$/', $validUntil)) ? $validUntil : null,
        ]);
    }
}
