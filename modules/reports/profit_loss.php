<?php
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/helpers.php';

use App\Core\Auth;
use App\Core\TenantScope;

Auth::requirePermission($pdo, 'reports.view');
$tenantId = TenantScope::id($pdo);

$dateFrom = $_GET['from'] ?? date('Y-m-01');
$dateTo   = $_GET['to']   ?? date('Y-m-d');
$branchId = (int)($_GET['branch_id'] ?? 0);
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateFrom)) $dateFrom = date('Y-m-01');
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateTo))   $dateTo   = date('Y-m-d');

$brListStmt = $pdo->prepare("SELECT id, name FROM branches WHERE tenant_id = ? ORDER BY is_default DESC, name ASC");
$brListStmt->execute([$tenantId]);
$branchesList = $brListStmt->fetchAll();

$branchWhere = $branchId > 0 ? ' AND branch_id = ?' : '';
$branchWhereS = $branchId > 0 ? ' AND s.branch_id = ?' : '';

// 1. Revenue & Discounts (excluding voided sales)
$revParams = [$tenantId, $dateFrom, $dateTo];
if ($branchId > 0) $revParams[] = $branchId;
$revStmt = $pdo->prepare("
    SELECT COUNT(*) AS tx_count,
           COALESCE(SUM(total_amount), 0) AS gross_sales,
           COALESCE(SUM(bill_discount), 0) AS bill_discounts,
           COALESCE(SUM(net_amount), 0) AS net_sales
    FROM sales
    WHERE tenant_id = ? AND status != 'voided' AND DATE(sale_date) BETWEEN ? AND ?{$branchWhere}
");
$revStmt->execute($revParams);
$rev = $revStmt->fetch();

// 2. Returns / Refunds
$retParams = [$tenantId, $dateFrom, $dateTo];
if ($branchId > 0) $retParams[] = $branchId;
$retStmt = $pdo->prepare("
    SELECT COALESCE(SUM(r.refund_amount), 0)
    FROM returns r
    JOIN sales s ON s.id = r.sale_id
    WHERE r.tenant_id = ? AND DATE(r.return_date) BETWEEN ? AND ?{$branchWhereS}
");
$retStmt->execute($retParams);
$totalRefunds = (float)$retStmt->fetchColumn();

$netRevenue = max(0.0, (float)$rev['net_sales'] - $totalRefunds);

// 3. Cost of Goods Sold (COGS) — uses base_qty * cost_price
$cogsParams = [$tenantId, $dateFrom, $dateTo];
if ($branchId > 0) $cogsParams[] = $branchId;
$cogsStmt = $pdo->prepare("
    SELECT COALESCE(SUM(COALESCE(si.base_qty, si.qty) * p.cost_price), 0)
    FROM sale_items si
    JOIN sales s ON s.id = si.sale_id
    JOIN products p ON p.id = si.product_id
    WHERE s.tenant_id = ? AND s.status != 'voided' AND DATE(s.sale_date) BETWEEN ? AND ?{$branchWhereS}
");
$cogsStmt->execute($cogsParams);
$grossCogs = (float)$cogsStmt->fetchColumn();

// Subtract cost of restocked returns
$retCogsParams = [$tenantId, $dateFrom, $dateTo];
if ($branchId > 0) $retCogsParams[] = $branchId;
$retCogsStmt = $pdo->prepare("
    SELECT COALESCE(SUM(r.qty * p.cost_price), 0)
    FROM returns r
    JOIN sales s ON s.id = r.sale_id
    JOIN products p ON p.id = r.product_id
    WHERE r.tenant_id = ? AND DATE(r.return_date) BETWEEN ? AND ? AND r.restocked = 1{$branchWhereS}
");
$retCogsStmt->execute($retCogsParams);
$cogs = max(0.0, $grossCogs - (float)$retCogsStmt->fetchColumn());

$grossProfit = $netRevenue - $cogs;
$grossMargin = $netRevenue > 0 ? ($grossProfit / $netRevenue) * 100 : 0.0;

// 4. Operating Expenses grouped by category (tenant-scoped)
$expStmt = $pdo->prepare("
    SELECT ec.name AS category, COALESCE(SUM(e.amount), 0) AS total
    FROM expenses e
    JOIN expense_categories ec ON ec.id = e.category_id
    WHERE e.tenant_id = ? AND e.expense_date BETWEEN ? AND ?
    GROUP BY ec.id, ec.name
    ORDER BY total DESC
");
$expStmt->execute([$tenantId, $dateFrom, $dateTo]);
$expByCategory = $expStmt->fetchAll();
$totalExpenses = array_sum(array_column($expByCategory, 'total'));

$netProfit = $grossProfit - $totalExpenses;
$netMargin = $netRevenue > 0 ? ($netProfit / $netRevenue) * 100 : 0.0;

$pageTitle = page_title('Profit & Loss Report');
include __DIR__ . '/../../includes/header.php';
include __DIR__ . '/../../includes/navbar.php';
?>
<script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.4/dist/chart.umd.min.js"></script>

<div class="page-head">
    <div>
        <h1 class="page-head__title">Profit &amp; Loss Statement</h1>
        <p class="page-head__sub"><?= date('d M Y', strtotime($dateFrom)) ?> — <?= date('d M Y', strtotime($dateTo)) ?> &middot; Revenue, COGS, Expenses &amp; Net Profit</p>
    </div>
    <div class="page-head__actions no-print">
        <form method="get" style="display:flex;gap:6px;align-items:center;flex-wrap:wrap;">
            <?php if (count($branchesList) > 1): ?>
            <select name="branch_id" class="form-select" style="height:36px;width:auto;" onchange="this.form.submit()">
                <option value="0">All Branches (HQ)</option>
                <?php foreach ($branchesList as $bl): ?>
                <option value="<?= (int)$bl['id'] ?>" <?= $branchId === (int)$bl['id'] ? 'selected' : '' ?>><?= e($bl['name']) ?></option>
                <?php endforeach; ?>
            </select>
            <?php endif; ?>
            <input type="date" name="from" value="<?= e($dateFrom) ?>" class="form-control" style="height:36px;width:auto;">
            <span style="color:var(--muted);">to</span>
            <input type="date" name="to" value="<?= e($dateTo) ?>" class="form-control" style="height:36px;width:auto;">
            <button type="submit" class="btn btn-primary btn-sm">Apply</button>
        </form>
        <button type="button" class="btn btn-dark btn-sm" onclick="window.print()">Print P&amp;L</button>
    </div>
</div>

<?php include __DIR__ . '/_nav.php'; ?>

<section class="kpi-grid">
    <div class="kpi-card kpi-card--primary">
        <div>
            <div class="kpi-card__label">Net Revenue</div>
            <div class="kpi-card__value" style="color:var(--primary);"><?= format_money($netRevenue) ?></div>
            <div class="kpi-card__meta"><?= (int)$rev['tx_count'] ?> sales (after refunds)</div>
        </div>
    </div>
    <div class="kpi-card kpi-card--info">
        <div>
            <div class="kpi-card__label">Gross Profit</div>
            <div class="kpi-card__value"><?= format_money($grossProfit) ?></div>
            <div class="kpi-card__meta">Gross margin: <?= number_format($grossMargin, 1) ?>%</div>
        </div>
    </div>
    <div class="kpi-card kpi-card--danger">
        <div>
            <div class="kpi-card__label">Operating Expenses</div>
            <div class="kpi-card__value" style="color:var(--danger);"><?= format_money($totalExpenses) ?></div>
            <div class="kpi-card__meta"><?= count($expByCategory) ?> expense categor<?= count($expByCategory) === 1 ? 'y' : 'ies' ?></div>
        </div>
    </div>
    <div class="kpi-card <?= $netProfit >= 0 ? 'kpi-card--success' : 'kpi-card--danger' ?>">
        <div>
            <div class="kpi-card__label">Net <?= $netProfit >= 0 ? 'Profit' : 'Loss' ?></div>
            <div class="kpi-card__value" style="color:<?= $netProfit >= 0 ? 'var(--success)' : 'var(--danger)' ?>;"><?= format_money($netProfit) ?></div>
            <div class="kpi-card__meta">Net margin: <?= number_format($netMargin, 1) ?>%</div>
        </div>
    </div>
</section>

<div style="display:grid;grid-template-columns:1.15fr 1fr;gap:18px;align-items:start;">
    <!-- Formal P&L Statement Table -->
    <section class="card">
        <div class="card-header"><h2 class="card-header__title">Income Statement</h2></div>
        <div class="table-responsive">
            <table class="table">
                <tbody>
                    <tr><td class="cell-primary">Gross Sales</td><td class="cell-num"><?= format_money($rev['gross_sales']) ?></td></tr>
                    <tr><td style="padding-inline-start:28px;color:var(--muted);">Less: Bill Discounts</td><td class="cell-num" style="color:var(--danger);">− <?= format_money($rev['bill_discounts']) ?></td></tr>
                    <tr><td style="padding-inline-start:28px;color:var(--muted);">Less: Sales Returns &amp; Refunds</td><td class="cell-num" style="color:var(--danger);">− <?= format_money($totalRefunds) ?></td></tr>
                    <tr style="background:var(--surface-subtle);"><td class="cell-primary">Net Sales Revenue</td><td class="cell-num cell-primary"><?= format_money($netRevenue) ?></td></tr>
                    <tr><td style="padding-inline-start:28px;color:var(--muted);">Less: Cost of Goods Sold (COGS)</td><td class="cell-num" style="color:var(--danger);">− <?= format_money($cogs) ?></td></tr>
                    <tr style="background:var(--surface-subtle);"><td class="cell-primary">Gross Profit (<?= number_format($grossMargin, 1) ?>%)</td><td class="cell-num cell-primary" style="color:var(--info);"><?= format_money($grossProfit) ?></td></tr>
                    <?php if (empty($expByCategory)): ?>
                    <tr><td style="padding-inline-start:28px;color:var(--muted);">Operating Expenses</td><td class="cell-num">− <?= format_money(0) ?></td></tr>
                    <?php else: foreach ($expByCategory as $ec): ?>
                    <tr><td style="padding-inline-start:28px;color:var(--muted);">Expense: <?= e($ec['category']) ?></td><td class="cell-num" style="color:var(--danger);">− <?= format_money($ec['total']) ?></td></tr>
                    <?php endforeach; endif; ?>
                    <tr style="background:<?= $netProfit >= 0 ? 'var(--success-bg)' : 'var(--danger-bg)' ?>;">
                        <td style="font-family:var(--font-display);font-weight:800;font-size:1.05rem;">Net <?= $netProfit >= 0 ? 'Profit' : 'Loss' ?></td>
                        <td class="cell-num" style="font-family:var(--font-display);font-weight:800;font-size:1.15rem;color:<?= $netProfit >= 0 ? 'var(--success)' : 'var(--danger)' ?>;"><?= format_money($netProfit) ?></td>
                    </tr>
                </tbody>
            </table>
        </div>
    </section>

    <!-- Chart.js P&L Visual -->
    <section class="card">
        <div class="card-header"><h2 class="card-header__title">Financial Breakdown</h2></div>
        <div class="card-body" style="height:310px;">
            <canvas id="plChart"></canvas>
        </div>
    </section>
</div>

<script>
new Chart(document.getElementById('plChart'), {
    type: 'bar',
    data: {
        labels: ['Net Revenue', 'COGS', 'Gross Profit', 'Expenses', 'Net Profit'],
        datasets: [{
            label: '<?= CURRENCY ?>',
            data: [<?= round($netRevenue, 2) ?>, <?= round($cogs, 2) ?>, <?= round($grossProfit, 2) ?>, <?= round($totalExpenses, 2) ?>, <?= round($netProfit, 2) ?>],
            backgroundColor: ['#d96b06', '#636b7a', '#1d5bbf', '#c03227', '<?= $netProfit >= 0 ? '#157a49' : '#c03227' ?>'],
            borderRadius: 8
        }]
    },
    options: {
        responsive: true,
        maintainAspectRatio: false,
        plugins: { legend: { display: false } },
        scales: { y: { beginAtZero: true } }
    }
});
</script>

<?php include __DIR__ . '/../../includes/footer.php'; ?>
