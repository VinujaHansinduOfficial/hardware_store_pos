<?php
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/helpers.php';

use App\Core\Auth;

Auth::requireLogin();

// Today vs Yesterday
$todayRev = (float)$pdo->query("SELECT COALESCE(SUM(net_amount), 0) FROM sales WHERE DATE(sale_date) = CURDATE()")->fetchColumn();
$todayTx  = (int)$pdo->query("SELECT COUNT(*) FROM sales WHERE DATE(sale_date) = CURDATE()")->fetchColumn();
$yestRev  = (float)$pdo->query("SELECT COALESCE(SUM(net_amount), 0) FROM sales WHERE DATE(sale_date) = DATE_SUB(CURDATE(), INTERVAL 1 DAY)")->fetchColumn();
$deltaPct = $yestRev > 0 ? round((($todayRev - $yestRev) / $yestRev) * 100, 1) : ($todayRev > 0 ? 100.0 : 0.0);

// Month-to-date revenue & expenses
$mtdRev = (float)$pdo->query("SELECT COALESCE(SUM(net_amount), 0) FROM sales WHERE DATE_FORMAT(sale_date, '%Y-%m') = DATE_FORMAT(CURDATE(), '%Y-%m')")->fetchColumn();
$mtdExp = (float)$pdo->query("SELECT COALESCE(SUM(amount), 0) FROM expenses WHERE DATE_FORMAT(expense_date, '%Y-%m') = DATE_FORMAT(CURDATE(), '%Y-%m')")->fetchColumn();

// Receivables, Payables, Low Stock, Pending Deliveries
$receivables = (float)$pdo->query("SELECT COALESCE(SUM(outstanding_balance), 0) FROM customers WHERE is_active = 1")->fetchColumn();
$payables    = (float)$pdo->query("SELECT COALESCE(SUM(outstanding_balance), 0) FROM suppliers WHERE is_active = 1")->fetchColumn();
$lowStockCnt = (int)$pdo->query("SELECT COUNT(*) FROM products WHERE is_active = 1 AND stock_qty <= reorder_level")->fetchColumn();
$pendingDlv  = (int)$pdo->query("SELECT COUNT(*) FROM deliveries WHERE status IN ('pending','dispatched','in_transit')")->fetchColumn();

