<?php
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/helpers.php';

use App\Core\Auth;
use App\Core\TenantScope;

Auth::requirePermission($pdo, 'reports.centralized');
$tenantId = TenantScope::id($pdo);

$from = $_GET['from'] ?? date('Y-m-01');
$to   = $_GET['to']   ?? date('Y-m-d');
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $from)) $from = date('Y-m-01');
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $to))   $to   = date('Y-m-d');

// 1. Branch-by-Branch Sales, COGS, Gross Profit & Tender Splits
$brStmt = $pdo->prepare("
    SELECT b.id, b.code, b.name, b.is_active,
           COUNT(DISTINCT CASE WHEN s.status NOT IN ('voided', 'refunded') THEN s.id END) AS sale_count,
           COALESCE(SUM(CASE WHEN s.status NOT IN ('voided', 'refunded') THEN s.net_amount ELSE 0 END), 0) AS net_revenue,
           COALESCE(SUM(CASE WHEN s.status NOT IN ('voided', 'refunded') THEN s.tax_amount ELSE 0 END), 0) AS tax_collected,
           COALESCE(SUM(CASE WHEN s.status NOT IN ('voided', 'refunded') THEN s.paid_amount ELSE 0 END), 0) AS cash_and_card_collected,
           COALESCE(SUM(CASE WHEN s.status NOT IN ('voided', 'refunded') THEN s.balance_due ELSE 0 END), 0) AS credit_billed
    FROM branches b
    LEFT JOIN sales s
           ON s.branch_id = b.id
          AND s.tenant_id = ?
          AND DATE(s.sale_date) BETWEEN ? AND ?
    WHERE b.tenant_id = ?
    GROUP BY b.id, b.code, b.name, b.is_active
    ORDER BY net_revenue DESC, b.id ASC
");
$brStmt->execute([$tenantId, $from, $to, $tenantId]);
$branches = $brStmt->fetchAll();

// COGS per branch
$cogsMap = [];
$cStmt = $pdo->prepare("
    SELECT s.branch_id,
           COALESCE(SUM(COALESCE(si.base_qty, si.qty) * p.cost_price), 0) AS cogs
    FROM sale_items si
    JOIN sales s ON s.id = si.sale_id
    JOIN products p ON p.id = si.product_id
    WHERE s.tenant_id = ?
      AND s.status NOT IN ('voided', 'refunded')
      AND DATE(s.sale_date) BETWEEN ? AND ?
    GROUP BY s.branch_id
");
$cStmt->execute([$tenantId, $from, $to]);
foreach ($cStmt->fetchAll() as $cr) {
    $cogsMap[(int)$cr['branch_id']] = (float)$cr['cogs'];
}

$totalRevenue = 0.0;
$totalCogs    = 0.0;
$totalSales   = 0;
foreach ($branches as &$b) {
    $bid = (int)$b['id'];
    $rev = (float)$b['net_revenue'];
    $cg  = $cogsMap[$bid] ?? 0.0;
    $gp  = $rev - $cg;
    $b['cogs']         = $cg;
    $b['gross_profit'] = $gp;
    $b['margin_pct']   = $rev > 0 ? round(($gp / $rev) * 100, 1) : 0.0;
    $b['avg_basket']   = (int)$b['sale_count'] > 0 ? round($rev / (int)$b['sale_count'], 2) : 0.0;
    $totalRevenue += $rev;
    $totalCogs    += $cg;
    $totalSales   += (int)$b['sale_count'];
}
unset($b);

$totalGrossProfit = $totalRevenue - $totalCogs;
$overallMargin    = $totalRevenue > 0 ? round(($totalGrossProfit / $totalRevenue) * 100, 1) : 0.0;

// 2. Centralized Warehouse Stock Valuation
$whStmt = $pdo->prepare("
    SELECT w.id, w.code, w.name, b.name AS branch_name,
           COUNT(DISTINCT CASE WHEN ws.stock_qty > 0 THEN ws.product_id END) AS sku_count,
           COALESCE(SUM(GREATEST(0, ws.stock_qty)), 0) AS total_units,
           COALESCE(SUM(GREATEST(0, ws.stock_qty) * p.cost_price), 0) AS cost_value,
           COALESCE(SUM(GREATEST(0, ws.stock_qty) * p.selling_price), 0) AS retail_value
    FROM warehouses w
    JOIN branches b ON b.id = w.branch_id
    LEFT JOIN warehouse_stock ws ON ws.warehouse_id = w.id
    LEFT JOIN products p ON p.id = ws.product_id AND p.tenant_id = ?
    WHERE w.tenant_id = ? AND w.is_active = 1
    GROUP BY w.id, w.code, w.name, b.name
    ORDER BY cost_value DESC, w.id ASC
");
$whStmt->execute([$tenantId, $tenantId]);
$warehouses = $whStmt->fetchAll();

$totalWhCostVal = array_sum(array_column($warehouses, 'cost_value'));

// CSV Export
if (($_GET['export'] ?? '') === 'csv') {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="branch_consolidation_' . $from . '_to_' . $to . '.csv"');
    $out = fopen('php://output', 'w');
    fputcsv($out, ['Branch Code', 'Branch Name', 'Invoices', 'Net Revenue', 'Est. COGS', 'Gross Profit', 'Margin %', 'Avg Basket', 'Collected', 'Credit Billed']);
    foreach ($branches as $b) {
        fputcsv($out, [
            $b['code'],
            $b['name'],
            $b['sale_count'],
            number_format((float)$b['net_revenue'], 2, '.', ''),
            number_format((float)$b['cogs'], 2, '.', ''),
            number_format((float)$b['gross_profit'], 2, '.', ''),
            number_format((float)$b['margin_pct'], 1, '.', ''),
            number_format((float)$b['avg_basket'], 2, '.', ''),
            number_format((float)$b['cash_and_card_collected'], 2, '.', ''),
            number_format((float)$b['credit_billed'], 2, '.', ''),
        ]);
    }
    fclose($out);
    exit;
}

$pageTitle = page_title('Centralized Branch & Warehouse Report');
include __DIR__ . '/../../includes/header.php';
include __DIR__ . '/../../includes/navbar.php';
?>
<script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.4/dist/chart.umd.min.js"></script>

<div class="page-head">
    <div>
        <h1 class="page-head__title">Centralized HQ Reporting</h1>
        <p class="page-head__sub">Consolidated multi-branch revenue, gross margin comparison, and per-warehouse inventory valuation (<?= e($from) ?> to <?= e($to) ?>)</p>
    </div>
    <div class="page-head__actions no-print">
        <form method="get" style="display:flex;gap:6px;align-items:center;flex-wrap:wrap;">
            <input type="date" name="from" value="<?= e($from) ?>" class="form-control" style="height:34px;width:auto;">
            <span>to</span>
            <input type="date" name="to" value="<?= e($to) ?>" class="form-control" style="height:34px;width:auto;">
            <button type="submit" class="btn btn-primary btn-sm">Apply</button>
        </form>
        <a href="?from=<?= e($from) ?>&to=<?= e($to) ?>&export=csv" class="btn btn-outline-secondary btn-sm">Export CSV</a>
        <button type="button" class="btn btn-dark btn-sm" onclick="window.print()">Print / PDF</button>
    </div>
</div>

<?php include __DIR__ . '/_nav.php'; ?>

<section class="kpi-grid">
    <div class="kpi-card kpi-card--primary">
        <div>
            <div class="kpi-card__label">Consolidated Revenue</div>
            <div class="kpi-card__value" style="color:var(--primary);"><?= format_money($totalRevenue) ?></div>
            <div class="kpi-card__meta"><?= number_format($totalSales) ?> invoices across <?= count($branches) ?> branch<?= count($branches) === 1 ? '' : 'es' ?></div>
        </div>
    </div>
    <div class="kpi-card kpi-card--success">
        <div>
            <div class="kpi-card__label">Consolidated Gross Profit</div>
            <div class="kpi-card__value" style="color:var(--success);"><?= format_money($totalGrossProfit) ?></div>
            <div class="kpi-card__meta">Blended gross margin: <?= number_format($overallMargin, 1) ?>%</div>
        </div>
    </div>
    <div class="kpi-card kpi-card--info">
        <div>
            <div class="kpi-card__label">Network Stock Cost Value</div>
            <div class="kpi-card__value"><?= format_money($totalWhCostVal) ?></div>
            <div class="kpi-card__meta">Across <?= count($warehouses) ?> active warehouse<?= count($warehouses) === 1 ? '' : 's' ?></div>
        </div>
    </div>
</section>

<?php if (!empty($branches)): ?>
<section class="card" style="margin-block-end:20px;">
    <div class="card-header"><h2 class="card-header__title">Revenue vs Gross Profit by Branch</h2></div>
    <div class="card-body" style="height:250px;"><canvas id="branchCompChart"></canvas></div>
</section>
<?php endif; ?>

<!-- Branch Performance Matrix -->
<section class="card" style="margin-block-end:20px;">
    <div class="card-header">
        <h2 class="card-header__title">Branch Performance Comparison</h2>
        <span class="toolbar-meta"><?= count($branches) ?> locations</span>
    </div>
    <div class="table-responsive" tabindex="0" role="region" aria-label="Branch comparison table">
        <table class="table table-stack">
            <thead>
                <tr>
                    <th>Branch</th>
                    <th style="text-align:center;">Bills</th>
                    <th style="text-align:end;">Net Revenue</th>
                    <th style="text-align:end;">Gross Profit</th>
                    <th style="text-align:end;">Margin</th>
                    <th style="text-align:end;">Avg Basket</th>
                    <th style="text-align:end;">Credit Billed</th>
                    <th>Share</th>
                    <th class="no-print"></th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($branches as $b):
                    $share = $totalRevenue > 0 ? round(((float)$b['net_revenue'] / $totalRevenue) * 100, 1) : 0.0;
                ?>
                <tr>
                    <td data-label="Branch">
                        <div class="cell-primary"><?= e($b['name']) ?></div>
                        <div class="cell-sub mono"><?= e($b['code']) ?></div>
                    </td>
                    <td data-label="Bills" style="text-align:center;" class="mono"><?= (int)$b['sale_count'] ?></td>
                    <td data-label="Revenue" class="cell-num cell-primary"><?= format_money($b['net_revenue']) ?></td>
                    <td data-label="Profit" class="cell-num" style="color:var(--success);font-weight:700;"><?= format_money($b['gross_profit']) ?></td>
                    <td data-label="Margin" class="cell-num mono"><?= number_format((float)$b['margin_pct'], 1) ?>%</td>
                    <td data-label="Basket" class="cell-num"><?= format_money($b['avg_basket']) ?></td>
                    <td data-label="Credit" class="cell-num" style="color:var(--danger);"><?= format_money($b['credit_billed']) ?></td>
                    <td data-label="Share" class="mono" style="min-inline-size:90px;"><?= number_format($share, 1) ?>%</td>
                    <td class="no-print" style="text-align:end;">
                        <a href="profit_loss.php?from=<?= e($from) ?>&to=<?= e($to) ?>&branch_id=<?= (int)$b['id'] ?>" class="btn btn-sm btn-outline-secondary">Branch P&amp;L</a>
                    </td>
                </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</section>

<!-- Multi-Warehouse Inventory Valuation -->
<section class="card">
    <div class="card-header">
        <h2 class="card-header__title">Inventory Valuation by Warehouse / Yard</h2>
        <a href="<?= BASE_URL ?>/modules/warehouses/transfers.php" class="btn btn-sm btn-outline-secondary no-print">Transfer Stock</a>
    </div>
    <div class="table-responsive" tabindex="0" role="region" aria-label="Warehouse valuation">
        <table class="table table-stack">
            <thead>
                <tr>
                    <th>Warehouse</th>
                    <th>Branch</th>
                    <th style="text-align:center;">Active SKUs</th>
                    <th style="text-align:end;">Total Units</th>
                    <th style="text-align:end;">Cost Valuation</th>
                    <th style="text-align:end;">Retail Valuation</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($warehouses as $w): ?>
                <tr>
                    <td data-label="Warehouse">
                        <div class="cell-primary"><?= e($w['name']) ?></div>
                        <div class="cell-sub mono"><?= e($w['code']) ?></div>
                    </td>
                    <td data-label="Branch"><span class="sku-chip"><?= e($w['branch_name']) ?></span></td>
                    <td data-label="SKUs" style="text-align:center;" class="mono"><?= (int)$w['sku_count'] ?></td>
                    <td data-label="Units" class="cell-num"><?= format_qty($w['total_units']) ?></td>
                    <td data-label="Cost Val" class="cell-num cell-primary"><?= format_money($w['cost_value']) ?></td>
                    <td data-label="Retail Val" class="cell-num" style="color:var(--success);font-weight:600;"><?= format_money($w['retail_value']) ?></td>
                </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</section>

<?php if (!empty($branches)): ?>
<script>
new Chart(document.getElementById('branchCompChart'), {
    type: 'bar',
    data: {
        labels: <?= json_encode(array_column($branches, 'name')) ?>,
        datasets: [
            {
                label: 'Net Revenue (<?= CURRENCY ?>)',
                data: <?= json_encode(array_map(fn($b) => round((float)$b['net_revenue'], 2), $branches)) ?>,
                backgroundColor: '#d96b06',
                borderRadius: 6
            },
            {
                label: 'Gross Profit (<?= CURRENCY ?>)',
                data: <?= json_encode(array_map(fn($b) => round((float)$b['gross_profit'], 2), $branches)) ?>,
                backgroundColor: '#157a49',
                borderRadius: 6
            }
        ]
    },
    options: {
        responsive: true,
        maintainAspectRatio: false,
        scales: { y: { beginAtZero: true } }
    }
});
</script>
<?php endif; ?>

<?php include __DIR__ . '/../../includes/footer.php'; ?>
