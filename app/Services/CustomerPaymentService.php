<?php
namespace App\Services;

use App\Core\Money;
use App\Core\TenantScope;
use PDO;
use RuntimeException;

/**
 * Customer credit payment settlement with FIFO or explicit invoice allocation.
 */
class CustomerPaymentService
{
    /**
     * Records a customer payment, allocates it against unpaid invoices (explicitly or FIFO),
     * updates each invoice's paid_amount/balance_due/status, and reduces customer outstanding_balance.
     *
     * @param array<int,float> $explicitAllocations Optional map of [sale_id => amount]
     */
    public static function recordPayment(
        PDO $pdo,
        int $customerId,
        float $amount,
        string $paymentMethod,
        string $notes,
        array $explicitAllocations,
        ?int $userId,
        int $tenantId
    ): array {
        $amountCents = Money::toCents($amount);
        if ($customerId <= 0 || $amountCents <= 0) {
            throw new RuntimeException('Select a customer and enter a payment amount greater than zero.');
        }

        $startedTx = !$pdo->inTransaction();
        if ($startedTx) {
            $pdo->beginTransaction();
        }
        try {
            $cStmt = $pdo->prepare("SELECT id, name, outstanding_balance FROM customers WHERE id = ? AND tenant_id = ? FOR UPDATE");
            $cStmt->execute([$customerId, $tenantId]);
            $cust = $cStmt->fetch();
            if (!$cust) {
                throw new RuntimeException("Customer #{$customerId} not found.");
            }

            $pdo->prepare("
                INSERT INTO customer_payments (tenant_id, customer_id, amount, payment_method, payment_date, notes)
                VALUES (?, ?, ?, ?, NOW(), ?)
            ")->execute([
                $tenantId,
                $customerId,
                Money::formatDecimal($amountCents),
                trim($paymentMethod) ?: 'Cash',
                trim($notes) ?: null,
            ]);
            $paymentId = (int)$pdo->lastInsertId();

            // Fetch customer's unpaid invoices ordered oldest first (FIFO)
            $invStmt = $pdo->prepare("
                SELECT id, net_amount, paid_amount, balance_due, status
                FROM sales
                WHERE tenant_id = ? AND customer_id = ? AND status = 'outstanding' AND balance_due > 0
                ORDER BY sale_date ASC, id ASC
                FOR UPDATE
            ");
            $invStmt->execute([$tenantId, $customerId]);
            $openInvoices = $invStmt->fetchAll();

            $remainingCents = $amountCents;
            $allocatedCount = 0;
            $allocIns = $pdo->prepare("
                INSERT INTO customer_payment_allocations (tenant_id, payment_id, sale_id, allocated_amount, created_at)
                VALUES (?, ?, ?, ?, NOW())
            ");
            $updSale = $pdo->prepare("
                UPDATE sales
                SET paid_amount = paid_amount + ?,
                    balance_due = GREATEST(0, balance_due - ?),
                    status = CASE WHEN balance_due - ? <= 0.009 THEN 'completed' ELSE 'outstanding' END
                WHERE id = ? AND tenant_id = ?
            ");

            // 1. Apply explicit allocations first if supplied
            $byId = [];
            foreach ($openInvoices as $inv) {
                $byId[(int)$inv['id']] = $inv;
            }

            $usedExplicit = [];
            foreach ($explicitAllocations as $sid => $reqAmt) {
                $sid = (int)$sid;
                $reqCents = min($remainingCents, Money::toCents((float)$reqAmt));
                if ($reqCents <= 0 || !isset($byId[$sid])) {
                    continue;
                }
                $dueCents = Money::toCents((float)$byId[$sid]['balance_due']);
                $applyCents = min($reqCents, $dueCents);
                if ($applyCents <= 0) {
                    continue;
                }
                $applyDec = Money::formatDecimal($applyCents);
                $allocIns->execute([$tenantId, $paymentId, $sid, $applyDec]);
                $updSale->execute([$applyDec, $applyDec, $applyDec, $sid, $tenantId]);
                $remainingCents -= $applyCents;
                $usedExplicit[$sid] = true;
                $allocatedCount++;
            }

            // 2. Auto-allocate any remaining payment FIFO across open invoices
            foreach ($openInvoices as $inv) {
                if ($remainingCents <= 0) {
                    break;
                }
                $sid = (int)$inv['id'];
                if (isset($usedExplicit[$sid])) {
                    continue;
                }
                $dueCents = Money::toCents((float)$inv['balance_due']);
                $applyCents = min($remainingCents, $dueCents);
                if ($applyCents <= 0) {
                    continue;
                }
                $applyDec = Money::formatDecimal($applyCents);
                $allocIns->execute([$tenantId, $paymentId, $sid, $applyDec]);
                $updSale->execute([$applyDec, $applyDec, $applyDec, $sid, $tenantId]);
                $remainingCents -= $applyCents;
                $allocatedCount++;
            }

            // 3. Reduce customer outstanding balance atomically
            $pdo->prepare("
                UPDATE customers
                SET outstanding_balance = GREATEST(0, outstanding_balance - ?)
                WHERE id = ? AND tenant_id = ?
            ")->execute([Money::formatDecimal($amountCents), $customerId, $tenantId]);

            AuditService::log($pdo, 'customer.payment', 'customer', $customerId, [
                'payment_id'        => $paymentId,
                'amount'            => Money::fromCents($amountCents),
                'method'            => $paymentMethod,
                'invoices_settled'  => $allocatedCount,
            ], $userId, $tenantId);

            if ($startedTx) {
                $pdo->commit();
            }

            return [
                'payment_id'       => $paymentId,
                'allocated_count'  => $allocatedCount,
                'unallocated_cents'=> $remainingCents,
            ];
        } catch (\Throwable $e) {
            if ($startedTx && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }
}
