<?php
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/helpers.php';

use App\Core\Auth;
use App\Core\TenantScope;

Auth::requirePermission($pdo, 'products.manage');
$tenantId = TenantScope::id($pdo);

$pageTitle = page_title('Products');
$stmt = $pdo->prepare("
    SELECT p.*,
           c.name  AS category_name,
           sc.name AS subcategory_name,
           b.name  AS brand_name,
           s.name  AS supplier_name,
           COALESCE(u.short_name, 'pcs') AS unit_short,
           (SELECT COUNT(*) FROM product_units pu WHERE pu.product_id = p.id) AS extra_units
    FROM products p
    LEFT JOIN categories c     ON c.id = p.category_id
    LEFT JOIN subcategories sc ON sc.id = p.subcategory_id
    LEFT JOIN brands b         ON b.id = p.brand_id
    LEFT JOIN suppliers s      ON s.id = p.supplier_id
    LEFT JOIN units u          ON u.id = p.unit_id
    WHERE p.tenant_id = ?
    ORDER BY p.id DESC
");
$stmt->execute([$tenantId]);
$rows = $stmt->fetchAll();

$totalCount = count($rows);

include __DIR__ . '/../../includes/header.php';
include __DIR__ . '/../../includes/navbar.php';
?>

<div class="page-head">
    <div>
        <h1 class="page-head__title">Products &amp; Catalog</h1>
        <p class="page-head__sub">Manage SKUs, barcodes, measurement units, pricing, and stock levels</p>
    </div>
    <div class="page-head__actions">
        <a href="<?= BASE_URL ?>/modules/categories/index.php" class="btn btn-outline-secondary btn-sm">Categories</a>
        <a href="<?= BASE_URL ?>/modules/subcategories/index.php" class="btn btn-outline-secondary btn-sm">Subcategories</a>
        <a href="<?= BASE_URL ?>/modules/brands/index.php" class="btn btn-outline-secondary btn-sm">Brands</a>
        <a href="<?= BASE_URL ?>/modules/units/index.php" class="btn btn-outline-secondary btn-sm">Units</a>
        <a href="<?= BASE_URL ?>/modules/pricing/bulk_rules.php" class="btn btn-outline-secondary btn-sm">Bulk Pricing</a>
        <a href="<?= BASE_URL ?>/modules/pricing/promotions.php" class="btn btn-outline-secondary btn-sm">Promotions &amp; Contracts</a>
        <a href="import.php" class="btn btn-outline-secondary btn-sm">Import CSV</a>
        <a href="export.php" class="btn btn-outline-secondary btn-sm">Export CSV</a>
        <a href="barcode_labels.php" class="btn btn-outline-secondary btn-sm">Barcode Labels</a>
        <a href="shelf_tags.php" class="btn btn-outline-secondary btn-sm">Shelf Tags</a>
        <a href="add.php" class="btn btn-primary">
            <svg viewBox="0 0 20 20" fill="currentColor" aria-hidden="true"><path fill-rule="evenodd" d="M10 3a1 1 0 011 1v5h5a1 1 0 110 2h-5v5a1 1 0 11-2 0v-5H4a1 1 0 110-2h5V4a1 1 0 011-1z" clip-rule="evenodd"/></svg>
            Add Product
        </a>
    </div>
</div>

<section class="card" aria-labelledby="productsTableTitle">
    <div class="table-toolbar">
        <div class="search-field">
            <svg class="search-field__icon" viewBox="0 0 20 20" fill="currentColor" aria-hidden="true"><path fill-rule="evenodd" d="M8 4a4 4 0 100 8 4 4 0 000-8zM2 8a6 6 0 1110.89 3.476l4.817 4.817a1 1 0 01-1.414 1.414l-4.816-4.816A6 6 0 012 8z" clip-rule="evenodd"/></svg>
            <input type="search" class="form-control" placeholder="Filter by name, SKU, barcode, category, or supplier…" data-table-search="productsTable" data-count-target="productsCount" aria-label="Filter products">
        </div>
        <span class="toolbar-meta" id="productsCount"><?= $totalCount ?> of <?= $totalCount ?></span>
    </div>

    <?php if (empty($rows)): ?>
    <div class="empty-state">
        <div class="empty-state__icon" aria-hidden="true">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M21 16V8a2 2 0 00-1-1.73l-7-4a2 2 0 00-2 0l-7 4A2 2 0 003 8v8a2 2 0 001 1.73l7 4a2 2 0 002 0l7-4A2 2 0 0021 16z"/></svg>
        </div>
        <div class="empty-state__title">No products yet</div>
        <div class="empty-state__desc">Add your first hardware item or import products from CSV.</div>
        <a href="add.php" class="btn btn-primary btn-sm">Add First Product</a>
    </div>
    <?php else: ?>
    <div class="table-responsive" tabindex="0" role="region" aria-label="Products catalog">
        <table class="table table-stack" id="productsTable">
            <caption id="productsTableTitle" class="visually-hidden">Products catalog</caption>
            <thead>
                <tr>
                    <th>ID</th>
                    <th>Product &amp; Codes</th>
                    <th>Category</th>
                    <th>Unit</th>
                    <th style="text-align:end;">Cost</th>
                    <th style="text-align:end;">Selling Price</th>
                    <th>Stock</th>
                    <th>Status</th>
                    <th>Actions</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($rows as $row): ?>
                <tr data-search-row>
                    <td data-label="ID" class="mono" style="color:var(--muted);">#<?= (int)$row['id'] ?></td>
                    <td data-label="Product">
                        <div style="display:flex;align-items:center;gap:10px;">
                            <?php if (!empty($row['image_path'])): ?>
                            <img src="<?= BASE_URL . '/' . e($row['image_path']) ?>" alt="" style="width:36px;height:36px;object-fit:cover;border-radius:6px;border:1px solid var(--border);flex-shrink:0;">
                            <?php endif; ?>
                            <div>
                                <div class="cell-primary"><?= e($row['name'] ?? '') ?></div>
                                <div class="cell-sub" style="display:flex;gap:6px;flex-wrap:wrap;">
                                    <?php if (!empty($row['brand_name'])): ?><span class="sku-chip" style="background:var(--info-bg);color:var(--info);"><?= e($row['brand_name']) ?></span><?php endif; ?>
                                    <?php if (!empty($row['sku'])): ?><span class="sku-chip">SKU: <?= e($row['sku']) ?></span><?php endif; ?>
                                    <?php if (!empty($row['barcode'])): ?><span class="sku-chip">BC: <?= e($row['barcode']) ?></span><?php endif; ?>
                                </div>
                            </div>
                        </div>
                    </td>
                    <td data-label="Category">
                        <?php if (!empty($row['category_name'])): ?>
                            <div class="cell-primary" style="font-weight:500;"><?= e($row['category_name']) ?></div>
                            <?php if (!empty($row['subcategory_name'])): ?>
                            <div class="cell-sub"><?= e($row['subcategory_name']) ?></div>
                            <?php endif; ?>
                        <?php else: ?>
                            <span style="color:var(--muted);">—</span>
                        <?php endif; ?>
                    </td>
                    <td data-label="Unit">
                        <span class="sku-chip"><?= e($row['unit_short']) ?></span>
                        <?php if ((int)$row['extra_units'] > 0): ?>
                        <div class="cell-sub">+<?= (int)$row['extra_units'] ?> pack<?= (int)$row['extra_units'] === 1 ? '' : 's' ?></div>
                        <?php endif; ?>
                    </td>
                    <td data-label="Cost" class="cell-num" style="color:var(--muted);"><?= format_money($row['cost_price'] ?? 0) ?></td>
                    <td data-label="Selling Price" class="cell-num cell-primary"><?= format_money($row['selling_price'] ?? 0) ?></td>
                    <td data-label="Stock">
                        <?= stock_badge($row['stock_qty'] ?? 0, $row['reorder_level'] ?? 5) ?>
                    </td>
                    <td data-label="Status"><?= active_badge($row['is_active'] ?? 1) ?></td>
                    <td data-label="Actions">
                        <div class="module-actions">
                            <a class="btn btn-sm btn-warning" href="edit.php?id=<?= (int)$row['id'] ?>">Edit</a>
                            <a class="btn btn-sm btn-outline-secondary" href="barcode_labels.php?id=<?= (int)$row['id'] ?>" title="Print barcode">Barcode</a>
                            <?= post_action_btn('deactivate.php', ['id' => (int)$row['id']], 'Toggle', 'btn btn-sm btn-secondary') ?>
                        </div>
                    </td>
                </tr>
                <?php endforeach; ?>
                <tr data-empty-filter hidden>
                    <td colspan="9" style="text-align:center;padding:32px;color:var(--muted);">No products match your filter.</td>
                </tr>
            </tbody>
        </table>
    </div>
    <?php endif; ?>
</section>

<?php include __DIR__ . '/../../includes/footer.php'; ?>
