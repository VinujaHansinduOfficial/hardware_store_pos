<?php
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/helpers.php';

use App\Core\Auth;
use App\Core\TenantScope;

Auth::requirePermission($pdo, 'reports.view');
$tenantId = TenantScope::id($pdo);

$filter = $_GET['filter'] ?? 'all';

$rStmt = $pdo->prepare("
    SELECT p.*,
           COALESCE(c.name, 'Uncategorized') AS category_name,
           COALESCE(u.short_name, 'pcs') AS unit_short,
           COALESCE((
               SELECT SUM(COALESCE(si.base_qty, si.qty))
               FROM sale_items si
               JOIN sales s ON s.id = si.sale_id
               WHERE si.product_id = p.id
                 AND s.tenant_id = ?
                 AND s.status NOT IN ('voided', 'refunded')
                 AND s.sale_date >= DATE_SUB(NOW(), INTERVAL 30 DAY)
           ), 0) AS sold_30d
    FROM products p
    LEFT JOIN categories c ON c.id = p.category_id
    LEFT JOIN units u ON u.id = p.unit_id
    WHERE p.is_active = 1 AND p.tenant_id = ?
    ORDER BY p.stock_qty ASC, p.name ASC
");
$rStmt->execute([$tenantId, $tenantId]);
$rows = $rStmt->fetchAll();

// CSV Export
if (isset($_GET['export']) && $_GET['export'] === 'csv') {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="inventory_valuation_' . date('Y-m-d') . '.csv"');
    $out = fopen('php://output', 'w');
    fputcsv($out, ['ID', 'Product', 'SKU', 'Category', 'Stock Qty', 'Unit', 'Reorder Level', 'Cost Price', 'Selling Price', 'Cost Valuation', 'Retail Valuation', 'Gross Margin %', 'Sold (30d)']);
    foreach ($rows as $r) {
        $sell = (float)$r['selling_price'];
        $cost = (float)$r['cost_price'];
        $mPct = $sell > 0 ? round((($sell - $cost) / $sell) * 100, 1) : 0.0;
        fputcsv($out, [
            $r['id'], $r['name'], $r['sku'], $r['category_name'], $r['stock_qty'], $r['unit_short'],
            $r['reorder_level'], $r['cost_price'], $r['selling_price'],
            round(max(0, (float)$r['stock_qty']) * $cost, 2),
            round(max(0, (float)$r['stock_qty']) * $sell, 2),
            $mPct,
            $r['sold_30d']
        ]);
    }
    fclose($out);
    exit;
}

$totalCostVal   = 0.0;
$totalRetailVal = 0.0;
$outCount       = 0;
$lowCount       = 0;
$slowCount      = 0;
$catVal         = [];

foreach ($rows as $r) {
    $q = max(0.0, (float)$r['stock_qty']);
    $cv = $q * (float)$r['cost_price'];
    $rv = $q * (float)$r['selling_price'];
    $totalCostVal   += $cv;
    $totalRetailVal += $rv;
    $catVal[$r['category_name']] = ($catVal[$r['category_name']] ?? 0) + $cv;

    if ($q <= 0) $outCount++;
    elseif ($q <= (float)($r['reorder_level'] ?? 5)) $lowCount++;
    if ($q > 0 && (float)$r['sold_30d'] <= 0) $slowCount++;
}
arsort($catVal);

$filtered = array_filter($rows, function ($r) use ($filter) {
    $q = (float)$r['stock_qty'];
    $rl = (float)($r['reorder_level'] ?? 5);
    return match ($filter) {
        'out'  => $q <= 0,
        'low'  => $q > 0 && $q <= $rl,
        'slow' => $q > 0 && (float)$r['sold_30d'] <= 0,
        default => true,
    };
});

$pageTitle = page_title('Advanced Inventory Report');
include __DIR__ . '/../../includes/header.php';
include __DIR__ . '/../../includes/navbar.php';
?>
<script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.4/dist/chart.umd.min.js"></script>

<div class="page-head">
    <div>
        <h1 class="page-head__title">Advanced Inventory &amp; Valuation Report</h1>
        <p class="page-head__sub">Stock cost valuation, retail potential, fast-moving velocity, and dead-stock detection</p>
    </div>
    <div class="page-head__actions no-print">
        <a href="?export=csv" class="btn btn-outline-secondary btn-sm">Export CSV</a>
        <button type="button" class="btn btn-dark btn-sm" onclick="window.print()">Print / PDF</button>
        <a href="<?= BASE_URL ?>/modules/inventory/low_stock.php" class="btn btn-primary btn-sm">Low-Stock Reorder Center</a>
    </div>
</div>

<?php include __DIR__ . '/_nav.php'; ?>

<section class="kpi-grid">
    <div class="kpi-card kpi-card--primary">
        <div>
            <div class="kpi-card__label">Inventory Cost Value</div>
            <div class="kpi-card__value" style="color:var(--primary);"><?= format_money($totalCostVal) ?></div>
            <div class="kpi-card__meta"><?= count($rows) ?> active SKUs</div>
        </div>
    </div>
    <div class="kpi-card kpi-card--success">
        <div>
            <div class="kpi-card__label">Retail Value Potential</div>
            <div class="kpi-card__value" style="color:var(--success);"><?= format_money($totalRetailVal) ?></div>
            <div class="kpi-card__meta">Est. profit: <?= format_money(max(0, $totalRetailVal - $totalCostVal)) ?> (<?= $totalRetailVal > 0 ? number_format((($totalRetailVal - $totalCostVal) / $totalRetailVal) * 100, 1) : '0.0' ?>%)</div>
        </div>
    </div>
    <div class="kpi-card kpi-card--danger">
        <div>
            <div class="kpi-card__label">Out / Low Stock</div>
            <div class="kpi-card__value" style="color:var(--danger);"><?= $outCount ?> / <?= $lowCount ?></div>
            <div class="kpi-card__meta">Out of stock / below threshold</div>
        </div>
    </div>
    <div class="kpi-card kpi-card--warning">
        <div>
            <div class="kpi-card__label">Slow-Moving (30d)</div>
            <div class="kpi-card__value"><?= $slowCount ?></div>
            <div class="kpi-card__meta">In-stock items with 0 sales in 30d</div>
        </div>
    </div>
</section>

<?php if (!empty($catVal)): ?>
<section class="card" style="margin-block-end:18px;">
    <div class="card-header"><h2 class="card-header__title">Stock Cost Valuation by Category</h2></div>
    <div class="card-body" style="height:220px;"><canvas id="stockCatChart"></canvas></div>
</section>
<?php endif; ?>

<section class="card">
    <div class="table-toolbar">
        <div class="search-field">
            <svg class="search-field__icon" viewBox="0 0 20 20" fill="currentColor" aria-hidden="true"><path fill-rule="evenodd" d="M8 4a4 4 0 100 8 4 4 0 000-8zM2 8a6 6 0 1110.89 3.476l4.817 4.817a1 1 0 01-1.414 1.414l-4.816-4.816A6 6 0 012 8z" clip-rule="evenodd"/></svg>
            <input type="search" class="form-control" placeholder="Search product, SKU, or category…" data-table-search="invRepTable" data-count-target="invRepCount">
        </div>
        <div style="display:flex;gap:6px;flex-wrap:wrap;align-items:center;">
            <?php foreach (['all' => 'All', 'out' => "Out ({$outCount})", 'low' => "Low ({$lowCount})", 'slow' => "Slow 30d ({$slowCount})"] as $k => $lbl): ?>
            <a href="?filter=<?= $k ?>" class="btn btn-sm <?= $filter === $k ? 'btn-dark' : 'btn-outline-secondary' ?>"><?= $lbl ?></a>
            <?php endforeach; ?>
            <span class="toolbar-meta" id="invRepCount"><?= count($filtered) ?> items</span>
        </div>
    </div>

    <div class="table-responsive" tabindex="0" role="region" aria-label="Inventory valuation table">
        <table class="table table-stack" id="invRepTable">
            <thead>
                <tr>
                    <th>Product</th>
                    <th>Category</th>
                    <th>Stock Status</th>
                    <th style="text-align:end;">Sold (30d)</th>
                    <th style="text-align:end;">Cost Value</th>
                    <th style="text-align:end;">Retail Value</th>
                    <th style="text-align:end;">Margin</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($filtered as $r):
                    $q = max(0.0, (float)$r['stock_qty']);
                    $sell = (float)$r['selling_price'];
                    $cost = (float)$r['cost_price'];
                    $mPct = $sell > 0 ? round((($sell - $cost) / $sell) * 100, 1) : 0.0;
                ?>
                <tr data-search-row>
                    <td data-label="Product">
                        <div class="cell-primary"><?= e($r['name']) ?></div>
                        <?php if ($r['sku']): ?><div class="cell-sub mono"><?= e($r['sku']) ?></div><?php endif; ?>
                    </td>
                    <td data-label="Category"><span class="sku-chip"><?= e($r['category_name']) ?></span></td>
                    <td data-label="Stock"><?= stock_badge($r['stock_qty'], $r['reorder_level'] ?? 5) ?></td>
                    <td data-label="Sold 30d" class="cell-num"><?= format_qty($r['sold_30d']) ?> <?= e($r['unit_short']) ?></td>
                    <td data-label="Cost Value" class="cell-num"><?= format_money($q * $cost) ?></td>
                    <td data-label="Retail Value" class="cell-num cell-primary"><?= format_money($q * $sell) ?></td>
                    <td data-label="Margin" class="cell-num mono" style="color:<?= $mPct >= 20 ? 'var(--success)' : ($mPct >= 10 ? 'var(--primary)' : 'var(--danger)') ?>;font-weight:700;"><?= number_format($mPct, 1) ?>%</td>
                </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</section>

<?php if (!empty($catVal)): ?>
<script>
new Chart(document.getElementById('stockCatChart'), {
    type: 'bar',
    data: {
        labels: <?= json_encode(array_keys($catVal)) ?>,
        datasets: [{ label: 'Cost Value (<?= CURRENCY ?>)', data: <?= json_encode(array_map(fn($v) => round($v, 2), array_values($catVal))) ?>, backgroundColor: '#1d5bbf', borderRadius: 6 }]
    },
    options: { responsive: true, maintainAspectRatio: false, plugins: { legend: { display: false } }, scales: { y: { beginAtZero: true } } }
});
</script>
<?php endif; ?>

<?php include __DIR__ . '/../../includes/footer.php'; ?>
