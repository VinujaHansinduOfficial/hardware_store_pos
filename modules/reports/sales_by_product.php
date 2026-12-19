<?php
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/helpers.php';

use App\Core\Auth;

Auth::requirePermission($pdo, 'reports.view');

$from = $_GET['from'] ?? date('Y-m-01');
$to   = $_GET['to']   ?? date('Y-m-d');

$stmt = $pdo->prepare("
    SELECT p.id, p.name, p.sku,
           SUM(si.qty) AS total_qty,
           SUM(si.line_total) AS revenue,
           SUM(COALESCE(si.base_qty, si.qty) * p.cost_price) AS est_cost
    FROM sale_items si
    JOIN sales s ON s.id = si.sale_id
    JOIN products p ON p.id = si.product_id
    WHERE DATE(s.sale_date) BETWEEN ? AND ?
    GROUP BY p.id, p.name, p.sku
    ORDER BY revenue DESC
    LIMIT 100
");
$stmt->execute([$from, $to]);
$rows = $stmt->fetchAll();

$pageTitle = page_title('Sales by Product');
include __DIR__ . '/../../includes/header.php';
include __DIR__ . '/../../includes/navbar.php';
?>

<div class="page-head">
    <div>
        <h1 class="page-head__title">Sales by Product</h1>
        <p class="page-head__sub">Best-selling hardware items and gross profit contribution</p>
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

<section class="card">
    <div class="table-responsive" tabindex="0" role="region" aria-label="Sales by product">
        <table class="table table-stack">
            <thead>
                <tr><th>#</th><th>Product</th><th style="text-align:end;">Qty Sold</th><th style="text-align:end;">Revenue</th><th style="text-align:end;">Est. Cost</th><th style="text-align:end;">Est. Profit</th></tr>
            </thead>
            <tbody>
                <?php if (empty($rows)): ?>
                <tr><td colspan="6" style="text-align:center;color:var(--muted);padding:32px;">No product sales found in this range.</td></tr>
                <?php else: foreach ($rows as $i => $r): $prof = (float)$r['revenue'] - (float)$r['est_cost']; ?>
                <tr>
                    <td data-label="#" class="mono" style="color:var(--muted);"><?= $i + 1 ?></td>
                    <td data-label="Product">
                        <div class="cell-primary"><?= e($r['name']) ?></div>
                        <?php if ($r['sku']): ?><div class="cell-sub mono"><?= e($r['sku']) ?></div><?php endif; ?>
                    </td>
                    <td data-label="Qty Sold" class="cell-num"><?= format_qty($r['total_qty']) ?></td>
                    <td data-label="Revenue" class="cell-num cell-primary"><?= format_money($r['revenue']) ?></td>
                    <td data-label="Cost" class="cell-num" style="color:var(--muted);"><?= format_money($r['est_cost']) ?></td>
                    <td data-label="Profit" class="cell-num" style="color:var(--success);font-weight:700;"><?= format_money($prof) ?></td>
                </tr>
                <?php endforeach; endif; ?>
            </tbody>
        </table>
    </div>
</section>

<?php include __DIR__ . '/../../includes/footer.php'; ?>
