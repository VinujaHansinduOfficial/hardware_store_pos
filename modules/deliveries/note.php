<?php
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/helpers.php';

use App\Core\Auth;

Auth::requirePermission($pdo, 'deliveries.manage');

$id = (int)($_GET['id'] ?? 0);
$st = $pdo->prepare("SELECT * FROM deliveries WHERE id = ?");
$st->execute([$id]);
$dlv = $st->fetch();
if (!$dlv) { die('Delivery order not found.'); }

$items = [];
if (!empty($dlv['sale_id'])) {
    $it = $pdo->prepare("
        SELECT si.qty, si.unit_label, si.variant_name, p.name AS product_name, p.sku
        FROM sale_items si
        JOIN products p ON p.id = si.product_id
        WHERE si.sale_id = ?
    ");
    $it->execute([(int)$dlv['sale_id']]);
    $items = $it->fetchAll();
}

$pageTitle = page_title('Delivery Note ' . $dlv['delivery_number']);
include __DIR__ . '/../../includes/header.php';
include __DIR__ . '/../../includes/navbar.php';
?>

<div class="page-head">
    <div>
        <h1 class="page-head__title">Delivery Note <span class="sku-chip"><?= e($dlv['delivery_number']) ?></span></h1>
        <p class="page-head__sub">Printable dispatch challan &amp; recipient sign-off sheet</p>
    </div>
    <div class="page-head__actions">
        <button type="button" class="btn btn-dark btn-sm" onclick="window.print()">Print Delivery Note</button>
        <a href="index.php" class="btn btn-outline-secondary btn-sm">← Dispatch Queue</a>
    </div>
</div>

<article class="card" style="max-inline-size:820px;margin-inline:auto;">
    <div class="card-header" style="background:var(--dark);color:#fff;border-bottom:3px solid var(--primary);">
        <div>
            <div style="font-family:var(--font-display);font-weight:800;font-size:1.25rem;"><?= e(APP_NAME) ?></div>
            <div style="font-size:0.75rem;color:rgba(255,255,255,0.65);font-family:var(--font-mono);">GOODS DISPATCH / DELIVERY NOTE</div>
        </div>
        <div style="text-align:end;" class="mono">
            <div style="font-weight:700;color:#ff9b3d;"><?= e($dlv['delivery_number']) ?></div>
            <div style="font-size:0.78rem;color:rgba(255,255,255,0.7);">Date: <?= date('d M Y', strtotime($dlv['scheduled_date'])) ?></div>
        </div>
    </div>
    <div class="card-body">
        <div style="display:grid;grid-template-columns:1fr 1fr;gap:16px;padding-bottom:16px;margin-bottom:16px;border-bottom:1px dashed var(--border);">
            <div>
                <div style="font-size:0.7rem;text-transform:uppercase;color:var(--muted);font-weight:700;">Deliver To</div>
                <div style="font-weight:700;margin-top:2px;"><?= e($dlv['customer_name']) ?></div>
                <?php if ($dlv['customer_phone']): ?><div class="mono" style="font-size:0.82rem;"><?= e($dlv['customer_phone']) ?></div><?php endif; ?>
                <div style="font-size:0.85rem;color:var(--ink-secondary);margin-top:4px;"><?= nl2br(e($dlv['delivery_address'])) ?></div>
            </div>
            <div style="text-align:end;">
                <div style="font-size:0.7rem;text-transform:uppercase;color:var(--muted);font-weight:700;">Dispatch Info</div>
                <div>Driver: <strong><?= e($dlv['driver_name'] ?: '—') ?></strong></div>
                <div class="mono">Vehicle: <?= e($dlv['vehicle_no'] ?: '—') ?></div>
                <?php if ($dlv['sale_id']): ?><div class="mono">Ref Invoice: #<?= str_pad((string)$dlv['sale_id'], 5, '0', STR_PAD_LEFT) ?></div><?php endif; ?>
                <div style="margin-top:4px;"><span class="sku-chip"><?= strtoupper(str_replace('_', ' ', e($dlv['status']))) ?></span></div>
            </div>
        </div>

        <?php if (!empty($items)): ?>
        <table class="table" style="margin-bottom:20px;">
            <thead><tr><th>#</th><th>Item Description</th><th>SKU</th><th style="text-align:end;">Qty to Deliver</th><th style="text-align:center;">Checked</th></tr></thead>
            <tbody>
                <?php foreach ($items as $i => $it): ?>
                <tr>
                    <td class="mono"><?= $i + 1 ?></td>
                    <td class="cell-primary">
                        <?= e($it['product_name']) ?>
                        <?= !empty($it['variant_name']) ? ' <span class="sku-chip">' . e($it['variant_name']) . '</span>' : '' ?>
                    </td>
                    <td class="mono"><?= e($it['sku'] ?: '—') ?></td>
                    <td class="cell-num cell-primary"><?= format_qty($it['qty']) ?> <?= e($it['unit_label'] ?: 'pcs') ?></td>
                    <td style="text-align:center;">☐</td>
                </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
        <?php endif; ?>

        <?php if (!empty($dlv['notes'])): ?>
        <div style="margin-bottom:24px;font-size:0.86rem;"><strong>Delivery Notes:</strong> <?= e($dlv['notes']) ?></div>
        <?php endif; ?>

        <div style="display:grid;grid-template-columns:1fr 1fr;gap:32px;margin-top:36px;padding-top:16px;border-top:1px solid var(--border);font-size:0.82rem;color:var(--muted);">
            <div><div style="border-bottom:1px solid #999;height:28px;margin-bottom:4px;"></div>Dispatched By (Store Signature)</div>
            <div><div style="border-bottom:1px solid #999;height:28px;margin-bottom:4px;"></div>Received in Good Condition (Customer / Site Sign)</div>
        </div>
    </div>
</article>

<?php include __DIR__ . '/../../includes/footer.php'; ?>
