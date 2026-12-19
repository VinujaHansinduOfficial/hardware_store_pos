<?php
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/helpers.php';

use App\Core\Auth;
use App\Core\TenantScope;

Auth::requirePermission($pdo, 'purchases.manage');
$tenantId = TenantScope::id($pdo);

$oStmt = $pdo->prepare("
    SELECT po.*,
           s.name AS supplier_name,
           (SELECT COUNT(*) FROM purchase_items pi WHERE pi.purchase_id = po.id) AS line_count,
           (SELECT COUNT(*) FROM grns g WHERE g.purchase_id = po.id) AS grn_count
    FROM purchases po
    JOIN suppliers s ON s.id = po.supplier_id
    WHERE po.tenant_id = ?
    ORDER BY po.purchase_date DESC, po.id DESC
    LIMIT 200
");
$oStmt->execute([$tenantId]);
$orders = $oStmt->fetchAll();

$totalPoVal = array_sum(array_column($orders, 'total_amount'));
$openPos = count(array_filter($orders, fn($o) => in_array($o['status'], ['pending', 'partial'], true)));

$pageTitle = page_title('Purchase Orders');
include __DIR__ . '/../../includes/header.php';
include __DIR__ . '/../../includes/navbar.php';
?>

<div class="page-head">
    <div>
        <h1 class="page-head__title">Purchase Orders &amp; GRN</h1>
        <p class="page-head__sub">Create supplier purchase orders and receive stock via Goods Received Notes</p>
    </div>
    <div class="page-head__actions">
        <a href="requisitions.php" class="btn btn-outline-secondary">Requisitions &amp; Approvals</a>
        <a href="price_comparison.php" class="btn btn-outline-secondary">Price Compare &amp; Reorder</a>
        <a href="returns.php" class="btn btn-outline-secondary">Purchase Returns</a>
        <a href="grn.php" class="btn btn-outline-secondary">Receive Goods (GRN)</a>
        <a href="<?= BASE_URL ?>/modules/suppliers/payments.php" class="btn btn-outline-secondary">Supplier Payments</a>
        <a href="purchase_order.php" class="btn btn-primary">+ New Purchase Order</a>
    </div>
</div>

<section class="kpi-grid">
    <div class="kpi-card kpi-card--info">
        <div>
            <div class="kpi-card__label">Total Purchase Orders</div>
            <div class="kpi-card__value"><?= number_format(count($orders)) ?></div>
            <div class="kpi-card__meta"><?= $openPos ?> awaiting / partial delivery</div>
        </div>
    </div>
    <div class="kpi-card kpi-card--primary">
        <div>
            <div class="kpi-card__label">Total Order Value</div>
            <div class="kpi-card__value" style="color:var(--primary);"><?= format_money($totalPoVal) ?></div>
            <div class="kpi-card__meta">Across recorded purchase orders</div>
        </div>
    </div>
</section>

<section class="card">
    <div class="card-header">
        <h2 class="card-header__title">Purchase Orders</h2>
        <span class="toolbar-meta"><?= count($orders) ?> orders</span>
    </div>

    <?php if (empty($orders)): ?>
    <div class="empty-state">
        <div class="empty-state__title">No purchase orders yet</div>
        <div class="empty-state__desc">Create a purchase order to restock hardware inventory from your suppliers.</div>
        <a href="purchase_order.php" class="btn btn-primary btn-sm">Create First Purchase Order</a>
    </div>
    <?php else: ?>
    <div class="table-responsive" tabindex="0" role="region" aria-label="Purchase orders table">
        <table class="table table-stack">
            <thead>
                <tr>
                    <th>PO Number</th>
                    <th>Date</th>
                    <th>Supplier</th>
                    <th style="text-align:center;">Items / GRNs</th>
                    <th style="text-align:end;">Total</th>
                    <th>Status</th>
                    <th>Actions</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($orders as $po):
                    $st = strtolower($po['status'] ?? 'pending');
                    $cls = $st === 'received' ? 'status-badge--success'
                         : ($st === 'partial' ? 'status-badge--info' : 'status-badge--warning');
                ?>
                <tr>
                    <td data-label="PO #" class="mono cell-primary" style="color:var(--primary);">
                        <?= e($po['po_number'] ?: ('PO-' . $po['id'])) ?>
                        <?php if (!empty($po['supplier_invoice_no'])): ?><div class="cell-sub mono">Inv: <?= e($po['supplier_invoice_no']) ?></div><?php endif; ?>
                    </td>
                    <td data-label="Date" class="mono" style="color:var(--muted);"><?= date('d M Y', strtotime($po['purchase_date'])) ?></td>
                    <td data-label="Supplier" class="cell-primary"><?= e($po['supplier_name']) ?></td>
                    <td data-label="Items" style="text-align:center;" class="mono"><?= (int)$po['line_count'] ?> / <?= (int)$po['grn_count'] ?></td>
                    <td data-label="Total" class="cell-num cell-primary"><?= format_money($po['total_amount']) ?></td>
                    <td data-label="Status"><span class="status-badge <?= $cls ?>"><?= ucfirst(e($st)) ?></span></td>
                    <td data-label="Actions">
                        <div class="module-actions">
                            <a href="view.php?id=<?= (int)$po['id'] ?>" class="btn btn-sm btn-outline-secondary">Invoice / PO</a>
                            <?php if ($st !== 'received'): ?>
                            <a href="grn.php?po_id=<?= (int)$po['id'] ?>" class="btn btn-sm btn-primary">Receive GRN</a>
                            <?php endif; ?>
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
