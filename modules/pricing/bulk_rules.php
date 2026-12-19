<?php
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/helpers.php';

use App\Core\Auth;

Auth::requirePermission($pdo, 'products.manage');

$bulkRows = $pdo->query("
    SELECT bp.*, p.name AS product_name, p.sku, p.selling_price, p.wholesale_price
    FROM product_bulk_prices bp
    JOIN products p ON p.id = bp.product_id
    ORDER BY p.name ASC, bp.min_qty ASC
")->fetchAll();

$wholesaleRows = $pdo->query("
    SELECT id, name, sku, selling_price, wholesale_price, wholesale_min_qty
    FROM products
    WHERE is_active = 1 AND wholesale_price > 0
    ORDER BY name ASC
")->fetchAll();

$pageTitle = page_title('Wholesale & Bulk Pricing');
include __DIR__ . '/../../includes/header.php';
include __DIR__ . '/../../includes/navbar.php';
?>

<div class="page-head">
    <div>
        <h1 class="page-head__title">Wholesale &amp; Bulk Pricing Rules</h1>
        <p class="page-head__sub">Overview of all active trade prices and tiered volume discounts applied automatically at POS</p>
    </div>
    <div class="page-head__actions">
        <a href="<?= BASE_URL ?>/modules/products/index.php" class="btn btn-primary btn-sm">Configure on Products</a>
    </div>
</div>

<div style="display:grid;grid-template-columns:1fr 1fr;gap:18px;align-items:start;">
    <section class="card">
        <div class="card-header"><h2 class="card-header__title">Wholesale Pricing (<?= count($wholesaleRows) ?>)</h2></div>
        <?php if (empty($wholesaleRows)): ?>
        <div class="empty-state">
            <div class="empty-state__title">No wholesale prices configured yet</div>
            <div class="empty-state__desc">Edit any product to set a wholesale price and minimum wholesale quantity.</div>
        </div>
        <?php else: ?>
        <div class="table-responsive">
            <table class="table">
                <thead><tr><th>Product</th><th style="text-align:end;">Retail</th><th style="text-align:end;">Wholesale</th><th style="text-align:end;">Min Qty</th></tr></thead>
                <tbody>
                    <?php foreach ($wholesaleRows as $w): ?>
                    <tr>
                        <td><a href="<?= BASE_URL ?>/modules/products/edit.php?id=<?= (int)$w['id'] ?>" class="cell-primary"><?= e($w['name']) ?></a></td>
                        <td class="cell-num" style="color:var(--muted);"><?= format_money($w['selling_price']) ?></td>
                        <td class="cell-num" style="color:var(--success);font-weight:700;"><?= format_money($w['wholesale_price']) ?></td>
                        <td class="cell-num"><?= format_qty($w['wholesale_min_qty']) ?>+</td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php endif; ?>
    </section>

    <section class="card">
        <div class="card-header"><h2 class="card-header__title">Volume Discount Tiers (<?= count($bulkRows) ?>)</h2></div>
        <?php if (empty($bulkRows)): ?>
        <div class="empty-state">
            <div class="empty-state__title">No bulk discount tiers yet</div>
            <div class="empty-state__desc">Add tiered rates (e.g. 25+ bags, 100+ pcs) on any product's Edit page.</div>
        </div>
        <?php else: ?>
        <div class="table-responsive">
            <table class="table">
                <thead><tr><th>Product</th><th>Label</th><th style="text-align:end;">Min Qty</th><th style="text-align:end;">Tier Rate</th></tr></thead>
                <tbody>
                    <?php foreach ($bulkRows as $b): ?>
                    <tr>
                        <td><a href="<?= BASE_URL ?>/modules/products/edit.php?id=<?= (int)$b['product_id'] ?>" class="cell-primary"><?= e($b['product_name']) ?></a></td>
                        <td><span class="sku-chip"><?= e($b['label'] ?: 'Bulk') ?></span></td>
                        <td class="cell-num"><?= format_qty($b['min_qty']) ?>+</td>
                        <td class="cell-num cell-primary"><?= $b['unit_price'] !== null ? format_money($b['unit_price']) : format_qty($b['discount_percent']) . '% off' ?></td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php endif; ?>
    </section>
</div>

<?php include __DIR__ . '/../../includes/footer.php'; ?>
