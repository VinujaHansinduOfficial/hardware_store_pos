<?php
namespace App\Services;

use PDO;

class UnitService
{
    /**
     * Returns all available selling units for a product (base unit + configured conversions).
     */
    public static function getProductUnits(PDO $pdo, int $productId): array
    {
        $prodStmt = $pdo->prepare("
            SELECT p.id, p.unit_id, p.selling_price, p.barcode,
                   COALESCE(u.name, 'Piece') AS unit_name,
                   COALESCE(u.short_name, 'pcs') AS short_name,
                   COALESCE(u.allow_decimal, 0) AS allow_decimal
            FROM products p
            LEFT JOIN units u ON u.id = p.unit_id
            WHERE p.id = ?
        ");
        $prodStmt->execute([$productId]);
        $prod = $prodStmt->fetch();
        if (!$prod) {
            return [];
        }

        $list = [[
            'unit_id'           => (int)($prod['unit_id'] ?? 0),
            'unit_name'         => $prod['unit_name'],
            'short_name'        => $prod['short_name'],
            'conversion_factor' => 1.0,
            'selling_price'     => (float)$prod['selling_price'],
            'barcode'           => $prod['barcode'] ?? '',
            'allow_decimal'     => (int)$prod['allow_decimal'],
            'is_base'           => true,
        ]];

        $convStmt = $pdo->prepare("
            SELECT pu.unit_id, pu.conversion_factor, pu.selling_price, pu.barcode,
                   u.name AS unit_name, u.short_name, u.allow_decimal
            FROM product_units pu
            JOIN units u ON u.id = pu.unit_id
            WHERE pu.product_id = ? AND u.is_active = 1
            ORDER BY pu.conversion_factor ASC
        ");
        $convStmt->execute([$productId]);
        foreach ($convStmt->fetchAll() as $row) {
            if ((int)$row['unit_id'] === (int)($prod['unit_id'] ?? 0)) {
                continue;
            }
            $list[] = [
                'unit_id'           => (int)$row['unit_id'],
                'unit_name'         => $row['unit_name'],
                'short_name'        => $row['short_name'],
                'conversion_factor' => (float)$row['conversion_factor'],
                'selling_price'     => (float)$row['selling_price'],
                'barcode'           => $row['barcode'] ?? '',
                'allow_decimal'     => (int)$row['allow_decimal'],
                'is_base'           => false,
            ];
        }

        return $list;
    }

    /**
     * Loads a map of product_id => units[] in two queries for fast POS hydration.
     */
    public static function getAllProductUnitsMap(PDO $pdo, ?int $tenantId = null): array
    {
        $tid = $tenantId ?? \App\Core\TenantScope::id($pdo);
        $map = [];
        $pSt = $pdo->prepare("
            SELECT p.id, p.unit_id, p.selling_price, p.barcode,
                   COALESCE(u.name, 'Piece') AS unit_name,
                   COALESCE(u.short_name, 'pcs') AS short_name,
                   COALESCE(u.allow_decimal, 0) AS allow_decimal
            FROM products p
            LEFT JOIN units u ON u.id = p.unit_id
            WHERE p.is_active = 1 AND p.tenant_id = ?
        ");
        $pSt->execute([$tid]);
        $prods = $pSt->fetchAll();

        foreach ($prods as $p) {
            $pid = (int)$p['id'];
            $map[$pid] = [[
                'unit_id'           => (int)($p['unit_id'] ?? 0),
                'unit_name'         => $p['unit_name'],
                'short_name'        => $p['short_name'],
                'conversion_factor' => 1.0,
                'selling_price'     => (float)$p['selling_price'],
                'barcode'           => $p['barcode'] ?? '',
                'allow_decimal'     => (int)$p['allow_decimal'],
                'is_base'           => true,
            ]];
        }

        $cSt = $pdo->prepare("
            SELECT pu.product_id, pu.unit_id, pu.conversion_factor, pu.selling_price, pu.barcode,
                   u.name AS unit_name, u.short_name, u.allow_decimal
            FROM product_units pu
            JOIN products p ON p.id = pu.product_id
            JOIN units u ON u.id = pu.unit_id
            WHERE u.is_active = 1 AND p.tenant_id = ?
            ORDER BY pu.conversion_factor ASC
        ");
        $cSt->execute([$tid]);
        $convs = $cSt->fetchAll();

        foreach ($convs as $c) {
            $pid = (int)$c['product_id'];
            if (!isset($map[$pid])) continue;
            if ((int)$map[$pid][0]['unit_id'] === (int)$c['unit_id']) continue;
            $map[$pid][] = [
                'unit_id'           => (int)$c['unit_id'],
                'unit_name'         => $c['unit_name'],
                'short_name'        => $c['short_name'],
                'conversion_factor' => (float)$c['conversion_factor'],
                'selling_price'     => (float)$c['selling_price'],
                'barcode'           => $c['barcode'] ?? '',
                'allow_decimal'     => (int)$c['allow_decimal'],
                'is_base'           => false,
            ];
        }

        return $map;
    }

    /**
     * Resolves conversion factor & label for a given (product_id, unit_id).
     */
    public static function resolveConversion(PDO $pdo, int $productId, ?int $unitId): array
    {
        $units = self::getProductUnits($pdo, $productId);
        foreach ($units as $u) {
            if ($unitId && $u['unit_id'] === $unitId) {
                return $u;
            }
        }
        return $units[0] ?? [
            'unit_id'           => 0,
            'unit_name'         => 'Piece',
            'short_name'        => 'pcs',
            'conversion_factor' => 1.0,
            'selling_price'     => 0.0,
            'allow_decimal'     => 0,
            'is_base'           => true,
        ];
    }
}
