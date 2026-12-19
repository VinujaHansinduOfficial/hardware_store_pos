<?php
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/helpers.php';

use App\Core\Auth;
use App\Core\TenantScope;

Auth::requirePermission($pdo, 'purchases.manage');
$tenantId = TenantScope::id($pdo);

// 1. Historical supplier unit-price comparison per product
$compStmt = $pdo->prepare("
    SELECT
        p.id AS product_id,
        p.name AS product_name,
        p.sku,
        p.stock_qty,
        p.reorder_level,
        s.id AS supplier_id,
        s.name AS supplier_name,
        MIN(pi.unit_cost) AS min_cost,
        AVG(pi.unit_cost) AS avg_cost,
        MAX(pi.unit_cost) AS max_cost,
        COUNT(pi.id) AS orders_count,
        MAX(po.purchase_date) AS last_order_date
    FROM purchase_items pi
    JOIN purchases po ON po.id = pi.purchase_id
    JOIN products p ON p.id = pi.product_id
    JOIN suppliers s ON s.id = po.supplier_id
    WHERE p.tenant_id = ? AND po.tenant_id = ?
    GROUP BY p.id, p.name, p.sku, p.stock_qty, p.reorder_level, s.id, s.name
    ORDER BY p.name ASC, min_cost ASC
");
$compStmt->execute([$tenantId, $tenantId]);
$compRows = $compStmt->fetchAll();

// Determine cheapest supplier per product
$bestSupplierByProduct = [];
foreach ($compRows as $cr) {
    $pid = (int)$cr['product_id'];
    if (!isset($bestSupplierByProduct[$pid]) || (float)$cr['min_cost'] < (float)$bestSupplierByProduct[$pid]['min_cost']) {
        $bestSupplierByProduct[$pid] = $cr;
    }
}

// 2. Low-stock auto-reorder suggestions paired with cheapest / default supplier
$lowStmt = $pdo->prepare("
    SELECT p.id, p.name, p.sku, p.cost_price, p.stock_qty, p.reorder_level,
           p.supplier_id AS default_supplier_id,
           s.name AS default_supplier_name,
           COALESCE(u.short_name, 'pcs') AS unit_short
    FROM products p
    LEFT JOIN suppliers s ON s.id = p.supplier_id
    LEFT JOIN units u ON u.id = p.unit_id
    WHERE p.is_active = 1 AND p.tenant_id = ? AND p.stock_qty <= p.reorder_level
    ORDER BY (p.stock_qty - p.reorder_level) ASC, p.name ASC
");
$lowStmt->execute([$tenantId]);
$lowItems = $lowStmt->fetchAll();

$suggestions = [];
$totalEstBudget = 0.0;
foreach ($lowItems as $item) {
    $pid = (int)$item['id'];
    $targetStock = max(10.0, (float)$item['reorder_level'] * 2.5);
    $suggestedQty = max(1, (int)ceil($targetStock - max(0.0, (float)$item['stock_qty'])));
    $best = $bestSupplierByProduct[$pid] ?? null;

    $recSupplierId   = $best ? (int)$best['supplier_id'] : (int)($item['default_supplier_id'] ?? 0);
    $recSupplierName = $best ? $best['supplier_name'] : ($item['default_supplier_name'] ?: 'Unassigned');
    $recUnitCost     = $best ? (float)$best['min_cost'] : (float)$item['cost_price'];
    $estCost         = round($suggestedQty * $recUnitCost, 2);
    $totalEstBudget += $estCost;

    $suggestions[] = [
        'product_id'     => $pid,
        'name'           => $item['name'],
        'sku'            => $item['sku'],
        'unit_short'     => $item['unit_short'],
        'stock_qty'      => (float)$item['stock_qty'],
        'reorder_level'  => (float)$item['reorder_level'],
        'suggested_qty'  => $suggestedQty,
        'supplier_id'    => $recSupplierId,
        'supplier_name'  => $recSupplierName,
        'unit_cost'      => $recUnitCost,
        'est_total'      => $estCost,
        'price_source'   => $best ? 'Best PO history' : 'Catalog cost',
    ];
}

$pageTitle = page_title('Supplier Price Comparison & Auto-Reorder');
include __DIR__ . '/../../includes/header.php';
include __DIR__ . '/../../includes/navbar.php';
?>

<div class="page-head">
    <div>
        <h1 class="page-head__title">Supplier Price Comparison &amp; Auto-Reorder</h1>
        <p class="page-head__sub">Compare vendor unit costs from purchase history and generate optimal low-stock reorders</p>
    </div>
    <div class="page-head__actions">
        <a href="orders.php" class="btn btn-outline-secondary btn-sm">← Purchase Orders</a>
        <a href="purchase_order.php" class="btn btn-primary btn-sm">+ Create Purchase Order</a>
    </div>
</div>

<section class="kpi-grid">
    <div class="kpi-card kpi-card--danger">
        <div>
            <div class="kpi-card__label">Items Needing Reorder</div>
            <div class="kpi-card__value" style="color:var(--danger);"><?= count($suggestions) ?></div>
            <div class="kpi-card__meta">At or below reorder threshold</div>
        </div>
    </div>
    <div class="kpi-card kpi-card--primary">
        <div>
            <div class="kpi-card__label">Estimated Reorder Budget</div>
            <div class="kpi-card__value" style="color:var(--primary);"><?= format_money($totalEstBudget) ?></div>
            <div class="kpi-card__meta">Using lowest known supplier cost</div>
        </div>
    </div>
    <div class="kpi-card kpi-card--info">
        <div>
            <div class="kpi-card__label">Tracked Supplier Quotes</div>
            <div class="kpi-card__value"><?= count($compRows) ?></div>
            <div class="kpi-card__meta">Product-vendor price benchmarks</div>
        </div>
    </div>
</section>

<!-- Auto-Reorder Suggestions -->
<section class="card" style="margin-block-end:20px;">
    <div class="card-header">
        <h2 class="card-header__title">Auto-Reorder Suggestions (Low Stock)</h2>
        <span class="toolbar-meta"><?= count($suggestions) ?> items</span>
    </div>
    <?php if (empty($suggestions)): ?>
    <div class="empty-state">
        <div class="empty-state__title">Inventory levels are healthy</div>
        <div class="empty-state__desc">All active products are currently above their configured low-stock thresholds.</div>
    </div>
    <?php else: ?>
    <div class="table-responsive" tabindex="0" role="region" aria-label="Auto-reorder suggestions">
        <table class="table table-stack">
            <thead>
                <tr>
                    <th>Product</th>
                    <th style="text-align:end;">On Hand / Min</th>
                    <th style="text-align:end;">Suggested Qty</th>
                    <th>Recommended Supplier</th>
                    <th style="text-align:end;">Best Unit Cost</th>
                    <th style="text-align:end;">Est. PO Total</th>
                    <th>Action</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($suggestions as $sg): ?>
                <tr>
                    <td data-label="Product">
                        <div class="cell-primary"><?= e($sg['name']) ?></div>
                        <?php if ($sg['sku']): ?><div class="cell-sub mono"><?= e($sg['sku']) ?></div><?php endif; ?>
                    </td>
                    <td data-label="Stock" class="cell-num">
                        <span style="color:var(--danger);font-weight:700;"><?= format_qty($sg['stock_qty']) ?></span> / <?= format_qty($sg['reorder_level']) ?> <?= e($sg['unit_short']) ?>
                    </td>
                    <td data-label="Suggested Qty" class="cell-num cell-primary"><?= $sg['suggested_qty'] ?> <?= e($sg['unit_short']) ?></td>
                    <td data-label="Supplier">
                        <div class="cell-primary"><?= e($sg['supplier_name']) ?></div>
                        <div class="cell-sub"><?= e($sg['price_source']) ?></div>
                    </td>
                    <td data-label="Best Cost" class="cell-num"><?= format_money($sg['unit_cost']) ?></td>
                    <td data-label="Est. Total" class="cell-num cell-primary"><?= format_money($sg['est_total']) ?></td>
                    <td data-label="Action">
                        <a href="purchase_order.php<?= $sg['supplier_id'] ? '?supplier_id=' . (int)$sg['supplier_id'] : '' ?>" class="btn btn-sm btn-primary">Order Now</a>
                    </td>
                </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <?php endif; ?>
</section>

<!-- Supplier Cost Comparison Matrix -->
<section class="card">
    <div class="card-header">
        <h2 class="card-header__title">Supplier Price Comparison Matrix</h2>
        <span class="toolbar-meta">Sorted by lowest unit cost</span>
    </div>
    <?php if (empty($compRows)): ?>
    <div class="empty-state">
        <div class="empty-state__title">No purchase history yet</div>
        <div class="empty-state__desc">Once purchase orders are placed across suppliers, unit cost comparisons will appear here automatically.</div>
    </div>
    <?php else: ?>
    <div class="table-responsive" tabindex="0" role="region" aria-label="Supplier price comparison">
        <table class="table table-stack">
            <thead>
                <tr>
                    <th>Product</th>
                    <th>Supplier</th>
                    <th style="text-align:end;">Lowest Cost</th>
                    <th style="text-align:end;">Avg Cost</th>
                    <th style="text-align:end;">Highest Cost</th>
                    <th style="text-align:center;">Orders</th>
                    <th>Last Ordered</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($compRows as $cr):
                    $isBest = isset($bestSupplierByProduct[(int)$cr['product_id']])
                        && (int)$bestSupplierByProduct[(int)$cr['product_id']]['supplier_id'] === (int)$cr['supplier_id'];
                ?>
                <tr>
                    <td data-label="Product">
                        <div class="cell-primary"><?= e($cr['product_name']) ?></div>
                        <?php if ($cr['sku']): ?><div class="cell-sub mono"><?= e($cr['sku']) ?></div><?php endif; ?>
                    </td>
                    <td data-label="Supplier">
                        <div class="cell-primary">
                            <?= e($cr['supplier_name']) ?>
                            <?php if ($isBest): ?><span class="status-badge status-badge--success" style="margin-inline-start:6px;">Best Price</span><?php endif; ?>
                        </div>
                    </td>
                    <td data-label="Lowest" class="cell-num" style="color:var(--success);font-weight:700;"><?= format_money($cr['min_cost']) ?></td>
                    <td data-label="Average" class="cell-num"><?= format_money($cr['avg_cost']) ?></td>
                    <td data-label="Highest" class="cell-num" style="color:var(--muted);"><?= format_money($cr['max_cost']) ?></td>
                    <td data-label="Orders" style="text-align:center;" class="mono"><?= (int)$cr['orders_count'] ?></td>
                    <td data-label="Last Order" class="mono" style="font-size:0.8rem;color:var(--muted);"><?= date('d M Y', strtotime($cr['last_order_date'])) ?></td>
                </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <?php endif; ?>
</section>

<?php include __DIR__ . '/../../includes/footer.php'; ?>