// 7-day trend
$trend = $pdo->query("
    SELECT DATE(sale_date) AS d, COALESCE(SUM(net_amount), 0) AS rev
    FROM sales
    WHERE sale_date >= DATE_SUB(CURDATE(), INTERVAL 6 DAY)
    GROUP BY DATE(sale_date)
    ORDER BY d ASC
")->fetchAll();

// Branch today breakdown
$branches = $pdo->query("
    SELECT b.name,
           COALESCE((SELECT SUM(s.net_amount) FROM sales s WHERE s.branch_id = b.id AND DATE(s.sale_date) = CURDATE()), 0) AS today_rev,
           (SELECT COUNT(*) FROM sales s WHERE s.branch_id = b.id AND DATE(s.sale_date) = CURDATE()) AS today_tx
    FROM branches b
    WHERE b.is_active = 1
    ORDER BY today_rev DESC
")->fetchAll();

$pageTitle = page_title('Owner Mobile Dashboard');
include __DIR__ . '/../../includes/header.php';
?>
<script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.4/dist/chart.umd.min.js"></script>
<style>
body { padding-block-end: 74px; }
.mob-top {
    position: sticky; top: 0; z-index: 100;
    background: var(--dark); color: #fff;
    padding: 14px 16px;
    border-block-end: 2px solid var(--primary);
    display: flex; justify-content: space-between; align-items: center;
}
.mob-wrap {
    max-inline-size: 560px;
    margin-inline: auto;
    padding: 16px 14px 24px;
    display: flex; flex-direction: column; gap: 14px;
    position: relative; z-index: 1;
}
.mob-hero {
    background: linear-gradient(135deg, #14171f 0%, #242a38 100%);
    color: #fff;
    border-radius: var(--radius-lg);
    padding: 20px;
    border: 1px solid rgba(255,255,255,0.08);
    box-shadow: var(--shadow);
}
.mob-grid-2 { display: grid; grid-template-columns: 1fr 1fr; gap: 10px; }
.mob-tile {
    background: var(--surface); border: 1px solid var(--border); border-radius: var(--radius);
    padding: 14px; box-shadow: var(--shadow-xs); text-decoration: none; color: inherit; display: block;
}
.mob-tile__lbl { font-size: 0.68rem; font-weight: 700; text-transform: uppercase; letter-spacing: 0.06em; color: var(--muted); }
.mob-tile__val { font-family: var(--font-display); font-size: 1.25rem; font-weight: 800; margin-top: 4px; color: var(--ink); font-variant-numeric: tabular-nums; }
.mob-tile__sub { font-size: 0.72rem; color: var(--muted); margin-top: 2px; }

.mob-tabbar {
    position: fixed; inset-block-end: 0; inset-inline: 0; z-index: 200;
    background: var(--dark); border-block-start: 1px solid rgba(255,255,255,0.12);
    display: grid; grid-template-columns: repeat(5, 1fr);
    padding: 6px 4px env(safe-area-inset-bottom, 6px);
}
.mob-tab {
    display: flex; flex-direction: column; align-items: center; gap: 3px;
    color: rgba(255,255,255,0.68); text-decoration: none; font-size: 0.67rem; font-weight: 600; padding: 6px 2px;
}
.mob-tab.active, .mob-tab:hover { color: #ff9b3d; }
.mob-tab svg { width: 20px; height: 20px; }
</style>

<header class="mob-top">
    <div>
        <div style="font-family:var(--font-display);font-weight:800;font-size:1rem;"><?= e(APP_NAME) ?></div>
        <div class="mono" style="font-size:0.7rem;color:rgba(255,255,255,0.6);">Owner Live View &middot; <?= date('D, d M') ?></div>
    </div>
    <div style="display:flex;gap:8px;align-items:center;">
        <span data-offline-pill class="status-badge status-badge--success">ONLINE</span>
        <button type="button" class="btn btn-sm btn-primary" onclick="location.reload()">Refresh</button>
    </div>
</header>

<main class="mob-wrap" id="main-content">
    <!-- Today Hero -->
    <section class="mob-hero">
        <div style="display:flex;justify-content:space-between;align-items:center;">
            <span style="font-size:0.72rem;text-transform:uppercase;letter-spacing:0.08em;color:rgba(255,255,255,0.65);font-weight:700;">Today's Sales</span>
            <span class="status-badge <?= $deltaPct >= 0 ? 'status-badge--success' : 'status-badge--danger' ?>">
                <?= ($deltaPct >= 0 ? '+' : '') . $deltaPct ?>% vs yesterday
            </span>
        </div>
        <div style="font-family:var(--font-display);font-size:2rem;font-weight:800;color:#ff9b3d;margin:8px 0 4px;" class="tabular-nums">
            <?= format_money($todayRev) ?>
        </div>
        <div class="mono" style="font-size:0.78rem;color:rgba(255,255,255,0.72);">
            <?= $todayTx ?> sale<?= $todayTx === 1 ? '' : 's' ?> today &middot; Yesterday: <?= format_money($yestRev) ?>
        </div>
    </section>

    <!-- 2x2 Live Metrics -->
    <section class="mob-grid-2">
        <a href="<?= BASE_URL ?>/modules/reports/profit_loss.php" class="mob-tile">
            <div class="mob-tile__lbl">MTD Revenue</div>
            <div class="mob-tile__val" style="color:var(--primary);"><?= format_money($mtdRev) ?></div>
            <div class="mob-tile__sub">Exp: <?= format_money($mtdExp) ?></div>
        </a>
        <a href="<?= BASE_URL ?>/modules/inventory/low_stock.php" class="mob-tile">
            <div class="mob-tile__lbl">Low Stock Alerts</div>
            <div class="mob-tile__val" style="color:<?= $lowStockCnt > 0 ? 'var(--danger)' : 'var(--success)' ?>;"><?= $lowStockCnt ?></div>
            <div class="mob-tile__sub"><?= $lowStockCnt > 0 ? 'Needs reorder' : 'All healthy' ?></div>
        </a>
        <a href="<?= BASE_URL ?>/modules/customers/outstanding.php" class="mob-tile">
            <div class="mob-tile__lbl">Receivables</div>
            <div class="mob-tile__val"><?= format_money($receivables) ?></div>
            <div class="mob-tile__sub">Customer dues</div>
        </a>
        <a href="<?= BASE_URL ?>/modules/deliveries/index.php" class="mob-tile">
            <div class="mob-tile__lbl">Active Deliveries</div>
            <div class="mob-tile__val"><?= $pendingDlv ?></div>
            <div class="mob-tile__sub">Payables: <?= format_money($payables) ?></div>
        </a>
    </section>

    <!-- 7-Day Sparkline -->
    <section class="card">
        <div class="card-header"><h2 class="card-header__title">7-Day Revenue Pulse</h2></div>
        <div class="card-body" style="height:170px;"><canvas id="mobSpark"></canvas></div>
    </section>

    <!-- Branch Snapshot -->
    <section class="card">
        <div class="card-header"><h2 class="card-header__title">Branches Today</h2></div>
        <div class="card-body" style="padding-block:8px;">
            <?php foreach ($branches as $br): ?>
            <div style="display:flex;justify-content:space-between;align-items:center;padding:8px 0;border-bottom:1px solid var(--border);">
                <div>
                    <div class="cell-primary" style="font-size:0.86rem;"><?= e($br['name']) ?></div>
                    <div class="cell-sub mono"><?= (int)$br['today_tx'] ?> sales</div>
                </div>
                <div class="mono cell-primary" style="color:var(--primary);"><?= format_money($br['today_rev']) ?></div>
            </div>
            <?php endforeach; ?>
        </div>
    </section>
</main>

<nav class="mob-tabbar" aria-label="Mobile navigation">
    <a href="owner_dashboard.php" class="mob-tab active">
        <svg viewBox="0 0 20 20" fill="currentColor"><path d="M3 10.5L10 3.5l7 7V17a1 1 0 01-1 1h-4v-5H8v5H4a1 1 0 01-1-1v-6.5z"/></svg>
        <span>Overview</span>
    </a>
    <a href="<?= BASE_URL ?>/modules/sales/pos.php" class="mob-tab">
        <svg viewBox="0 0 20 20" fill="currentColor"><path d="M4 4a2 2 0 00-2 2v1h16V6a2 2 0 00-2-2H4z"/><path fill-rule="evenodd" d="M18 9H2v5a2 2 0 002 2h12a2 2 0 002-2V9z" clip-rule="evenodd"/></svg>
        <span>POS</span>
    </a>
    <a href="<?= BASE_URL ?>/modules/inventory/low_stock.php" class="mob-tab">
        <svg viewBox="0 0 20 20" fill="currentColor"><path d="M10 2a6 6 0 00-6 6v3.586l-.707.707A1 1 0 004 14h12a1 1 0 00.707-1.707L16 11.586V8a6 6 0 00-6-6z"/></svg>
        <span>Alerts</span>
    </a>
    <a href="<?= BASE_URL ?>/modules/reports/advanced_analytics.php" class="mob-tab">
        <svg viewBox="0 0 20 20" fill="currentColor"><path d="M2 11a1 1 0 011-1h2a1 1 0 011 1v5a1 1 0 01-1 1H3a1 1 0 01-1-1v-5zM8 7a1 1 0 011-1h2a1 1 0 011 1v9a1 1 0 01-1 1H9a1 1 0 01-1-1V7zm6-4a1 1 0 011-1h2a1 1 0 011 1v13a1 1 0 01-1 1h-2a1 1 0 01-1-1V3z"/></svg>
        <span>Analytics</span>
    </a>
    <a href="<?= BASE_URL ?>/modules/dashboard/index.php" class="mob-tab">
        <svg viewBox="0 0 20 20" fill="currentColor"><path fill-rule="evenodd" d="M3 5a2 2 0 012-2h10a2 2 0 012 2v8a2 2 0 01-2 2h-2.22l.123.489.804.804A1 1 0 0113 18H7a1 1 0 01-.707-1.707l.804-.804L7.22 15H5a2 2 0 01-2-2V5z" clip-rule="evenodd"/></svg>
        <span>Desktop</span>
    </a>
</nav>

<script>
window.HWPOS_BASE_URL = <?= json_encode(BASE_URL) ?>;
new Chart(document.getElementById('mobSpark'), {
    type: 'line',
    data: {
        labels: <?= json_encode(array_map(fn($r) => date('D', strtotime($r['d'])), $trend)) ?>,
        datasets: [{
            data: <?= json_encode(array_map(fn($r) => round((float)$r['rev'], 2), $trend)) ?>,
            borderColor: '#d96b06',
            backgroundColor: 'rgba(217,107,6,0.14)',
            fill: true,
            tension: 0.35
        }]
    },
    options: { responsive: true, maintainAspectRatio: false, plugins: { legend: { display: false } }, scales: { y: { beginAtZero: true } } }
});
</script>
<script src="<?= BASE_URL ?>/assets/js/app.js?v=2"></script>
<script src="<?= BASE_URL ?>/assets/js/offline-sync.js"></script>
</body>
</html>
