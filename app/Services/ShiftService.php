<?php
namespace App\Services;

use App\Core\Money;
use PDO;
use RuntimeException;

class ShiftService
{
    public static function getOpenShift(PDO $pdo, int $userId, int $tenantId): ?array
    {
        $st = $pdo->prepare("
            SELECT s.*, u.full_name AS cashier_name
            FROM shifts s
            JOIN users u ON u.id = s.user_id
            WHERE s.tenant_id = ? AND s.user_id = ? AND s.status = 'open'
            ORDER BY s.id DESC
            LIMIT 1
        ");
        $st->execute([$tenantId, $userId]);
        return $st->fetch() ?: null;
    }

    public static function openShift(PDO $pdo, int $userId, int $tenantId, ?int $branchId, float $openingFloat, string $notes = ''): int
    {
        if ($openingFloat < 0) {
            throw new RuntimeException('Opening float cannot be negative.');
        }
        if (self::getOpenShift($pdo, $userId, $tenantId)) {
            throw new RuntimeException('You already have an open shift. Close it before opening a new one.');
        }

        $floatCents = Money::toCents($openingFloat);
        $pdo->prepare("
            INSERT INTO shifts (tenant_id, branch_id, user_id, opened_at, opening_float, status, notes)
            VALUES (?, ?, ?, NOW(), ?, 'open', ?)
        ")->execute([
            $tenantId,
            $branchId ?: null,
            $userId,
            Money::formatDecimal($floatCents),
            trim($notes) ?: null,
        ]);
        $shiftId = (int)$pdo->lastInsertId();

        AuditService::log($pdo, 'shift.open', 'shift', $shiftId, [
            'opening_float' => Money::fromCents($floatCents),
        ], $userId, $tenantId);

        return $shiftId;
    }

    /**
     * Computes live sales & cash drawer expectation for a shift (accurately splitting multi-tender payments).
     */
    public static function summarizeShift(PDO $pdo, array $shift): array
    {
        $sid = (int)$shift['id'];
        $tid = (int)$shift['tenant_id'];

        $cntSt = $pdo->prepare("
            SELECT
                COUNT(*) AS sale_count,
                COALESCE(SUM(CASE WHEN status NOT IN ('voided','refunded') THEN net_amount ELSE 0 END), 0) AS total_sales,
                COALESCE(SUM(CASE WHEN status = 'voided' THEN 1 ELSE 0 END), 0) AS void_count
            FROM sales
            WHERE tenant_id = ? AND shift_id = ?
        ");
        $cntSt->execute([$tid, $sid]);
        $agg = $cntSt->fetch() ?: [];

        // Aggregate exact tender legs from sale_payments so split sales count Cash vs Card vs Credit precisely
        $paySt = $pdo->prepare("
            SELECT
                COALESCE(SUM(CASE WHEN LOWER(sp.payment_method) = 'cash' THEN sp.amount ELSE 0 END), 0) AS cash_sales,
                COALESCE(SUM(CASE WHEN LOWER(sp.payment_method) NOT IN ('cash', 'outstanding') THEN sp.amount ELSE 0 END), 0) AS non_cash_sales,
                COALESCE(SUM(CASE WHEN LOWER(sp.payment_method) = 'outstanding' THEN sp.amount ELSE 0 END), 0) AS credit_sales
            FROM sale_payments sp
            JOIN sales s ON s.id = sp.sale_id
            WHERE s.tenant_id = ? AND s.shift_id = ? AND s.status NOT IN ('voided', 'refunded')
        ");
        $paySt->execute([$tid, $sid]);
        $payAgg = $paySt->fetch() ?: [];

        $floatCents = Money::toCents((float)$shift['opening_float']);
        $cashCents  = Money::toCents((float)($payAgg['cash_sales'] ?? 0));

        // Deduct cash refunds tied to sales in this shift
        $refSt = $pdo->prepare("
            SELECT COALESCE(SUM(r.refund_amount), 0)
            FROM returns r
            JOIN sales s ON s.id = r.sale_id
            WHERE s.tenant_id = ? AND s.shift_id = ? AND LOWER(s.payment_method) IN ('cash', 'split')
        ");
        $refSt->execute([$tid, $sid]);
        $refundCents = Money::toCents((float)$refSt->fetchColumn());

        $expectedCents = max(0, $floatCents + $cashCents - $refundCents);

        return [
            'sale_count'     => (int)($agg['sale_count'] ?? 0),
            'void_count'     => (int)($agg['void_count'] ?? 0),
            'opening_float'  => Money::fromCents($floatCents),
            'cash_sales'     => Money::fromCents($cashCents),
            'cash_refunds'   => Money::fromCents($refundCents),
            'non_cash_sales' => (float)($payAgg['non_cash_sales'] ?? 0),
            'credit_sales'   => (float)($payAgg['credit_sales'] ?? 0),
            'total_sales'    => (float)($agg['total_sales'] ?? 0),
            'expected_cash'  => Money::fromCents($expectedCents),
        ];
    }

    public static function closeShift(PDO $pdo, int $shiftId, int $userId, int $tenantId, float $actualCash, string $notes = ''): array
    {
        if ($actualCash < 0) {
            throw new RuntimeException('Counted drawer cash cannot be negative.');
        }

        $startedTx = !$pdo->inTransaction();
        if ($startedTx) {
            $pdo->beginTransaction();
        }
        try {
            $st = $pdo->prepare("SELECT * FROM shifts WHERE id = ? AND tenant_id = ? AND status = 'open' FOR UPDATE");
            $st->execute([$shiftId, $tenantId]);
            $shift = $st->fetch();
            if (!$shift) {
                throw new RuntimeException('Open shift not found.');
            }

            $summary = self::summarizeShift($pdo, $shift);
            $expectedCents = Money::toCents($summary['expected_cash']);
            $actualCents   = Money::toCents($actualCash);
            $varianceCents = $actualCents - $expectedCents;

            $pdo->prepare("
                UPDATE shifts
                SET closed_at = NOW(),
                    expected_cash = ?,
                    actual_cash = ?,
                    variance = ?,
                    notes = ?,
                    status = 'closed'
                WHERE id = ? AND tenant_id = ?
            ")->execute([
                Money::formatDecimal($expectedCents),
                Money::formatDecimal($actualCents),
                Money::formatDecimal($varianceCents),
                trim($notes) ?: null,
                $shiftId,
                $tenantId,
            ]);

            AuditService::log($pdo, 'shift.close', 'shift', $shiftId, [
                'expected_cash' => Money::fromCents($expectedCents),
                'actual_cash'   => Money::fromCents($actualCents),
                'variance'      => Money::fromCents($varianceCents),
            ], $userId, $tenantId);

            if ($startedTx) {
                $pdo->commit();
            }
            return [
                'expected_cash' => Money::fromCents($expectedCents),
                'actual_cash'   => Money::fromCents($actualCents),
                'variance'      => Money::fromCents($varianceCents),
            ];
        } catch (\Throwable $e) {
            if ($startedTx && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }
}
