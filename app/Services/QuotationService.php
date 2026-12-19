<?php
namespace App\Services;

use PDO;
use RuntimeException;

class QuotationService
{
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
        ?int $userId = null
    ): int {
        if (empty($items)) {
            throw new RuntimeException('Add at least one item to the quotation.');
        }

        $subtotal = 0.0;
        $cleanItems = [];
        foreach ($items as $it) {
            $pid   = (int)($it['product_id'] ?? 0);
            $qty   = (float)($it['qty'] ?? 0);
            $price = (float)($it['unit_price'] ?? 0);
            $disc  = max(0.0, (float)($it['item_discount'] ?? 0));
            if ($pid <= 0 || $qty <= 0) continue;

            $line = max(0.0, ($qty * $price) - $disc);
            $subtotal += $line;
            $cleanItems[] = [
                'product_id'    => $pid,
                'unit_id'       => !empty($it['unit_id']) ? (int)$it['unit_id'] : null,
                'unit_label'    => trim((string)($it['unit_label'] ?? 'pcs')) ?: 'pcs',
                'qty'           => $qty,
                'unit_price'    => $price,
                'item_discount' => $disc,
                'line_total'    => $line,
            ];
        }

        if (empty($cleanItems)) {
            throw new RuntimeException('No valid quotation items provided.');
        }

        $discount = max(0.0, $discount);
        $total    = max(0.0, $subtotal - $discount);
        $quoteNo  = self::generateNumber($pdo);

        $pdo->beginTransaction();
        try {
            $stmt = $pdo->prepare("
                INSERT INTO quotations
                    (quote_number, customer_id, customer_name, customer_phone, quote_date, valid_until, subtotal, discount, total_amount, status, notes, user_id)
                VALUES (?, ?, ?, ?, CURDATE(), ?, ?, ?, ?, 'sent', ?, ?)
            ");
            $stmt->execute([
                $quoteNo,
                $customerId ?: null,
                $customerName ?: 'Walk-in Customer',
                $customerPhone ?: null,
                $validUntil ?: date('Y-m-d', strtotime('+14 days')),
                $subtotal,
                $discount,
                $total,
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
                    $ci['unit_price'],
                    $ci['item_discount'],
                    $ci['line_total'],
                ]);
            }

            $pdo->commit();
            return $qid;
        } catch (\Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
    }

    public static function getWithItems(PDO $pdo, int $id): ?array
    {
        $st = $pdo->prepare("
            SELECT q.*, u.full_name AS created_by_name
            FROM quotations q
            LEFT JOIN users u ON u.id = q.user_id
            WHERE q.id = ?
        ");
        $st->execute([$id]);
        $quote = $st->fetch();
        if (!$quote) return null;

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
}
