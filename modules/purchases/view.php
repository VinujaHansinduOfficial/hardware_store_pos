<?php
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/helpers.php';

use App\Core\Auth;
use App\Core\TenantScope;

Auth::requirePermission($pdo, 'purchases.manage');
$tenantId = TenantScope::id($pdo);

$poId = (int)($_GET['id'] ?? 0);
$st = $pdo->prepare("
    SELECT po.*, s.name AS supplier_name, s.phone AS supplier_phone, s.address AS supplier_address,
           u.full_name AS created_by_name
    FROM purchases po
    JOIN suppliers s ON s.id = po.supplier_id
    LEFT JOIN users u ON u.id = po.user_id
    WHERE po.id = ? AND po.tenant_id = ?
");
$st->execute([$poId, $tenantId]);
$po = $st->fetch();
if (!$po) {
    http_response_code(404);
    exit('Purchase Order / Supplier Invoice not found.');
}

$itStmt = $pdo->prepare("
    SELECT pi.*, p.name AS product_name, p.sku, COALESCE(u.short_name, 'pcs') AS unit_short
    FROM purchase_items pi
    JOIN products p ON p.id = pi.product_id
    LEFT JOIN units u ON u.id = p.unit_id
    WHERE pi.purchase_id = ?
    ORDER BY pi.id ASC
");
$itStmt->execute([$poId]);
$items = $itStmt->fetchAll();

$gStmt = $pdo->prepare("
    SELECT g.*, usr.full_name AS received_by_name
    FROM grns g
    LEFT JOIN users usr ON usr.id = g.received_by
    WHERE g.purchase_id = ?
    ORDER BY g.received_date DESC
");
$gStmt->execute([$poId]);
$grns = $gStmt->fetchAll();

$totalReceivedVal = array_sum(array_column($grns, 'total_received_value'));

$pageTitle = page_title('PO & Supplier Invoice ' . $po['po_number']);
include __DIR__ . '/../../includes/header.php';
include __DIR__ . '/../../includes/navbar.php';
?>

<style>
.po-sheet { background:#fff; border:1px solid var(--border); border-radius:var(--radius-lg); box-shadow:var(--shadow); max-inline-size:900px; margin-inline:auto; overflow:hidden; }
.po-top { background:var(--dark); color:#fff; padding:24px 30px; border-block-end:4px solid var(--primary); display:flex; justify-content:space-between; flex-wrap:wrap; gap:14px; }
.po-body { padding:26px 30px; }
@media print { .po-sheet { border:none; box-shadow:none; max-inline-size:100%; } }
</style>

<div class="page-head no-print">
    <div>
        <h1 class="page-head__title">Purchase Order &amp; Supplier Invoice <span class="sku-chip"><?= e($po['po_number']) ?></span></h1>
        <p class="page-head__sub">Printable PO, received GRN reconciliation, and supplier invoice reference</p>
    </div>
    <div class="page-head__actions">
        <button type="button" class="btn btn-dark btn-sm" onclick="window.print()">Print / Save PDF</button>
        <?php if ($po['status'] !== 'received'): ?>
        <a href="grn.php?po_id=<?= $poId ?>" class="btn btn-primary btn-sm">Receive GRN</a>
        <?php endif; ?>
        <a href="<?= BASE_URL ?>/modules/suppliers/history.php?id=<?= (int)$po['supplier_id'] ?>" class="btn btn-outline-secondary btn-sm">Supplier Statement</a>
        <a href="orders.php" class="btn btn-outline-secondary btn-sm">← Purchase Orders</a>
    </div>
</div>

<article class="po-sheet">
    <div class="po-top">
        <div>
            <div style="font-family:var(--font-display);font-size:1.35rem;font-weight:800;"><?= e(APP_NAME) ?></div>
            <div class="mono" style="font-size:0.78rem;color:rgba(255,255,255,0.68);margin-top:4px;">Purchase Order &amp; Goods Receipt Record</div>
        </div>
        <div style="text-align:end;">
            <div style="font-family:var(--font-display);font-size:1.2rem;font-weight:800;color:#ff9b3d;"><?= e($po['po_number']) ?></div>
            <?php if (!empty($po['supplier_invoice_no'])): ?>
            <div class="mono" style="font-size:0.84rem;">Supplier Inv: <?= e($po['supplier_invoice_no']) ?></div>
            <?php endif; ?>
            <div style="font-size:0.76rem;color:rgba(255,255,255,0.7);">Date: <?= date('d M Y', strtotime($po['purchase_date'])) ?> &middot; Status: <?= strtoupper(e($po['status'])) ?></div>
        </div>
    </div>

    <div class="po-body">
        <div style="display:flex;justify-content:space-between;flex-wrap:wrap;gap:16px;padding-bottom:16px;margin-bottom:16px;border-bottom:1px dashed var(--border);">
            <div>
                <div style="font-size:0.7rem;text-transform:uppercase;letter-spacing:0.08em;color:var(--muted);font-weight:700;">Supplier</div>
                <div style="font-size:1rem;font-weight:700;margin-top:2px;"><?= e($po['supplier_name']) ?></div>
                <?php if ($po['supplier_phone']): ?><div class="mono" style="font-size:0.82rem;color:var(--muted);"><?= e($po['supplier_phone']) ?></div><?php endif; ?>
                <?php if ($po['supplier_address']): ?><div style="font-size:0.82rem;color:var(--muted);"><?= e($po['supplier_address']) ?></div><?php endif; ?>
            </div>
            <div style="text-align:end;">
                <div style="font-size:0.7rem;text-transform:uppercase;letter-spacing:0.08em;color:var(--muted);font-weight:700;">Financial Summary</div>
                <div class="mono" style="font-size:0.84rem;margin-top:2px;">PO Value: <strong><?= format_money($po['total_amount']) ?></strong></div>
                <div class="mono" style="font-size:0.84rem;color:var(--success);">Paid on PO: <?= format_money($po['paid_amount']) ?></div>
                <div class="mono" style="font-size:0.84rem;color:var(--danger);">Unpaid Balance: <strong><?= format_money($po['outstanding_amount']) ?></strong></div>
            </div>
        </div>

        <table class="table" style="margin-bottom:18px;">
            <thead>
                <tr>
                    <th>#</th>
                    <th>Product</th>
                    <th style="text-align:end;">Ordered</th>
                    <th style="text-align:end;">Received</th>
                    <th style="text-align:end;">Unit Cost</th>
                    <th style="text-align:end;">Line Total</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($items as $i => $it): ?>
                <tr>
                    <td class="mono" style="color:var(--muted);"><?= $i + 1 ?></td>
                    <td>
                        <div class="cell-primary"><?= e($it['product_name']) ?></div>
                        <?php if ($it['sku']): ?><div class="cell-sub mono"><?= e($it['sku']) ?></div><?php endif; ?>
                    </td>
                    <td class="cell-num"><?= format_qty($it['qty']) ?> <?= e($it['unit_short']) ?></td>
                    <td class="cell-num" style="color:var(--success);font-weight:700;"><?= format_qty($it['received_qty']) ?> <?= e($it['unit_short']) ?></td>
                    <td class="cell-num"><?= format_money($it['unit_cost']) ?></td>
                    <td class="cell-num cell-primary"><?= format_money($it['line_total']) ?></td>
                </tr>
                <?php endforeach; ?>
            </tbody>
        </table>

        <?php if (!empty($grns)): ?>
        <div style="margin-top:20px;padding-top:16px;border-top:1px solid var(--border);">
            <div style="font-size:0.74rem;text-transform:uppercase;letter-spacing:0.08em;color:var(--muted);font-weight:700;margin-bottom:8px;">Linked Goods Received Notes &amp; Supplier Invoices</div>
            <table class="table">
                <thead><tr><th>GRN #</th><th>Supplier Invoice #</th><th>Received Date</th><th>Received By</th><th style="text-align:end;">Value</th></tr></thead>
                <tbody>
                    <?php foreach ($grns as $g): ?>
                    <tr>
                        <td class="mono cell-primary"><?= e($g['grn_number']) ?></td>
                        <td class="mono"><?= !empty($g['supplier_invoice_no']) ? e($g['supplier_invoice_no']) : '—' ?></td>
                        <td class="mono" style="color:var(--muted);"><?= date('d M Y H:i', strtotime($g['received_date'])) ?></td>
                        <td><?= e($g['received_by_name'] ?: 'Staff') ?></td>
                        <td class="cell-num cell-primary"><?= format_money($g['total_received_value']) ?></td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
            <div style="text-align:end;font-family:var(--font-mono);font-size:0.86rem;margin-top:6px;">
                Total Received via GRN: <strong><?= format_money($totalReceivedVal) ?></strong>
            </div>
        </div>
        <?php endif; ?>

        <?php if (!empty($po['notes'])): ?>
        <div style="margin-top:18px;padding-top:12px;border-top:1px dashed var(--border);font-size:0.84rem;color:var(--muted);">
            <strong>Notes:</strong> <?= nl2br(e($po['notes'])) ?>
        </div>
        <?php endif; ?>
    </div>
</article>

<?php include __DIR__ . '/../../includes/footer.php'; ?>
