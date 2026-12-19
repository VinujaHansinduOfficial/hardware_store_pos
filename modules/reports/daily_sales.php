<?php
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/helpers.php';

use App\Core\Auth;

Auth::requirePermission($pdo, 'reports.view');

$days = max(7, min(90, (int)($_GET['days'] ?? 14)));

$stmt = $pdo->prepare("
    SELECT DATE(sale_date) AS day,
           COUNT(*) AS tx_count,
           COALESCE(SUM(net_amount), 0) AS revenue,
           COALESCE(SUM(bill_discount), 0) AS discounts
    FROM sales
    WHERE sale_date >= DATE_SUB(CURDATE(), INTERVAL ? DAY)
    GROUP BY DATE(sale_date)
    ORDER BY day ASC
");
$stmt->execute([$days - 1]);
$rows = $stmt->fetchAll();

$totalRev = array_sum(array_column($rows, 'revenue'));
$totalTx  = array_sum(array_column($rows, 'tx_count'));

$pageTitle = page_title('Daily Sales Report');
include __DIR__ . '/../../includes/header.php';
include __DIR__ . '/../../includes/navbar.php';
?>
<script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.4/dist/chart.umd.min.js"></script>

<div class="page-head">
    <div>
        <h1 class="page-head__title">Daily Sales Trend</h1>
        <p class="page-head__sub">Last <?= $days ?> days revenue and transaction volume</p>
    </div>
    <div class="page-head__actions">
        <?php foreach ([7 => '7 Days', 14 => '14 Days', 30 => '30 Days'] as $d => $lbl): ?>
        <a href="?days=<?= $d ?>" class="btn btn-sm <?= $days === $d ? 'btn-dark' : 'btn-outline-secondary' ?>"><?= $lbl ?></a>
        <?php endforeach; ?>
    </div>
</div>

<?php include __DIR__ . '/_nav.php'; ?>

<section class="kpi-grid">
    <div class="kpi-card kpi-card--primary">
        <div>
            <div class="kpi-card__label"><?= $days ?>-Day Revenue</div>
            <div class="kpi-card__value" style="color:var(--primary);"><?= format_money($totalRev) ?></div>
            <div class="kpi-card__meta"><?= number_format($totalTx) ?> transactions</div>
        </div>
    </div>
    <div class="kpi-card kpi-card--info">
        <div>
            <div class="kpi-card__label">Daily Average</div>
            <div class="kpi-card__value"><?= format_money($totalRev / $days) ?></div>
            <div class="kpi-card__meta">Avg ticket: <?= $totalTx > 0 ? format_money($totalRev / $totalTx) : format_money(0) ?></div>
        </div>
    </div>
</section>

<section class="card" style="margin-block-end:18px;">
    <div class="card-header"><h2 class="card-header__title">Revenue Curve</h2></div>
    <div class="card-body" style="height:260px;"><canvas id="dailyChart"></canvas></div>
</section>

<section class="card">
    <div class="table-responsive">
        <table class="table">
            <thead>
                <tr><th>Date</th><th style="text-align:center;">Transactions</th><th style="text-align:end;">Discounts</th><th style="text-align:end;">Net Revenue</th><th></th></tr>
            </thead>
            <tbody>
                <?php if (empty($rows)): ?>
                <tr><td colspan="5" style="text-align:center;color:var(--muted);padding:32px;">No sales in this period.</td></tr>
                <?php else: foreach (array_reverse($rows) as $r): ?>
                <tr>
                    <td class="mono cell-primary"><?= date('D, d M Y', strtotime($r['day'])) ?></td>
                    <td style="text-align:center;" class="mono"><?= (int)$r['tx_count'] ?></td>
                    <td class="cell-num" style="color:var(--muted);"><?= format_money($r['discounts']) ?></td>
                    <td class="cell-num cell-primary"><?= format_money($r['revenue']) ?></td>
                    <td style="text-align:end;"><a href="<?= BASE_URL ?>/modules/sales/daily_summary.php?date=<?= e($r['day']) ?>" class="btn btn-sm btn-outline-secondary">Details</a></td>
                </tr>
                <?php endforeach; endif; ?>
            </tbody>
        </table>
    </div>
</section>

<script>
new Chart(document.getElementById('dailyChart'), {
    type: 'line',
    data: {
        labels: <?= json_encode(array_map(fn($r) => date('d M', strtotime($r['day'])), $rows)) ?>,
        datasets: [{
            label: 'Revenue (<?= CURRENCY ?>)',
            data: <?= json_encode(array_map(fn($r) => round((float)$r['revenue'], 2), $rows)) ?>,
            borderColor: '#d96b06',
            backgroundColor: 'rgba(217,107,6,0.12)',
            fill: true,
            tension: 0.3
        }]
    },
    options: { responsive: true, maintainAspectRatio: false, plugins: { legend: { display: false } }, scales: { y: { beginAtZero: true } } }
});
</script>

<?php include __DIR__ . '/../../includes/footer.php'; ?>
