<?php
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/helpers.php';

use App\Core\Auth;

Auth::requirePermission($pdo, 'reports.view');

$from = $_GET['from'] ?? date('Y-m-01');
$to   = $_GET['to']   ?? date('Y-m-d');

$stmt = $pdo->prepare("
    SELECT s.name AS supplier_name,
           COUNT(po.id) AS po_count,
           COALESCE(SUM(po.total_amount), 0) AS total_ordered,
           COALESCE(SUM(po.paid_amount), 0) AS total_paid,
           COALESCE(SUM(po.outstanding_amount), 0) AS total_due
    FROM purchases po
    JOIN suppliers s ON s.id = po.supplier_id
    WHERE DATE(po.purchase_date) BETWEEN ? AND ?
    GROUP BY po.supplier_id, s.name
    ORDER BY total_ordered DESC
");
$stmt->execute([$from, $to]);
$rows = $stmt->fetchAll();

$pageTitle = page_title('Purchase Report');
include __DIR__ . '/../../includes/header.php';
include __DIR__ . '/../../includes/navbar.php';
?>

<div class="page-head">
    <div>
        <h1 class="page-head__title">Purchase &amp; Procurement Report</h1>
        <p class="page-head__sub">Supplier procurement volume from <?= date('d M Y', strtotime($from)) ?> to <?= date('d M Y', strtotime($to)) ?></p>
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
    <div class="table-responsive">
        <table class="table table-stack">
            <thead>
                <tr><th>Supplier</th><th style="text-align:center;">POs</th><th style="text-align:end;">Total Ordered</th><th style="text-align:end;">Paid</th><th style="text-align:end;">Outstanding</th></tr>
            </thead>
            <tbody>
                <?php if (empty($rows)): ?>
                <tr><td colspan="5" style="text-align:center;color:var(--muted);padding:32px;">No purchase orders in this period.</td></tr>
                <?php else: foreach ($rows as $r): ?>
                <tr>
                    <td data-label="Supplier" class="cell-primary"><?= e($r['supplier_name']) ?></td>
                    <td data-label="POs" style="text-align:center;" class="mono"><?= (int)$r['po_count'] ?></td>
                    <td data-label="Total" class="cell-num cell-primary"><?= format_money($r['total_ordered']) ?></td>
                    <td data-label="Paid" class="cell-num" style="color:var(--success);"><?= format_money($r['total_paid']) ?></td>
                    <td data-label="Outstanding" class="cell-num" style="color:var(--danger);"><?= format_money($r['total_due']) ?></td>
                </tr>
                <?php endforeach; endif; ?>
            </tbody>
        </table>
    </div>
</section>

<?php include __DIR__ . '/../../includes/footer.php'; ?>
