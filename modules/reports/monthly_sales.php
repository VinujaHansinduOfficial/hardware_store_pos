<?php
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/helpers.php';

use App\Core\Auth;

Auth::requirePermission($pdo, 'reports.view');

$salesRows = $pdo->query("
    SELECT DATE_FORMAT(sale_date, '%Y-%m') AS ym,
           COUNT(*) AS tx_count,
           COALESCE(SUM(net_amount), 0) AS revenue
    FROM sales
    WHERE sale_date >= DATE_SUB(CURDATE(), INTERVAL 12 MONTH)
    GROUP BY ym
    ORDER BY ym ASC
")->fetchAll();

$expMap = $pdo->query("
    SELECT DATE_FORMAT(expense_date, '%Y-%m') AS ym, COALESCE(SUM(amount), 0) AS total
    FROM expenses
    WHERE expense_date >= DATE_SUB(CURDATE(), INTERVAL 12 MONTH)
    GROUP BY ym
")->fetchAll(PDO::FETCH_KEY_PAIR);

$pageTitle = page_title('Monthly Sales Report');
include __DIR__ . '/../../includes/header.php';
include __DIR__ . '/../../includes/navbar.php';
?>
<script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.4/dist/chart.umd.min.js"></script>

<div class="page-head">
    <div>
        <h1 class="page-head__title">Monthly Revenue vs. Expenses</h1>
        <p class="page-head__sub">Rolling 12-month store performance</p>
    </div>
</div>

<?php include __DIR__ . '/_nav.php'; ?>

<section class="card" style="margin-block-end:18px;">
    <div class="card-header"><h2 class="card-header__title">12-Month Trend</h2></div>
    <div class="card-body" style="height:260px;"><canvas id="monthlyChart"></canvas></div>
</section>

<section class="card">
    <div class="table-responsive">
        <table class="table">
            <thead>
                <tr><th>Month</th><th style="text-align:center;">Sales</th><th style="text-align:end;">Revenue</th><th style="text-align:end;">Expenses</th><th style="text-align:end;">Net Cash Flow</th></tr>
            </thead>
            <tbody>
                <?php if (empty($salesRows)): ?>
                <tr><td colspan="5" style="text-align:center;color:var(--muted);padding:32px;">No monthly sales recorded yet.</td></tr>
                <?php else: foreach (array_reverse($salesRows) as $r):
                    $ex = (float)($expMap[$r['ym']] ?? 0);
                    $net = (float)$r['revenue'] - $ex;
                ?>
                <tr>
                    <td class="cell-primary"><?= date('F Y', strtotime($r['ym'] . '-01')) ?></td>
                    <td style="text-align:center;" class="mono"><?= (int)$r['tx_count'] ?></td>
                    <td class="cell-num cell-primary"><?= format_money($r['revenue']) ?></td>
                    <td class="cell-num" style="color:var(--danger);"><?= format_money($ex) ?></td>
                    <td class="cell-num" style="color:<?= $net >= 0 ? 'var(--success)' : 'var(--danger)' ?>;font-weight:700;"><?= format_money($net) ?></td>
                </tr>
                <?php endforeach; endif; ?>
            </tbody>
        </table>
    </div>
</section>

<script>
const mLabels = <?= json_encode(array_map(fn($r) => date('M Y', strtotime($r['ym'] . '-01')), $salesRows)) ?>;
const mRev    = <?= json_encode(array_map(fn($r) => round((float)$r['revenue'], 2), $salesRows)) ?>;
const mExp    = <?= json_encode(array_map(fn($r) => round((float)($expMap[$r['ym']] ?? 0), 2), $salesRows)) ?>;

new Chart(document.getElementById('monthlyChart'), {
    type: 'bar',
    data: {
        labels: mLabels,
        datasets: [
            { label: 'Revenue', data: mRev, backgroundColor: '#d96b06', borderRadius: 5 },
            { label: 'Expenses', data: mExp, backgroundColor: '#c03227', borderRadius: 5 }
        ]
    },
    options: { responsive: true, maintainAspectRatio: false, scales: { y: { beginAtZero: true } } }
});
</script>

<?php include __DIR__ . '/../../includes/footer.php'; ?>
