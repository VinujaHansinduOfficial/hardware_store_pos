<?php
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/helpers.php';

use App\Core\Auth;

Auth::requirePermission($pdo, 'inventory.manage');

$rows = $pdo->query("
    SELECT p.*,
           s.name AS supplier_name,
           c.name AS category_name,
           COALESCE(u.short_name, 'pcs') AS unit_short
    FROM products p
    LEFT JOIN suppliers s ON s.id = p.supplier_id
    LEFT JOIN categories c ON c.id = p.category_id
    LEFT JOIN units u ON u.id = p.unit_id
    WHERE p.is_active = 1 AND p.stock_qty <= p.reorder_level
    ORDER BY (p.stock_qty <= 0) DESC, (p.stock_qty / GREATEST(p.reorder_level, 1)) ASC, p.name ASC
")->fetchAll();

$outCount = count(array_filter($rows, fn($r) => (float)$r['stock_qty'] <= 0));
$lowCount = count($rows) - $outCount;

// Group suppliers that have low-stock items for 1-click PO generation
$suppliersWithAlerts = [];
foreach ($rows as $r) {
    if (!empty($r['supplier_id'])) {
        $sid = (int)$r['supplier_id'];
        if (!isset($suppliersWithAlerts[$sid])) {
            $suppliersWithAlerts[$sid] = ['name' => $r['supplier_name'], 'count' => 0];
        }
        $suppliersWithAlerts[$sid]['count']++;
    }
}

$pageTitle = page_title('Low-Stock Notifications');
include __DIR__ . '/../../includes/header.php';
include __DIR__ . '/../../includes/navbar.php';
?>

<div class="page-head">
    <div>
        <h1 class="page-head__title">Low-Stock Notifications &amp; Reorder Center</h1>
        <p class="page-head__sub">Items at or below their configured reorder threshold with 1-click Purchase Order generation</p>
    </div>
    <div class="page-head__actions">
        <a href="stock_in.php" class="btn btn-outline-secondary btn-sm">Manual Stock In</a>
        <a href="<?= BASE_URL ?>/modules/purchases/purchase_order.php" class="btn btn-primary btn-sm">+ New Purchase Order</a>
    </div>
</div>

<section class="kpi-grid">
    <div class="kpi-card kpi-card--danger">
        <div>
            <div class="kpi-card__label">Out of Stock</div>
            <div class="kpi-card__value" style="color:var(--danger);"><?= $outCount ?></div>
            <div class="kpi-card__meta">Zero units available at POS</div>
        </div>
    </div>
    <div class="kpi-card kpi-card--warning">
        <div>
            <div class="kpi-card__label">Low Stock Warnings</div>
            <div class="kpi-card__value" style="color:var(--warning);"><?= $lowCount ?></div>
            <div class="kpi-card__meta">At or below reorder threshold</div>
        </div>
    </div>
    <div class="kpi-card kpi-card--info">
        <div>
            <div class="kpi-card__label">Total Alerts</div>
            <div class="kpi-card__value"><?= count($rows) ?></div>
            <div class="kpi-card__meta"><?= count($suppliersWithAlerts) ?> linked supplier<?= count($suppliersWithAlerts) === 1 ? '' : 's' ?></div>
        </div>
    </div>
</section>

<?php if (!empty($suppliersWithAlerts)): ?>
<section class="card" style="margin-block-end:18px;">
    <div class="card-header"><h2 class="card-header__title">1-Click Supplier Reorder PO</h2></div>
    <div class="card-body" style="display:flex;gap:8px;flex-wrap:wrap;">
        <?php foreach ($suppliersWithAlerts as $sid => $info): ?>
        <a href="<?= BASE_URL ?>/modules/purchases/purchase_order.php?supplier_id=<?= $sid ?>&low_stock=1" class="btn btn-sm btn-dark">
            Order <?= $info['count'] ?> item<?= $info['count'] === 1 ? '' : 's' ?> from <?= e($info['name']) ?> →
        </a>
        <?php endforeach; ?>
    </div>
</section>
<?php endif; ?>

<section class="card">
    <?php if (empty($rows)): ?>
    <div class="empty-state">
        <div class="empty-state__title">All inventory levels are healthy!</div>
        <div class="empty-state__desc">Every active product is currently above its low-stock reorder level.</div>
    </div>
    <?php else: ?>
    <div class="table-responsive" tabindex="0" role="region" aria-label="Low stock alerts">
        <table class="table table-stack">
            <thead>
                <tr>
                    <th>Product</th>
                    <th>Supplier</th>
                    <th>Current Stock</th>
                    <th style="text-align:end;">Reorder At</th>
                    <th style="text-align:end;">Suggested Order</th>
                    <th>Actions</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($rows as $r):
                    $suggested = max(5, ceil(((float)$r['reorder_level'] * 2) - (float)$r['stock_qty']));
                ?>
                <tr>
                    <td data-label="Product">
                        <div class="cell-primary"><?= e($r['name']) ?></div>
                        <div class="cell-sub mono"><?= $r['sku'] ? e($r['sku']) . ' · ' : '' ?><?= e($r['category_name'] ?: 'Uncategorized') ?></div>
                    </td>
                    <td data-label="Supplier"><?= $r['supplier_name'] ? e($r['supplier_name']) : '<span style="color:var(--muted);">No supplier</span>' ?></td>
                    <td data-label="Current"><?= stock_badge($r['stock_qty'], $r['reorder_level']) ?></td>
                    <td data-label="Reorder At" class="cell-num"><?= format_qty($r['reorder_level']) ?> <?= e($r['unit_short']) ?></td>
                    <td data-label="Suggested" class="cell-num cell-primary" style="color:var(--primary);">+<?= format_qty($suggested) ?> <?= e($r['unit_short']) ?></td>
                    <td data-label="Actions">
                        <div class="module-actions">
                            <?php if (!empty($r['supplier_id'])): ?>
                            <a href="<?= BASE_URL ?>/modules/purchases/purchase_order.php?supplier_id=<?= (int)$r['supplier_id'] ?>&low_stock=1" class="btn btn-sm btn-primary">Create PO</a>
                            <?php endif; ?>
                            <a href="<?= BASE_URL ?>/modules/products/edit.php?id=<?= (int)$r['id'] ?>" class="btn btn-sm btn-outline-secondary">Edit</a>
                        </div>
                    </td>
                </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <?php endif; ?>
</section>

<?php include __DIR__ . '/../../includes/footer.php'; ?>
