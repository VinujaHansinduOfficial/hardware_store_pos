<?php
namespace App\Services;

use PDO;

class PricingService
{
    /**
     * Loads all active bulk pricing tiers keyed by product_id (sorted highest min_qty first).
     */
    public static function getAllBulkRulesMap(PDO $pdo): array
    {
        $map = [];
        $rows = $pdo->query("
            SELECT product_id, min_qty, unit_price, discount_percent, label
            FROM product_bulk_prices
            ORDER BY product_id ASC, min_qty DESC
        ")->fetchAll();

        foreach ($rows as $r) {
            $pid = (int)$r['product_id'];
            $map[$pid][] = [
                'min_qty'          => (float)$r['min_qty'],
                'unit_price'       => $r['unit_price'] !== null ? (float)$r['unit_price'] : null,
                'discount_percent' => $r['discount_percent'] !== null ? (float)$r['discount_percent'] : null,
                'label'            => $r['label'] ?: ('Bulk ' . rtrim(rtrim((string)$r['min_qty'], '0'), '.') . '+'),
            ];
        }
        return $map;
    }

    /**
     * Loads all active product variants keyed by product_id.
     */
    public static function getAllVariantsMap(PDO $pdo): array
    {
        $map = [];
        $rows = $pdo->query("
            SELECT id, product_id, variant_name, sku, barcode, cost_price, selling_price, wholesale_price, stock_qty
            FROM product_variants
            WHERE is_active = 1
            ORDER BY product_id ASC, variant_name ASC
        ")->fetchAll();

        foreach ($rows as $r) {
            $pid = (int)$r['product_id'];
            $map[$pid][] = [
                'id'              => (int)$r['id'],
                'variant_name'    => $r['variant_name'],
                'sku'             => $r['sku'] ?? '',
                'barcode'         => $r['barcode'] ?? '',
                'cost_price'      => (float)$r['cost_price'],
                'selling_price'   => (float)$r['selling_price'],
                'wholesale_price' => (float)$r['wholesale_price'],
                'stock_qty'       => (float)$r['stock_qty'],
            ];
        }
        return $map;
    }
}
