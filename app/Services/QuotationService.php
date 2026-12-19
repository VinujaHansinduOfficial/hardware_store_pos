<?php
namespace App\Services;

use App\Core\Money;
use App\Core\TenantScope;
use PDO;
use RuntimeException;

class QuotationService
{
    public const VALID_STATUSES = ['draft', 'pending', 'sent', 'accepted', 'rejected', 'expired', 'converted'];

    public static function generateNumber(PDO $pdo): string
    {
        $next = (int)$pdo->query("SELECT COALESCE(MAX(id), 0) + 1 FROM quotations")->fetchColumn();
        return 'QT-' . date('Ymd') . '-' . str_pad((string)$next, 4, '0', STR_PAD_LEFT);
    }

    public static function create(
        PDO $pdo,
        ?int $customerId,
        string $customerName,
        string $customerPhone,
        string $validUntil,
        float $discount,
        array $items,
        string $notes = '',
        ?int $userId = null,
        float $transportCharge = 0.0,
        float $taxRate = 0.0,
        string $status = 'sent',
        ?int $boqId = null,
        ?int $tenantId = null
    ): int {
        if (empty($items)) {
            throw new RuntimeException('Add at least one item to the quotation.');
        }

        $tid = $tenantId ?? TenantScope::id($pdo);
        $status = in_array($status, ['draft', 'pending', 'sent'], true) ? $status : 'sent';

        $subtotalCents = 0;
        $cleanItems = [];
        foreach ($items as $it) {
            $pid   = (int)($it['product_id'] ?? 0);
            $qty   = (float)($it['qty'] ?? 0);
            $price = (float)($it['unit_price'] ?? 0);
            $disc  = max(0.0, (float)($it['item_discount'] ?? 0));
            if ($pid <= 0 || $qty <= 0) {
                continue;
            }

            $unitCents = Money::toCents($price);
            $grossCents = Money::mulQty($unitCents, $qty);
            $discCents = min(Money::toCents($disc), $grossCents);
            $lineCents = max(0, $grossCents - $discCents);
            $subtotalCents += $lineCents;

            $cleanItems[] = [
                'product_id'    => $pid,
                'unit_id'       => !empty($it['unit_id']) ? (int)$it['unit_id'] : null,
                'unit_label'    => trim((string)($it['unit_label'] ?? 'pcs')) ?: 'pcs',
                'qty'           => $qty,
                'unit_cents'    => $unitCents,
                'disc_cents'    => $discCents,
                'line_cents'    => $lineCents,
            ];
        }

        if (empty($cleanItems)) {
            throw new RuntimeException('No valid quotation items provided.');
        }

        $discCents      = min(max(0, Money::toCents($discount)), $subtotalCents);
        $taxableCents   = max(0, $subtotalCents - $discCents);
        $safeTaxRate    = max(0.0, min(50.0, $taxRate));
        $taxCents       = $safeTaxRate > 0 ? Money::applyPercent($taxableCents, $safeTaxRate) : 0;
        $transportCents = max(0, Money::toCents($transportCharge));
        $totalCents     = $taxableCents + $taxCents + $transportCents;
        $quoteNo        = self::generateNumber($pdo);

        $startedTx = !$pdo->inTransaction();
        if ($startedTx) {
            $pdo->beginTransaction();
        }
        try {
            $stmt = $pdo->prepare("
                INSERT INTO quotations
                    (tenant_id, quote_number, customer_id, boq_id, customer_name, customer_phone, quote_date, valid_until,
                     subtotal, discount, transport_charge, tax_rate, tax_amount, total_amount, status, notes, user_id)
                VALUES (?, ?, ?, ?, ?, ?, CURDATE(), ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
            ");
            $stmt->execute([
                $tid,
                $quoteNo,
                $customerId ?: null,
                $boqId ?: null,
                $customerName ?: 'Walk-in Customer',
                $customerPhone ?: null,
                $validUntil ?: date('Y-m-d', strtotime('+14 days')),
                Money::formatDecimal($subtotalCents),
                Money::formatDecimal($discCents),
                Money::formatDecimal($transportCents),
                $safeTaxRate,
                Money::formatDecimal($taxCents),
                Money::formatDecimal($totalCents),
                $status,
                $notes ?: null,
                $userId,
            ]);
            $qid = (int)$pdo->lastInsertId();

            $itStmt = $pdo->prepare("
                INSERT INTO quotation_items
                    (quotation_id, product_id, unit_id, unit_label, qty, unit_price, item_discount, line_total)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?)
            ");
            foreach ($cleanItems as $ci) {
                $itStmt->execute([
                    $qid,
                    $ci['product_id'],
                    $ci['unit_id'],
                    $ci['unit_label'],
                    $ci['qty'],
                    Money::formatDecimal($ci['unit_cents']),
                    Money::formatDecimal($ci['disc_cents']),
                    Money::formatDecimal($ci['line_cents']),
                ]);
            }

            if ($startedTx) {
                $pdo->commit();
            }
            return $qid;
        } catch (\Throwable $e) {
            if ($startedTx && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    public static function getWithItems(PDO $pdo, int $id, ?int $tenantId = null): ?array
    {
        $tid = $tenantId ?? TenantScope::id($pdo);
        $st = $pdo->prepare("
            SELECT q.*, u.full_name AS created_by_name
            FROM quotations q
            LEFT JOIN users u ON u.id = q.user_id
            WHERE q.id = ? AND q.tenant_id = ?
        ");
        $st->execute([$id, $tid]);
        $quote = $st->fetch();
        if (!$quote) {
            return null;
        }

        $it = $pdo->prepare("
            SELECT qi.*, p.name AS product_name, p.sku, p.stock_qty
            FROM quotation_items qi
            JOIN products p ON p.id = qi.product_id
            WHERE qi.quotation_id = ?
            ORDER BY qi.id ASC
        ");
        $it->execute([$id]);
        $quote['items'] = $it->fetchAll();

        return $quote;
    }

    /**
     * Converts an open quotation directly into a validated POS sale (checks stock & pricing rules via SaleService).
     */
    public static function convertToSale(
        PDO $pdo,
        int $quotationId,
        array $checkoutOverrides,
        int $userId,
        int $tenantId,
        ?float $maxDiscountOverride = null
    ): array {
        $quote = self::getWithItems($pdo, $quotationId, $tenantId);
        if (!$quote) {
            throw new RuntimeException("Quotation #{$quotationId} not found.");
        }
        if ($quote['status'] === 'converted') {
            throw new RuntimeException("Quotation {$quote['quote_number']} has already been converted to Sale #{$quote['converted_sale_id']}.");
        }
        if (in_array($quote['status'], ['rejected', 'expired'], true)) {
            throw new RuntimeException("Cannot convert a {$quote['status']} quotation.");
        }

        $saleItems = [];
        foreach ($quote['items'] as $it) {
            $saleItems[] = [
                'product_id'    => (int)$it['product_id'],
                'unit_id'       => !empty($it['unit_id']) ? (int)$it['unit_id'] : null,
                'qty'           => (float)$it['qty'],
                'item_discount' => (float)$it['item_discount'],
            ];
        }

        $payload = array_merge([
            'customer_id'    => (int)($quote['customer_id'] ?? 0),
            'quotation_id'   => $quotationId,
            'payment_method' => 'Cash',
            'bill_discount'  => (float)$quote['discount'],
            'items'          => $saleItems,
        ], $checkoutOverrides);
        $payload['quotation_id'] = $quotationId;
        $payload['items'] = $saleItems;

        return SaleService::createSale($pdo, $payload, $userId, $tenantId, null, $maxDiscountOverride);
    }
}
