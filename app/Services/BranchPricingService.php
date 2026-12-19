<?php
namespace App\Services;

use App\Core\Money;
use App\Core\TenantScope;
use PDO;
use RuntimeException;

/**
 * Branch-specific product availability and selling/wholesale price overrides.
 */
class BranchPricingService
{
    public static function setBranchPrice(
        PDO $pdo,
        int $branchId,
        int $productId,
        ?float $sellingPrice,
        ?float $wholesalePrice,
        bool $isAvailable,
        int $tenantId,
        ?int $userId = null
    ): void {
        TenantScope::assertOwns($pdo, 'branches', $branchId, $tenantId);
        TenantScope::assertOwns($pdo, 'products', $productId, $tenantId);

        if ($sellingPrice !== null && $sellingPrice <= 0) {
            throw new RuntimeException('Branch selling price must be greater than zero when specified.');
        }
        if ($wholesalePrice !== null && $wholesalePrice <= 0) {
            throw new RuntimeException('Branch wholesale price must be greater than zero when specified.');
        }

        $sp = $sellingPrice !== null ? Money::formatDecimal(Money::toCents($sellingPrice)) : null;
        $wp = $wholesalePrice !== null ? Money::formatDecimal(Money::toCents($wholesalePrice)) : null;

        $pdo->prepare("
            INSERT INTO branch_product_prices (tenant_id, branch_id, product_id, selling_price, wholesale_price, is_available)
            VALUES (?, ?, ?, ?, ?, ?)
            ON DUPLICATE KEY UPDATE
                selling_price = VALUES(selling_price),
                wholesale_price = VALUES(wholesale_price),
                is_available = VALUES(is_available)
        ")->execute([$tenantId, $branchId, $productId, $sp, $wp, $isAvailable ? 1 : 0]);

        AuditService::log($pdo, 'branch_price.update', 'branch_product_price', $productId, [
            'branch_id'       => $branchId,
            'selling_price'   => $sp,
            'wholesale_price' => $wp,
            'is_available'    => $isAvailable,
        ], $userId, $tenantId);
    }

    public static function getOverride(PDO $pdo, int $tenantId, int $branchId, int $productId): ?array
    {
        if ($branchId <= 0) {
            return null;
        }
        try {
            $st = $pdo->prepare("
                SELECT selling_price, wholesale_price, is_available
                FROM branch_product_prices
                WHERE tenant_id = ? AND branch_id = ? AND product_id = ?
                LIMIT 1
            ");
            $st->execute([$tenantId, $branchId, $productId]);
            $row = $st->fetch();
            return $row ?: null;
        } catch (\Throwable $e) {
            return null;
        }
    }
}
