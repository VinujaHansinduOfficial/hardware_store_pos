<?php
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/helpers.php';

use App\Core\Auth;
use App\Core\TenantScope;

Auth::requirePermission($pdo, 'dashboard.view');
$tenantId = TenantScope::id($pdo);

$pageTitle = page_title('Dashboard');

$countFor = static function (PDO $pdo, string $sql, array $params = []): int {
    $st = $pdo->prepare($sql);
    $st->execute($params);
    return (int)$st->fetchColumn();
};

$productCount  = $countFor($pdo, "SELECT COUNT(*) FROM products WHERE tenant_id = ? AND is_active = 1", [$tenantId]);
$categoryCount = $countFor($pdo, "SELECT COUNT(*) FROM categories WHERE tenant_id = ? AND is_active = 1", [$tenantId]);
$supplierCount = $countFor($pdo, "SELECT COUNT(*) FROM suppliers WHERE tenant_id = ? AND is_active = 1", [$tenantId]);
$customerCount = $countFor($pdo, "SELECT COUNT(*) FROM customers WHERE tenant_id = ? AND is_active = 1", [$tenantId]);
$lowStockCount = $countFor($pdo, "SELECT COUNT(*) FROM products WHERE tenant_id = ? AND is_active = 1 AND stock_qty <= reorder_level", [$tenantId]);

$todayRevenue = 0.0;
$todaySalesCount = 0;
$totalOutstanding = 0.0;
$deadStockCount = 0;
$deadStockValue = 0.0;
$categoryMargins = [];
$recentSales = [];
$lowStockItems = [];

