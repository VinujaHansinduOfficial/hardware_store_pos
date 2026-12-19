<?php
namespace App\Services;

use App\Core\Money;
use App\Core\TenantScope;
use PDO;
use RuntimeException;

class PricingService
{
    /**
     * Loads all active bulk pricing tiers keyed by product_id (sorted highest min_qty first).
     */
    public static function getAllBulkRulesMap(PDO $pdo, ?int $tenantId = null): array
    {
        $tid = $tenantId ?? TenantScope::id($pdo);
        $map = [];
        $st = $pdo->prepare("
            SELECT bp.product_id, bp.min_qty, bp.unit_price, bp.discount_percent, bp.label
            FROM product_bulk_prices bp
            JOIN products p ON p.id = bp.product_id
            WHERE p.tenant_id = ?
            ORDER BY bp.product_id ASC, bp.min_qty DESC
        ");
        $st->execute([$tid]);
        foreach ($st->fetchAll() as $r) {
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
    public static function getAllVariantsMap(PDO $pdo, ?int $tenantId = null): array
    {
        $tid = $tenantId ?? TenantScope::id($pdo);
        $map = [];
        $st = $pdo->prepare("
            SELECT v.id, v.product_id, v.variant_name, v.sku, v.barcode, v.cost_price, v.selling_price, v.wholesale_price, v.stock_qty
            FROM product_variants v
            JOIN products p ON p.id = v.product_id
            WHERE v.is_active = 1 AND p.tenant_id = ?
            ORDER BY v.product_id ASC, v.variant_name ASC
        ");
        $st->execute([$tid]);
        foreach ($st->fetchAll() as $r) {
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

    /**
     * Server-authoritative line pricing calculation in exact integer cents.
     * Ignores any client-submitted price and computes directly from DB product, variant, unit, bulk, and customer tier rules.
     */
    public static function resolveLinePricing(
        PDO $pdo,
        int $tenantId,
        int $productId,
        ?int $variantId,
        ?int $unitId,
        float $qty,
        string $priceTier = 'retail',
        ?array $customer = null,
        ?int $branchId = null
    ): array {
        if ($qty <= 0) {
            throw new RuntimeException('Quantity must be greater than zero.');
        }

        $pStmt = $pdo->prepare("
            SELECT id, name, category_id, unit_id, cost_price, selling_price, wholesale_price, contractor_price, min_selling_price, wholesale_min_qty, tax_rate
            FROM products
            WHERE id = ? AND tenant_id = ? AND is_active = 1
            LIMIT 1
        ");
        $pStmt->execute([$productId, $tenantId]);
        $product = $pStmt->fetch();
        if (!$product) {
            throw new RuntimeException("Product #{$productId} is not available for this store.");
        }

        $conv = UnitService::resolveConversion($pdo, $productId, $unitId);
        $factor = max(0.0001, (float)($conv['conversion_factor'] ?? 1.0));
        $baseQty = round($qty * $factor, 4);
        $unitLabel = (string)($conv['short_name'] ?? 'pcs');
        $resolvedUnitId = !empty($conv['unit_id']) ? (int)$conv['unit_id'] : null;
        $isBaseUnit = (bool)($conv['is_base'] ?? true);

        $variantName = null;
        $retailCents = Money::toCents((float)$product['selling_price']);
        $wholesaleCents = Money::toCents((float)($product['wholesale_price'] ?? 0));

        // Apply branch-specific availability & selling/wholesale overrides if configured
        if ($branchId && $branchId > 0) {
            $brOverride = BranchPricingService::getOverride($pdo, $tenantId, $branchId, $productId);
            if ($brOverride !== null) {
                if ((int)$brOverride['is_available'] === 0) {
                    throw new RuntimeException("Product '{$product['name']}' is not available at the selected branch.");
                }
                if ($brOverride['selling_price'] !== null && (float)$brOverride['selling_price'] > 0) {
                    $retailCents = Money::toCents((float)$brOverride['selling_price']);
                }
                if ($brOverride['wholesale_price'] !== null && (float)$brOverride['wholesale_price'] > 0) {
                    $wholesaleCents = Money::toCents((float)$brOverride['wholesale_price']);
                }
            }
        }
        $contractorCents = Money::toCents((float)($product['contractor_price'] ?? 0));
        $minSellingCents = Money::toCents((float)($product['min_selling_price'] ?? 0));
        $wholesaleMinQty = max(1.0, (float)($product['wholesale_min_qty'] ?? 10));

        if ($variantId && $variantId > 0) {
            $vStmt = $pdo->prepare("
                SELECT id, variant_name, selling_price, wholesale_price
                FROM product_variants
                WHERE id = ? AND product_id = ? AND is_active = 1
                LIMIT 1
            ");
            $vStmt->execute([$variantId, $productId]);
            $variant = $vStmt->fetch();
            if (!$variant) {
                throw new RuntimeException("Variant #{$variantId} is not valid for product #{$productId}.");
            }
            $variantName = (string)$variant['variant_name'];
            $retailCents = Money::toCents((float)$variant['selling_price']);
            if ((float)$variant['wholesale_price'] > 0) {
                $wholesaleCents = Money::toCents((float)$variant['wholesale_price']);
            }
        } elseif (!$isBaseUnit && (float)($conv['selling_price'] ?? 0) > 0) {
            $retailCents = Money::toCents((float)$conv['selling_price']);
            if ($wholesaleCents > 0) {
                // Scale wholesale price proportionally to pack conversion factor
                $wholesaleCents = Money::mulQty($wholesaleCents, $factor);
            }
        }

        $unitCents = $retailCents;
        $tierTag = 'retail';

        $custType = strtolower((string)($customer['customer_type'] ?? 'retail'));
        $isContractor = ($priceTier === 'contractor' || $custType === 'contractor');

        // Dedicated contractor price if configured on the product
        if ($isContractor && $contractorCents > 0) {
            $scaledContractor = $isBaseUnit ? $contractorCents : Money::mulQty($contractorCents, $factor);
            if ($scaledContractor < $unitCents) {
                $unitCents = $scaledContractor;
                $tierTag = 'contractor';
            }
        }

        $wantsWholesale = ($priceTier === 'wholesale')
            || ($isContractor && $baseQty >= $wholesaleMinQty)
            || ($custType === 'wholesale');

        if ($wantsWholesale && $wholesaleCents > 0 && $wholesaleCents < $unitCents) {
            $unitCents = $wholesaleCents;
            $tierTag = 'wholesale';
        }

        // Apply best matching bulk pricing tier (evaluated on base unit quantity for base units, or entered qty)
        $bpStmt = $pdo->prepare("
            SELECT min_qty, unit_price, discount_percent, label
            FROM product_bulk_prices
            WHERE product_id = ? AND min_qty <= ?
            ORDER BY min_qty DESC
            LIMIT 1
        ");
        $bpStmt->execute([$productId, $isBaseUnit ? $qty : $baseQty]);
        $bulk = $bpStmt->fetch();
        if ($bulk) {
            $bulkUnitCents = $unitCents;
            if ($bulk['unit_price'] !== null && (float)$bulk['unit_price'] > 0) {
                $bulkUnitCents = $isBaseUnit
                    ? Money::toCents((float)$bulk['unit_price'])
                    : Money::mulQty(Money::toCents((float)$bulk['unit_price']), $factor);
            } elseif ($bulk['discount_percent'] !== null && (float)$bulk['discount_percent'] > 0) {
                $disc = Money::applyPercent($retailCents, min(90.0, (float)$bulk['discount_percent']));
                $bulkUnitCents = max(0, $retailCents - $disc);
            }
            if ($bulkUnitCents < $unitCents) {
                $unitCents = $bulkUnitCents;
                $tierTag = $bulk['label'] ?: 'bulk';
            }
        }

        // Apply customer-specific standing discount (e.g. contractor discount %)
        $custDiscPct = max(0.0, min(50.0, (float)($customer['contractor_discount_pct'] ?? $customer['discount_percent'] ?? 0)));
        if ($custDiscPct > 0) {
            $unitCents = max(0, $unitCents - Money::applyPercent($unitCents, $custDiscPct));
            if ($tierTag === 'retail') {
                $tierTag = 'contractor';
            }
        }

        // Apply active time-limited Promotional Pricing rules (ordered by priority ASC)
        try {
            $prStmt = $pdo->prepare("
                SELECT name, promo_type, discount_value, min_qty
                FROM promotions
                WHERE tenant_id = ? AND is_active = 1
                  AND min_qty <= ?
                  AND (starts_at IS NULL OR starts_at <= NOW())
                  AND (ends_at IS NULL OR ends_at >= NOW())
                  AND (product_id = ? OR (product_id IS NULL AND category_id = ?) OR (product_id IS NULL AND category_id IS NULL))
                ORDER BY priority ASC, id ASC
                LIMIT 1
            ");
            $prStmt->execute([$tenantId, $isBaseUnit ? $qty : $baseQty, $productId, (int)($product['category_id'] ?? 0)]);
            $promo = $prStmt->fetch();
            if ($promo) {
                $promoCents = $unitCents;
                if ($promo['promo_type'] === 'percent') {
                    $promoCents = max(0, $unitCents - Money::applyPercent($unitCents, min(90.0, (float)$promo['discount_value'])));
                } elseif ($promo['promo_type'] === 'fixed') {
                    $promoCents = max(0, $unitCents - Money::toCents((float)$promo['discount_value']));
                } elseif ($promo['promo_type'] === 'bundle') {
                    $bundleUnit = Money::toCents((float)$promo['discount_value']);
                    $promoCents = $isBaseUnit ? $bundleUnit : Money::mulQty($bundleUnit, $factor);
                }
                if ($promoCents < $unitCents) {
                    $unitCents = $promoCents;
                    $tierTag = 'Promo: ' . $promo['name'];
                }
            }
        } catch (\Throwable $e) {
            // Promotions table optional
        }

        // Highest-priority override: Customer-Specific Negotiated Price (customer_product_prices)
        if ($customer && !empty($customer['id'])) {
            try {
                $cpStmt = $pdo->prepare("
                    SELECT custom_price
                    FROM customer_product_prices
                    WHERE tenant_id = ? AND customer_id = ? AND product_id = ?
                      AND (valid_until IS NULL OR valid_until >= CURDATE())
                    LIMIT 1
                ");
                $cpStmt->execute([$tenantId, (int)$customer['id'], $productId]);
                $customPrice = $cpStmt->fetchColumn();
                if ($customPrice !== false && (float)$customPrice > 0) {
                    $customCents = Money::toCents((float)$customPrice);
                    $unitCents = $isBaseUnit ? $customCents : Money::mulQty($customCents, $factor);
                    $tierTag = 'Customer Contract';
                }
            } catch (\Throwable $e) {
                // Optional
            }
        }

        $grossCents = Money::mulQty($unitCents, $qty);

        return [
            'product_id'        => (int)$product['id'],
            'product_name'      => (string)$product['name'],
            'variant_id'        => $variantId ?: null,
            'variant_name'      => $variantName,
            'unit_id'           => $resolvedUnitId,
            'unit_label'        => $unitLabel,
            'conversion_factor' => $factor,
            'qty'               => $qty,
            'base_qty'          => $baseQty,
            'unit_cents'        => $unitCents,
            'min_selling_cents' => $isBaseUnit ? $minSellingCents : Money::mulQty($minSellingCents, $factor),
            'gross_cents'       => $grossCents,
            'tax_rate'          => $product['tax_rate'] !== null ? (float)$product['tax_rate'] : null,
            'tier_tag'          => $tierTag,
        ];
    }
}
