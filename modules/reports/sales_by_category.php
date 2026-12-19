<?php
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/helpers.php';

use App\Core\Auth;

Auth::requirePermission($pdo, 'reports.view');

$from = $_GET['from'] ?? date('Y-m-01');
$to   = $_GET['to']   ?? date('Y-m-d');

$stmt = $pdo->prepare("
    SELECT COALESCE(c.name, 'Uncategorized') AS category_name,
           SUM(si.qty) AS total_qty,
           SUM(si.line_total) AS revenue,
           SUM(COALESCE(si.base_qty, si.qty) * p.cost_price) AS est_cost
    FROM sale_items si
    JOIN sales s ON s.id = si.sale_id
    JOIN products p ON p.id = si.product_id
    LEFT JOIN categories c ON c.id = p.category_id
    WHERE DATE(s.sale_date) BETWEEN ? AND ?
    GROUP BY p.category_id, c.name
    ORDER BY revenue DESC
");
$stmt->execute([$from, $to]);
$rows = $stmt->fetchAll();

$pageTitle = page_title('Sales by Category');
include __DIR__ . '/../../includes/header.php';
include __DIR__ . '/../../includes/navbar.php';
?>
<script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.4/dist/chart.umd.min.js"></script>

<div class="page-head">
    <div>
        <h1 class="page-head__title">Sales by Category</h1>
        <p class="page-head__sub"><?= date('d M Y', strtotime($from)) ?> — <?= date('d M Y', strtotime($to)) ?></p>
    </div>
    <div class="page-head__actions">
        <form method="get" style="display:flex;gap:6px;align-items:center;">
            <input type="date" name="from" value="<?= e($from) ?>" class="form-control" style="height:36px;width:auto;">
            <input type="date" name="to" value="<?= e($to) ?>" class="form-control" style="height:36px;width:auto;">
            <button type="submit" class="btn btn-primary btn-sm">Apply</button>
        </form>
    </div>
</div>

<?php include __DIR__ . '/_nav.php'; ?>

<div style="display:grid;grid-template-columns:1.25fr 1fr;gap:18px;align-items:start;">
    <section class="card">
        <div class="table-responsive">
            <table class="table">
                <thead>
                    <tr><th>Category</th><th style="text-align:end;">Units Sold</th><th style="text-align:end;">Revenue</th><th style="text-align:end;">Est. Profit</th></tr>
                </thead>
                <tbody>
                    <?php if (empty($rows)): ?>
                    <tr><td colspan="4" style="text-align:center;color:var(--muted);padding:32px;">No sales data for this range.</td></tr>
                    <?php else: foreach ($rows as $r): $prof = (float)$r['revenue'] - (float)$r['est_cost']; ?>
                    <tr>
                        <td class="cell-primary"><?= e($r['category_name']) ?></td>
                        <td class="cell-num"><?= format_qty($r['total_qty']) ?></td>
                        <td class="cell-num cell-primary"><?= format_money($r['revenue']) ?></td>
                        <td class="cell-num" style="color:var(--success);font-weight:700;"><?= format_money($prof) ?></td>
                    </tr>
                    <?php endforeach; endif; ?>
                </tbody>
            </table>
        </div>
    </section>

    <section class="card">
        <div class="card-header"><h2 class="card-header__title">Revenue Share</h2></div>
        <div class="card-body" style="height:280px;"><canvas id="catPieChart"></canvas></div>
    </section>
</div>

<?php if (!empty($rows)): ?>
<script>
new Chart(document.getElementById('catPieChart'), {
    type: 'doughnut',
    data: {
        labels: <?= json_encode(array_column($rows, 'category_name')) ?>,
        datasets: [{
            data: <?= json_encode(array_map(fn($r) => round((float)$r['revenue'], 2), $rows)) ?>,
            backgroundColor: ['#d96b06', '#1d5bbf', '#157a49', '#b56507', '#c03227', '#636b7a', '#8b5cf6', '#0ea5e9']
        }]
    },
    options: { responsive: true, maintainAspectRatio: false }
});
</script>
<?php endif; ?>

<?php include __DIR__ . '/../../includes/footer.php'; ?>