try {
    $stmt = $pdo->prepare("SELECT COUNT(*) AS cnt, COALESCE(SUM(net_amount), 0) AS rev FROM sales WHERE tenant_id = ? AND DATE(sale_date) = CURDATE() AND status NOT IN ('voided','refunded')");
    $stmt->execute([$tenantId]);
    $todayRow = $stmt->fetch();
    $todaySalesCount = (int)($todayRow['cnt'] ?? 0);
    $todayRevenue    = (float)($todayRow['rev'] ?? 0);

    $outStmt = $pdo->prepare("SELECT COALESCE(SUM(outstanding_balance), 0) AS total FROM customers WHERE tenant_id = ? AND is_active = 1");
    $outStmt->execute([$tenantId]);
    $totalOutstanding = (float)$outStmt->fetchColumn();

    // Dead Stock KPI: active items with stock > 0 and ZERO units sold in the last 30 days
    $deadStmt = $pdo->prepare("
        SELECT COUNT(*) AS cnt, COALESCE(SUM(p.stock_qty * p.cost_price), 0) AS val
        FROM products p
        WHERE p.tenant_id = ? AND p.is_active = 1 AND p.stock_qty > 0
          AND NOT EXISTS (
              SELECT 1
              FROM sale_items si
              JOIN sales s ON s.id = si.sale_id
              WHERE si.product_id = p.id
                AND s.tenant_id = ?
                AND s.status NOT IN ('voided','refunded')
                AND s.sale_date >= DATE_SUB(NOW(), INTERVAL 30 DAY)
          )
    ");
    $deadStmt->execute([$tenantId, $tenantId]);
    $deadRow = $deadStmt->fetch();
    $deadStockCount = (int)($deadRow['cnt'] ?? 0);
    $deadStockValue = (float)($deadRow['val'] ?? 0);

    // Gross Margin by Category (last 30 days)
    $marginStmt = $pdo->prepare("
        SELECT
            COALESCE(c.name, 'Uncategorized') AS category_name,
            COALESCE(SUM(si.line_total), 0) AS revenue,
            COALESCE(SUM(COALESCE(si.base_qty, si.qty) * p.cost_price), 0) AS cogs
        FROM sale_items si
        JOIN sales s ON s.id = si.sale_id
        JOIN products p ON p.id = si.product_id
        LEFT JOIN categories c ON c.id = p.category_id
        WHERE s.tenant_id = ?
          AND s.status NOT IN ('voided','refunded')
          AND s.sale_date >= DATE_SUB(NOW(), INTERVAL 30 DAY)
        GROUP BY c.id, c.name
        HAVING revenue > 0
        ORDER BY (revenue - cogs) DESC
        LIMIT 8
    ");
    $marginStmt->execute([$tenantId]);
    $categoryMargins = $marginStmt->fetchAll();

    $rsStmt = $pdo->prepare("
        SELECT s.id, s.sale_date, s.payment_method, s.net_amount, s.status,
               c.name AS customer_name
        FROM sales s
        LEFT JOIN customers c ON c.id = s.customer_id
        WHERE s.tenant_id = ?
        ORDER BY s.sale_date DESC
        LIMIT 6
    ");
    $rsStmt->execute([$tenantId]);
    $recentSales = $rsStmt->fetchAll();

    $lsStmt = $pdo->prepare("
        SELECT id, name, sku, stock_qty, reorder_level, selling_price
        FROM products
        WHERE tenant_id = ? AND is_active = 1 AND stock_qty <= reorder_level
        ORDER BY stock_qty ASC, name ASC
        LIMIT 6
    ");
    $lsStmt->execute([$tenantId]);
    $lowStockItems = $lsStmt->fetchAll();
} catch (Throwable $e) {
    // Gracefully fall back if tables are empty or not yet seeded
}

include __DIR__ . '/../../includes/header.php';
include __DIR__ . '/../../includes/navbar.php';
?>

<style>
.dash-split {
    display: grid;
    grid-template-columns: 1.45fr 1fr;
    gap: 18px;
    margin-block-start: 20px;
    align-items: start;
}

.dash-list-item {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 12px;
    padding: 12px 20px;
    border-block-end: 1px solid rgba(20, 23, 31, 0.07);
    transition: background var(--trans);
}

.dash-list-item:last-child {
    border-block-end: none;
}

.dash-list-item:hover {
    background: var(--primary-light);
}

.dash-list-item__main {
    min-width: 0;
}

.dash-list-item__title {
    font-weight: 600;
    font-size: 0.88rem;
    color: var(--ink);
    white-space: nowrap;
    overflow: hidden;
    text-overflow: ellipsis;
}

.dash-list-item__meta {
    font-size: 0.76rem;
    color: var(--muted);
    font-family: var(--font-mono);
    margin-block-start: 2px;
}

.dash-list-item__right {
    display: flex;
    align-items: center;
    gap: 10px;
    flex-shrink: 0;
}

@media (max-width: 960px) {
    .dash-split {
        grid-template-columns: 1fr;
    }
}
</style>

<!-- Page Header -->
<div class="page-head">
    <div>
        <h1 class="page-head__title">Store Overview</h1>
        <p class="page-head__sub"><?= date('l, d F Y') ?> &middot; Real-time snapshot of your hardware store</p>
    </div>
    <div class="page-head__actions">
        <a href="<?= BASE_URL ?>/modules/mobile/owner_dashboard.php" class="btn btn-outline-secondary btn-sm">Mobile Owner App</a>
        <a href="<?= BASE_URL ?>/modules/reports/advanced_analytics.php" class="btn btn-outline-secondary btn-sm">Analytics</a>
        <a href="<?= BASE_URL ?>/modules/sales/daily_summary.php" class="btn btn-outline-secondary btn-sm">Daily Summary</a>
        <a href="<?= BASE_URL ?>/modules/sales/pos.php" class="btn btn-primary">
            <svg viewBox="0 0 20 20" fill="currentColor" aria-hidden="true"><path d="M4 4a2 2 0 00-2 2v1h16V6a2 2 0 00-2-2H4z"/><path fill-rule="evenodd" d="M18 9H2v5a2 2 0 002 2h12a2 2 0 002-2V9zM4 13a1 1 0 011-1h1a1 1 0 110 2H5a1 1 0 01-1-1zm5-1a1 1 0 100 2h1a1 1 0 100-2H9z" clip-rule="evenodd"/></svg>
            New Sale (POS)
        </a>
    </div>
</div>

<!-- KPI Metrics -->
<section class="kpi-grid" aria-label="Key store metrics">
    <a href="<?= BASE_URL ?>/modules/sales/daily_summary.php" class="kpi-card kpi-card--primary">
        <div>
            <div class="kpi-card__label">Today's Revenue</div>
            <div class="kpi-card__value"><?= format_money($todayRevenue) ?></div>
            <div class="kpi-card__meta"><?= $todaySalesCount ?> sale<?= $todaySalesCount === 1 ? '' : 's' ?> today</div>
        </div>
        <div class="kpi-card__icon" aria-hidden="true">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M12 2v20M17 5H9.5a3.5 3.5 0 000 7h5a3.5 3.5 0 010 7H6"/></svg>
        </div>
    </a>

    <a href="<?= BASE_URL ?>/modules/products/index.php" class="kpi-card kpi-card--info">
        <div>
            <div class="kpi-card__label">Active Products</div>
            <div class="kpi-card__value"><?= number_format($productCount) ?></div>
            <div class="kpi-card__meta">
                <?= $lowStockCount > 0 ? $lowStockCount . ' low / out of stock' : $categoryCount . ' active categories' ?>
            </div>
        </div>
        <div class="kpi-card__icon" aria-hidden="true">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M21 16V8a2 2 0 00-1-1.73l-7-4a2 2 0 00-2 0l-7 4A2 2 0 003 8v8a2 2 0 001 1.73l7 4a2 2 0 002 0l7-4A2 2 0 0021 16z"/><path d="M3.27 6.96L12 12.01l8.73-5.05M12 22.08V12"/></svg>
        </div>
    </a>

    <a href="<?= BASE_URL ?>/modules/customers/index.php" class="kpi-card kpi-card--success">
        <div>
            <div class="kpi-card__label">Customers</div>
            <div class="kpi-card__value"><?= number_format($customerCount) ?></div>
            <div class="kpi-card__meta">
                <?= $totalOutstanding > 0 ? 'Due: ' . format_money($totalOutstanding) : 'No pending dues' ?>
            </div>
        </div>
        <div class="kpi-card__icon" aria-hidden="true">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M17 21v-2a4 4 0 00-4-4H5a4 4 0 00-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M23 21v-2a4 4 0 00-3-3.87M16 3.13a4 4 0 010 7.75"/></svg>
        </div>
    </a>

    <a href="<?= BASE_URL ?>/modules/reports/stock_report.php" class="kpi-card kpi-card--danger">
        <div>
            <div class="kpi-card__label">Dead Stock (30d)</div>
            <div class="kpi-card__value" style="color:var(--danger);"><?= format_money($deadStockValue) ?></div>
            <div class="kpi-card__meta"><?= number_format($deadStockCount) ?> SKU<?= $deadStockCount === 1 ? '' : 's' ?> with 0 sales in 30d</div>
        </div>
        <div class="kpi-card__icon" aria-hidden="true">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"/><line x1="12" y1="8" x2="12" y2="12"/><line x1="12" y1="16" x2="12.01" y2="16"/></svg>
        </div>
    </a>
</section>

<!-- Quick Actions -->
<section class="card" aria-labelledby="quickActionsTitle">
    <div class="card-header">
        <h2 class="card-header__title" id="quickActionsTitle">Quick Actions</h2>
    </div>
    <div class="card-body">
        <div class="quick-links">
            <a href="<?= BASE_URL ?>/modules/sales/pos.php" class="quick-card">
                <span class="quick-card__icon" aria-hidden="true">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="2" y="5" width="20" height="14" rx="2"/><line x1="2" y1="10" x2="22" y2="10"/></svg>
                </span>
                <div>
                    <h6>Open POS Terminal</h6>
                    <p>Start billing &amp; thermal receipts</p>
                </div>
            </a>

            <a href="<?= BASE_URL ?>/modules/products/add.php" class="quick-card">
                <span class="quick-card__icon" aria-hidden="true">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><line x1="12" y1="5" x2="12" y2="19"/><line x1="5" y1="12" x2="19" y2="12"/></svg>
                </span>
                <div>
                    <h6>Add New Product</h6>
                    <p>Register SKU, pricing &amp; stock</p>
                </div>
            </a>

            <a href="<?= BASE_URL ?>/modules/purchases/orders.php" class="quick-card">
                <span class="quick-card__icon" aria-hidden="true">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M14 2H6a2 2 0 00-2 2v16a2 2 0 002 2h12a2 2 0 002-2V8z"/><polyline points="14 2 14 8 20 8"/><line x1="16" y1="13" x2="8" y2="13"/><line x1="16" y1="17" x2="8" y2="17"/></svg>
                </span>
                <div>
                    <h6>Purchases &amp; GRN</h6>
                    <p>Create POs &amp; receive stock</p>
                </div>
            </a>

            <a href="<?= BASE_URL ?>/modules/quotations/index.php" class="quick-card">
                <span class="quick-card__icon" aria-hidden="true">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M14 2H6a2 2 0 00-2 2v16a2 2 0 002 2h12a2 2 0 002-2V8z"/><polyline points="14 2 14 8 20 8"/><line x1="16" y1="13" x2="8" y2="13"/><line x1="16" y1="17" x2="8" y2="17"/></svg>
                </span>
                <div>
                    <h6>Quotations</h6>
                    <p>Create estimates &amp; convert to POS</p>
                </div>
            </a>

            <a href="<?= BASE_URL ?>/modules/sales/closing_report.php" class="quick-card">
                <span class="quick-card__icon" aria-hidden="true">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="4" width="18" height="18" rx="2"/><line x1="16" y1="2" x2="16" y2="6"/><line x1="8" y1="2" x2="8" y2="6"/><line x1="3" y1="10" x2="21" y2="10"/></svg>
                </span>
                <div>
                    <h6>Daily Cash Closing</h6>
                    <p>Reconcile drawer &amp; Z-Report</p>
                </div>
            </a>

            <a href="<?= BASE_URL ?>/modules/expenses/index.php" class="quick-card">
                <span class="quick-card__icon" aria-hidden="true">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><line x1="12" y1="1" x2="12" y2="23"/><path d="M17 5H9.5a3.5 3.5 0 000 7h5a3.5 3.5 0 010 7H6"/></svg>
                </span>
                <div>
                    <h6>Expenses &amp; Cashbook</h6>
                    <p>Track bills &amp; petty cash flow</p>
                </div>
            </a>

            <a href="<?= BASE_URL ?>/modules/reports/profit_loss.php" class="quick-card">
                <span class="quick-card__icon" aria-hidden="true">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><line x1="18" y1="20" x2="18" y2="10"/><line x1="12" y1="20" x2="12" y2="4"/><line x1="6" y1="20" x2="6" y2="14"/></svg>
                </span>
                <div>
                    <h6>Profit &amp; Loss</h6>
                    <p>Margins, COGS &amp; analytics</p>
                </div>
            </a>

            <a href="<?= BASE_URL ?>/modules/contractors/index.php" class="quick-card">
                <span class="quick-card__icon" aria-hidden="true">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M17 21v-2a4 4 0 00-4-4H5a4 4 0 00-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M23 21v-2a4 4 0 00-3-3.87"/></svg>
                </span>
                <div>
                    <h6>Contractor Accounts</h6>
                    <p>Trade discounts &amp; job sites</p>
                </div>
            </a>

            <a href="<?= BASE_URL ?>/modules/deliveries/index.php" class="quick-card">
                <span class="quick-card__icon" aria-hidden="true">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="1" y="3" width="15" height="13"/><polygon points="16 8 20 8 23 11 23 16 16 16 16 8"/><circle cx="5.5" cy="18.5" r="2.5"/><circle cx="18.5" cy="18.5" r="2.5"/></svg>
                </span>
                <div>
                    <h6>Deliveries</h6>
                    <p>Dispatch lorries &amp; challans</p>
                </div>
            </a>

            <a href="<?= BASE_URL ?>/modules/warehouses/index.php" class="quick-card">
                <span class="quick-card__icon" aria-hidden="true">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M3 21h18M5 21V7l7-4 7 4v14"/></svg>
                </span>
                <div>
                    <h6>Branches &amp; Yards</h6>
                    <p>Multi-warehouse stock transfers</p>
                </div>
            </a>
        </div>
    </div>
</section>

<!-- Live Operational Panels -->
<div class="dash-split">
    <!-- Recent Sales -->
    <section class="card" aria-labelledby="recentSalesTitle">
        <div class="card-header">
            <h2 class="card-header__title" id="recentSalesTitle">Recent Sales</h2>
            <a href="<?= BASE_URL ?>/modules/purchases/history.php" class="btn btn-sm btn-outline-secondary">View All</a>
        </div>
        <?php if (empty($recentSales)): ?>
        <div class="empty-state">
            <div class="empty-state__icon" aria-hidden="true">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M14 2H6a2 2 0 00-2 2v16a2 2 0 002 2h12a2 2 0 002-2V8z"/><polyline points="14 2 14 8 20 8"/></svg>
            </div>
            <div class="empty-state__title">No sales recorded yet</div>
            <div class="empty-state__desc">Complete your first checkout in the POS terminal to see transactions here.</div>
            <a href="<?= BASE_URL ?>/modules/sales/pos.php" class="btn btn-primary btn-sm">Launch POS</a>
        </div>
        <?php else: ?>
        <div class="table-responsive" tabindex="0" role="region" aria-labelledby="recentSalesTitle">
            <table class="table">
                <thead>
                    <tr>
                        <th>Invoice</th>
                        <th>Customer</th>
                        <th>Status</th>
                        <th style="text-align:end;">Amount</th>
                        <th></th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($recentSales as $sale):
                        $st = strtolower($sale['status'] ?? 'completed');
                        $stClass = $st === 'completed' ? 'status-badge--success' : ($st === 'outstanding' ? 'status-badge--warning' : 'status-badge--danger');
                    ?>
                    <tr>
                        <td>
                            <div class="mono cell-primary">#<?= str_pad($sale['id'], 5, '0', STR_PAD_LEFT) ?></div>
                            <div class="cell-sub"><?= date('d M, H:i', strtotime($sale['sale_date'])) ?></div>
                        </td>
                        <td>
                            <div class="cell-primary"><?= $sale['customer_name'] ? e($sale['customer_name']) : 'Walk-in' ?></div>
                            <div class="cell-sub"><?= e($sale['payment_method']) ?></div>
                        </td>
                        <td><span class="status-badge <?= $stClass ?>"><?= ucfirst(e($st)) ?></span></td>
                        <td class="cell-num cell-primary"><?= format_money($sale['net_amount']) ?></td>
                        <td style="text-align:end;">
                            <a href="<?= BASE_URL ?>/modules/sales/receipt.php?sale_id=<?= (int)$sale['id'] ?>" class="btn btn-sm btn-outline-secondary">Receipt</a>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php endif; ?>
    </section>

    <!-- Low Stock Alerts -->
    <section class="card" aria-labelledby="lowStockTitle">
        <div class="card-header">
            <h2 class="card-header__title" id="lowStockTitle">Low Stock Watchlist</h2>
            <a href="<?= BASE_URL ?>/modules/inventory/low_stock.php" class="btn btn-sm btn-outline-secondary">Reorder Center</a>
        </div>
        <?php if (empty($lowStockItems)): ?>
        <div class="empty-state">
            <div class="empty-state__icon" aria-hidden="true">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polyline points="20 6 9 17 4 12"/></svg>
            </div>
            <div class="empty-state__title">Stock levels look healthy</div>
            <div class="empty-state__desc">All active products currently have more than 5 units in stock.</div>
        </div>
        <?php else: ?>
        <div>
            <?php foreach ($lowStockItems as $item): ?>
            <div class="dash-list-item">
                <div class="dash-list-item__main">
                    <div class="dash-list-item__title"><?= e($item['name']) ?></div>
                    <div class="dash-list-item__meta">
                        <?= $item['sku'] ? e($item['sku']) . ' · ' : '' ?><?= format_money($item['selling_price']) ?>
                    </div>
                </div>
                <div class="dash-list-item__right">
                    <?= stock_badge($item['stock_qty'], $item['reorder_level'] ?? 5) ?>
                    <a href="<?= BASE_URL ?>/modules/products/edit.php?id=<?= (int)$item['id'] ?>" class="btn btn-sm btn-secondary">Restock</a>
                </div>
            </div>
            <?php endforeach; ?>
        </div>
        <?php endif; ?>
    </section>
</div>

<!-- Gross Margin by Category (Last 30 Days) -->
<section class="card" style="margin-block-start:20px;" aria-labelledby="catMarginTitle">
    <div class="card-header">
        <h2 class="card-header__title" id="catMarginTitle">Gross Margin by Category (Last 30 Days)</h2>
        <div style="display:flex;gap:6px;">
            <a href="<?= BASE_URL ?>/modules/reports/tax_ledger.php" class="btn btn-sm btn-outline-secondary">Tax &amp; Ledger</a>
            <a href="<?= BASE_URL ?>/modules/reports/profit_loss.php" class="btn btn-sm btn-outline-secondary">Full P&amp;L</a>
        </div>
    </div>
    <?php if (empty($categoryMargins)): ?>
    <div class="empty-state" style="padding:28px 16px;">
        <div class="empty-state__title">No 30-day category sales yet</div>
        <div class="empty-state__desc">Category margins will populate automatically as sales are recorded.</div>
    </div>
    <?php else: ?>
    <div class="table-responsive" tabindex="0" role="region" aria-label="Gross margin by category">
        <table class="table table-stack">
            <thead>
                <tr>
                    <th>Category</th>
                    <th style="text-align:end;">30d Revenue</th>
                    <th style="text-align:end;">Est. COGS</th>
                    <th style="text-align:end;">Gross Profit</th>
                    <th style="min-inline-size:160px;">Margin %</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($categoryMargins as $cm):
                    $rev = (float)$cm['revenue'];
                    $cogs = (float)$cm['cogs'];
                    $gp = $rev - $cogs;
                    $mPct = $rev > 0 ? round(($gp / $rev) * 100, 1) : 0.0;
                    $barW = max(0, min(100, $mPct));
                    $barCls = $mPct >= 25 ? 'var(--success)' : ($mPct >= 12 ? 'var(--primary)' : 'var(--danger)');
                ?>
                <tr>
                    <td data-label="Category" class="cell-primary"><?= e($cm['category_name']) ?></td>
                    <td data-label="Revenue" class="cell-num"><?= format_money($rev) ?></td>
                    <td data-label="COGS" class="cell-num" style="color:var(--muted);"><?= format_money($cogs) ?></td>
                    <td data-label="Gross Profit" class="cell-num" style="font-weight:700;color:<?= $gp >= 0 ? 'var(--success)' : 'var(--danger)' ?>;"><?= format_money($gp) ?></td>
                    <td data-label="Margin %">
                        <div style="display:flex;align-items:center;gap:8px;">
                            <div style="flex:1;height:7px;background:var(--bg-2);border-radius:999px;overflow:hidden;">
                                <div style="height:100%;width:<?= $barW ?>%;background:<?= $barCls ?>;"></div>
                            </div>
                            <span class="mono" style="font-size:0.78rem;font-weight:700;min-width:44px;text-align:end;"><?= number_format($mPct, 1) ?>%</span>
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
