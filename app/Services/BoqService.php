<?php
namespace App\Services;

use App\Core\Money;
use App\Core\TenantScope;
use PDO;
use RuntimeException;

/**
 * Bill of Quantities (BOQ) service: create material schedules, CSV import/export,
 * cost estimation, and 1-click conversion into a formal Quotation.
 */
class BoqService
{
    public static function generateNumber(PDO $pdo): string
    {
        $next = (int)$pdo->query("SELECT COALESCE(MAX(id), 0) + 1 FROM boqs")->fetchColumn();
        return 'BOQ-' . date('Ymd') . '-' . str_pad((string)$next, 4, '0', STR_PAD_LEFT);
    }

    public static function create(PDO $pdo, array $header, array $items, int $userId, int $tenantId): int
    {
        $title = trim((string)($header['title'] ?? ''));
        if ($title === '') {
            throw new RuntimeException('BOQ title is required.');
        }

        $clean = [];
        $estTotalCents = 0;
        foreach ($items as $it) {
            $name = trim((string)($it['item_name'] ?? ''));
            $pid  = !empty($it['product_id']) ? (int)$it['product_id'] : null;
            $qty  = (float)($it['qty'] ?? 0);
            $cost = max(0.0, (float)($it['estimated_unit_cost'] ?? 0));
            $unit = trim((string)($it['unit_label'] ?? 'pcs')) ?: 'pcs';
            $note = trim((string)($it['notes'] ?? ''));

            if ($pid && $name === '') {
                $p = TenantScope::find($pdo, 'products', $pid, $tenantId);
                if ($p) {
                    $name = $p['name'];
                    if ($cost <= 0) $cost = (float)$p['selling_price'];
                }
            }
            if ($name === '' || $qty <= 0) {
                continue;
            }

            $unitCents = Money::toCents($cost);
            $lineCents = Money::mulQty($unitCents, $qty);
            $estTotalCents += $lineCents;

            $clean[] = [
                'product_id' => $pid,
                'item_name'  => $name,
                'unit_label' => $unit,
                'qty'        => $qty,
                'unit_cents' => $unitCents,
                'line_cents' => $lineCents,
                'notes'      => $note ?: null,
            ];
        }

        $boqNo = self::generateNumber($pdo);
        $startedTx = !$pdo->inTransaction();
        if ($startedTx) {
            $pdo->beginTransaction();
        }
        try {
            $pdo->prepare("
                INSERT INTO boqs
                    (tenant_id, boq_number, title, customer_id, customer_name, customer_phone, project_name, estimated_total, status, notes, user_id)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, 'draft', ?, ?)
            ")->execute([
                $tenantId,
                $boqNo,
                $title,
                !empty($header['customer_id']) ? (int)$header['customer_id'] : null,
                trim((string)($header['customer_name'] ?? 'Walk-in Customer')) ?: 'Walk-in Customer',
                trim((string)($header['customer_phone'] ?? '')) ?: null,
                trim((string)($header['project_name'] ?? '')) ?: null,
                Money::formatDecimal($estTotalCents),
                trim((string)($header['notes'] ?? '')) ?: null,
                $userId ?: null,
            ]);
            $boqId = (int)$pdo->lastInsertId();

            $itStmt = $pdo->prepare("
                INSERT INTO boq_items (boq_id, product_id, item_name, unit_label, qty, estimated_unit_cost, estimated_total, notes)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?)
            ");
            foreach ($clean as $c) {
                $itStmt->execute([
                    $boqId,
                    $c['product_id'],
                    $c['item_name'],
                    $c['unit_label'],
                    $c['qty'],
                    Money::formatDecimal($c['unit_cents']),
                    Money::formatDecimal($c['line_cents']),
                    $c['notes'],
                ]);
            }

