<?php
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/helpers.php';

use App\Core\Auth;

Auth::requirePermission($pdo, 'reports.view');

// 1. ABC Inventory Classification (last 90 days revenue)
$abcRaw = $pdo->query("
    SELECT p.id, p.name, p.sku,
           COALESCE(SUM(si.line_total), 0) AS rev_90d,
           COALESCE(SUM(si.qty), 0) AS qty_90d
    FROM products p
    LEFT JOIN sale_items si ON si.product_id = p.id
    LEFT JOIN sales s ON s.id = si.sale_id AND s.sale_date >= DATE_SUB(NOW(), INTERVAL 90 DAY)
    WHERE p.is_active = 1
    GROUP BY p.id, p.name, p.sku
    ORDER BY rev_90d DESC
")->fetchAll();

$totalRev90 = array_sum(array_column($abcRaw, 'rev_90d'));
$cum = 0.0;
$abcCounts = ['A' => 0, 'B' => 0, 'C' => 0];
$abcList = [];
foreach ($abcRaw as $item) {
    $r = (float)$item['rev_90d'];
    $cum += $r;
    $share = $totalRev90 > 0 ? ($cum / $totalRev90) * 100 : 100;
    $class = ($r > 0 && $share <= 80.5) ? 'A' : (($r > 0 && $share <= 95.5) ? 'B' : 'C');
    $abcCounts[$class]++;
    $item['abc_class'] = $class;
    $item['rev_share'] = $totalRev90 > 0 ? round(($r / $totalRev90) * 100, 1) : 0;
    $abcList[] = $item;
}

// 2. Day-of-Week Sales Pattern (last 90 days)
$dowRaw = $pdo->query("
    SELECT DAYOFWEEK(sale_date) AS dow, COALESCE(SUM(net_amount), 0) AS rev, COUNT(*) AS tx
    FROM sales
    WHERE sale_date >= DATE_SUB(NOW(), INTERVAL 90 DAY)
    GROUP BY dow
")->fetchAll();
$dowMap = array_fill(1, 7, 0.0);
foreach ($dowRaw as $d) $dowMap[(int)$d['dow']] = round((float)$d['rev'], 2);
$dowLabels = ['Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat'];
$dowValues = array_values($dowMap);

// 3. 14-Day Actual + 7-Day Moving-Average Forecast
$last14 = $pdo->query("
    SELECT DATE(sale_date) AS d, COALESCE(SUM(net_amount), 0) AS rev
    FROM sales
    WHERE sale_date >= DATE_SUB(CURDATE(), INTERVAL 13 DAY)
    GROUP BY DATE(sale_date)
    ORDER BY d ASC
")->fetchAll(PDO::FETCH_KEY_PAIR);

$fcLabels = []; $actualData = []; $forecastData = [];
$recentVals = [];
for ($i = 13; $i >= 0; $i--) {
    $dt = date('Y-m-d', strtotime("-{$i} days"));
    $val = round((float)($last14[$dt] ?? 0), 2);
    $fcLabels[] = date('d M', strtotime($dt));
    $actualData[] = $val;
    $forecastData[] = null;
    $recentVals[] = $val;
}
$avg7 = array_sum(array_slice($recentVals, -7)) / 7;
$forecastData[count($forecastData) - 1] = $actualData[count($actualData) - 1];
for ($f = 1; $f <= 7; $f++) {
    $fcLabels[] = date('d M', strtotime("+{$f} days")) . ' (Est)';
    $actualData[] = null;
    $forecastData[] = round($avg7, 2);
}

// 4. Branch Comparison (last 30 days)
$branchPerf = $pdo->query("
    SELECT b.name,
           COALESCE(SUM(s.net_amount), 0) AS rev_30d,
           COUNT(s.id) AS tx_30d
    FROM branches b
    LEFT JOIN sales s ON s.branch_id = b.id AND s.sale_date >= DATE_SUB(NOW(), INTERVAL 30 DAY)
    WHERE b.is_active = 1
    GROUP BY b.id, b.name
    ORDER BY rev_30d DESC
")->fetchAll();

// 5. Top Customers & Contractors RFM Leaderboard
$topCustomers = $pdo->query("
    SELECT c.name, c.customer_type, COUNT(s.id) AS orders, COALESCE(SUM(s.net_amount), 0) AS spend, MAX(s.sale_date) AS last_order
    FROM customers c
    JOIN sales s ON s.customer_id = c.id
    GROUP BY c.id, c.name, c.customer_type
    ORDER BY spend DESC
    LIMIT 10
")->fetchAll();

$pageTitle = page_title('Advanced Analytics Studio');
include __DIR__ . '/../../includes/header.php';
include __DIR__ . '/../../includes/navbar.php';
?>
<script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.4/dist/chart.umd.min.js"></script>

<div class="page-head">
    <div>
        <h1 class="page-head__title">Advanced Analytics Studio</h1>
        <p class="page-head__sub">ABC inventory intelligence, 7-day sales forecast, day-of-week demand, and contractor RFM rankings</p>
    </div>
    <div class="page-head__actions">
        <a href="<?= BASE_URL ?>/modules/mobile/owner_dashboard.php" class="btn btn-dark btn-sm">Mobile Owner View</a>
    </div>
</div>

<?php include __DIR__ . '/_nav.php'; ?>

<section class="kpi-grid">
    <div class="kpi-card kpi-card--success">
        <div>
            <div class="kpi-card__label">Class A SKUs (Top 80% Rev)</div>
            <div class="kpi-card__value" style="color:var(--success);"><?= $abcCounts['A'] ?></div>
            <div class="kpi-card__meta">High-velocity priority stock</div>
        </div>
    </div>
    <div class="kpi-card kpi-card--warning">
        <div>
            <div class="kpi-card__label">Class B SKUs (Next 15%)</div>
            <div class="kpi-card__value"><?= $abcCounts['B'] ?></div>
            <div class="kpi-card__meta">Moderate turnover items</div>
        </div>
    </div>
    <div class="kpi-card kpi-card--info">
        <div>
            <div class="kpi-card__label">Class C SKUs (Tail 5%)</div>
            <div class="kpi-card__value"><?= $abcCounts['C'] ?></div>
            <div class="kpi-card__meta">Slow / occasional items</div>
        </div>
    </div>
    <div class="kpi-card kpi-card--primary">
        <div>
            <div class="kpi-card__label">Projected 7-Day Revenue</div>
            <div class="kpi-card__value" style="color:var(--primary);"><?= format_money($avg7 * 7) ?></div>
            <div class="kpi-card__meta">Based on 7-day moving average</div>
        </div>
    </div>
</section>

<!-- Forecast + Day-of-Week -->
<div style="display:grid;grid-template-columns:1.35fr 1fr;gap:18px;margin-block-end:18px;">
    <section class="card">
        <div class="card-header"><h2 class="card-header__title">14-Day Actual &amp; 7-Day Revenue Forecast</h2></div>
        <div class="card-body" style="height:260px;"><canvas id="fcChart"></canvas></div>
    </section>
    <section class="card">
        <div class="card-header"><h2 class="card-header__title">Revenue by Day of Week (90d)</h2></div>
        <div class="card-body" style="height:260px;"><canvas id="dowChart"></canvas></div>
    </section>
</div>

<!-- ABC Classification + Top Customers / Branch Comparison -->
<div style="display:grid;grid-template-columns:1.15fr 1fr;gap:18px;align-items:start;">
    <section class="card">
        <div class="card-header"><h2 class="card-header__title">ABC Inventory Classification (90d)</h2></div>
        <div class="table-responsive">
            <table class="table">
                <thead><tr><th>Class</th><th>Product</th><th style="text-align:end;">90d Qty</th><th style="text-align:end;">90d Revenue</th><th style="text-align:end;">Share</th></tr></thead>
                <tbody>
                    <?php foreach (array_slice($abcList, 0, 15) as $it):
                        $cls = $it['abc_class'] === 'A' ? 'status-badge--success' : ($it['abc_class'] === 'B' ? 'status-badge--warning' : 'status-badge--muted');
                    ?>
                    <tr>
                        <td><span class="status-badge <?= $cls ?>">Class <?= $it['abc_class'] ?></span></td>
                        <td class="cell-primary"><?= e($it['name']) ?></td>
                        <td class="cell-num"><?= format_qty($it['qty_90d']) ?></td>
                        <td class="cell-num cell-primary"><?= format_money($it['rev_90d']) ?></td>
                        <td class="cell-num" style="color:var(--muted);"><?= $it['rev_share'] ?>%</td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </section>

    <div style="display:flex;flex-direction:column;gap:18px;">
        <section class="card">
            <div class="card-header"><h2 class="card-header__title">Branch Performance (30d)</h2></div>
            <div class="card-body" style="height:190px;"><canvas id="brChart"></canvas></div>
        </section>

        <section class="card">
            <div class="card-header"><h2 class="card-header__title">Top Customers &amp; Contractors</h2></div>
            <div class="table-responsive">
                <table class="table">
                    <thead><tr><th>Customer</th><th style="text-align:center;">Orders</th><th style="text-align:end;">Spend</th></tr></thead>
                    <tbody>
                        <?php if (empty($topCustomers)): ?>
                        <tr><td colspan="3" style="text-align:center;color:var(--muted);padding:24px;">No named customer sales yet.</td></tr>
                        <?php else: foreach ($topCustomers as $tc): ?>
                        <tr>
                            <td>
                                <div class="cell-primary"><?= e($tc['name']) ?></div>
                                <div class="cell-sub"><?= ucfirst(e($tc['customer_type'])) ?> &middot; Last: <?= date('d M', strtotime($tc['last_order'])) ?></div>
                            </td>
                            <td style="text-align:center;" class="mono"><?= (int)$tc['orders'] ?></td>
                            <td class="cell-num cell-primary"><?= format_money($tc['spend']) ?></td>
                        </tr>
                        <?php endforeach; endif; ?>
                    </tbody>
                </table>
            </div>
        </section>
    </div>
</div>

<script>
new Chart(document.getElementById('fcChart'), {
    type: 'line',
    data: {
        labels: <?= json_encode($fcLabels) ?>,
        datasets: [
            { label: 'Actual', data: <?= json_encode($actualData) ?>, borderColor: '#d96b06', backgroundColor: 'rgba(217,107,6,0.12)', fill: true, tension: 0.3 },
            { label: 'Forecast', data: <?= json_encode($forecastData) ?>, borderColor: '#1d5bbf', borderDash: [6, 4], tension: 0.2 }
        ]
    },
    options: { responsive: true, maintainAspectRatio: false, scales: { y: { beginAtZero: true } } }
});

new Chart(document.getElementById('dowChart'), {
    type: 'bar',
    data: {
        labels: <?= json_encode($dowLabels) ?>,
        datasets: [{ label: 'Revenue', data: <?= json_encode($dowValues) ?>, backgroundColor: '#157a49', borderRadius: 6 }]
    },
    options: { responsive: true, maintainAspectRatio: false, plugins: { legend: { display: false } }, scales: { y: { beginAtZero: true } } }
});

new Chart(document.getElementById('brChart'), {
    type: 'bar',
    data: {
        labels: <?= json_encode(array_column($branchPerf, 'name')) ?>,
        datasets: [{ label: '30d Revenue', data: <?= json_encode(array_map(fn($b) => round((float)$b['rev_30d'], 2), $branchPerf)) ?>, backgroundColor: '#d96b06', borderRadius: 6 }]
    },
    options: { responsive: true, maintainAspectRatio: false, plugins: { legend: { display: false } }, scales: { y: { beginAtZero: true } } }
});
</script>

<?php include __DIR__ . '/../../includes/footer.php'; ?>