            if ($startedTx) {
                $pdo->commit();
            }
            return $boqId;
        } catch (\Throwable $e) {
            if ($startedTx && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    public static function getWithItems(PDO $pdo, int $boqId, int $tenantId): ?array
    {
        $st = $pdo->prepare("SELECT * FROM boqs WHERE id = ? AND tenant_id = ? LIMIT 1");
        $st->execute([$boqId, $tenantId]);
        $boq = $st->fetch();
        if (!$boq) {
            return null;
        }

        $it = $pdo->prepare("
            SELECT bi.*, p.name AS catalog_name, p.sku, p.selling_price AS catalog_price, p.unit_id AS catalog_unit_id
            FROM boq_items bi
            LEFT JOIN products p ON p.id = bi.product_id
            WHERE bi.boq_id = ?
            ORDER BY bi.id ASC
        ");
        $it->execute([$boqId]);
        $boq['items'] = $it->fetchAll();
        return $boq;
    }

    /**
     * Imports BOQ lines from a CSV file (columns: item_or_sku, unit, qty, est_unit_cost, notes).
     */
    public static function importCsvIntoBoq(PDO $pdo, int $boqId, string $csvPath, int $tenantId): int
    {
        $boq = self::getWithItems($pdo, $boqId, $tenantId);
        if (!$boq) {
            throw new RuntimeException('BOQ not found.');
        }

        $fh = fopen($csvPath, 'r');
        if (!$fh) {
            throw new RuntimeException('Unable to read uploaded CSV file.');
        }

        $findProd = $pdo->prepare("SELECT id, name, selling_price FROM products WHERE tenant_id = ? AND (sku = ? OR name = ?) LIMIT 1");
        $ins = $pdo->prepare("
            INSERT INTO boq_items (boq_id, product_id, item_name, unit_label, qty, estimated_unit_cost, estimated_total, notes)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?)
        ");

        $imported = 0;
        $rowIdx = 0;
        while (($cols = fgetcsv($fh)) !== false) {
            $rowIdx++;
            if ($rowIdx === 1 && isset($cols[0]) && stripos(preg_replace('/^\xEF\xBB\xBF/', '', $cols[0]), 'item') !== false) {
                continue; // skip header row
            }
            $rawName = trim((string)($cols[0] ?? ''));
            if ($rawName === '') continue;
            $unit = trim((string)($cols[1] ?? 'pcs')) ?: 'pcs';
            $qty  = (float)($cols[2] ?? 0);
            if ($qty <= 0) continue;
            $cost = isset($cols[3]) && $cols[3] !== '' ? max(0.0, (float)$cols[3]) : 0.0;
            $note = trim((string)($cols[4] ?? ''));

            $findProd->execute([$tenantId, $rawName, $rawName]);
            $prod = $findProd->fetch();
            $pid = $prod ? (int)$prod['id'] : null;
            if ($prod && $cost <= 0) {
                $cost = (float)$prod['selling_price'];
            }

            $uCents = Money::toCents($cost);
            $lCents = Money::mulQty($uCents, $qty);
            $ins->execute([
                $boqId,
                $pid,
                $prod ? $prod['name'] : $rawName,
                $unit,
                $qty,
                Money::formatDecimal($uCents),
                Money::formatDecimal($lCents),
                $note ?: null,
            ]);
            $imported++;
        }
        fclose($fh);

        $sumStmt = $pdo->prepare("SELECT COALESCE(SUM(estimated_total), 0) FROM boq_items WHERE boq_id = ?");
        $sumStmt->execute([$boqId]);
        $newTotal = (float)$sumStmt->fetchColumn();
        $pdo->prepare("UPDATE boqs SET estimated_total = ? WHERE id = ? AND tenant_id = ?")
            ->execute([Money::formatDecimal(Money::toCents($newTotal)), $boqId, $tenantId]);

        return $imported;
    }

    /**
     * Converts a BOQ into a formal Quotation (includes all items matched to catalog products).
     */
    public static function convertToQuotation(
        PDO $pdo,
        int $boqId,
        string $validUntil,
        float $transportCharge,
        float $taxRate,
        int $userId,
        int $tenantId
    ): int {
        $boq = self::getWithItems($pdo, $boqId, $tenantId);
        if (!$boq) {
            throw new RuntimeException('BOQ not found.');
        }
        if ($boq['status'] === 'converted' && !empty($boq['converted_quotation_id'])) {
            throw new RuntimeException('This BOQ has already been converted to a quotation.');
        }

        $quoteItems = [];
        foreach ($boq['items'] as $it) {
            if (empty($it['product_id'])) {
                continue;
            }
            $quoteItems[] = [
                'product_id'    => (int)$it['product_id'],
                'unit_id'       => !empty($it['catalog_unit_id']) ? (int)$it['catalog_unit_id'] : null,
                'unit_label'    => $it['unit_label'] ?: 'pcs',
                'qty'           => (float)$it['qty'],
                'unit_price'    => (float)$it['estimated_unit_cost'] > 0 ? (float)$it['estimated_unit_cost'] : (float)($it['catalog_price'] ?? 0),
                'item_discount' => 0.0,
            ];
        }

        if (empty($quoteItems)) {
            throw new RuntimeException('Link at least one BOQ line to a catalog product before converting to a quotation.');
        }

        $startedTx = !$pdo->inTransaction();
        if ($startedTx) {
            $pdo->beginTransaction();
        }
        try {
            $qid = QuotationService::create(
                $pdo,
                !empty($boq['customer_id']) ? (int)$boq['customer_id'] : null,
                $boq['customer_name'],
                (string)($boq['customer_phone'] ?? ''),
                $validUntil,
                0.0,
                $quoteItems,
                'Generated from ' . $boq['boq_number'] . ($boq['project_name'] ? " ({$boq['project_name']})" : ''),
                $userId,
                $transportCharge,
                $taxRate,
                'draft',
                $boqId,
                $tenantId
            );

            $pdo->prepare("UPDATE boqs SET status = 'converted', converted_quotation_id = ? WHERE id = ? AND tenant_id = ?")
                ->execute([$qid, $boqId, $tenantId]);

            AuditService::log($pdo, 'boq.convert_to_quotation', 'boq', $boqId, ['quotation_id' => $qid], $userId, $tenantId);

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
}
