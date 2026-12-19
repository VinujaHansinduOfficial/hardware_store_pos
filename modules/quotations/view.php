<?php
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/helpers.php';

use App\Core\Auth;
use App\Core\Flash;
use App\Core\TenantScope;
use App\Services\QuotationService;

Auth::requirePermission($pdo, 'quotations.manage');
$tenantId = TenantScope::id($pdo);

$id = (int)($_GET['id'] ?? $_POST['id'] ?? 0);
$quote = QuotationService::getWithItems($pdo, $id);
if (!$quote || (int)($quote['tenant_id'] ?? 1) !== $tenantId) {
    http_response_code(404);
    exit('Quotation not found.');
}

if (is_post() && isset($_POST['set_status'])) {
    $st = (string)$_POST['set_status'];
    if (in_array($st, ['draft', 'pending', 'sent', 'accepted', 'rejected', 'expired'], true) && $quote['status'] !== 'converted') {
        $pdo->prepare("UPDATE quotations SET status = ? WHERE id = ? AND tenant_id = ?")->execute([$st, $id, $tenantId]);
        Flash::set('success', 'Quotation status updated to ' . ucfirst($st) . '.');
        redirect('view.php?id=' . $id);
    }
}

$pageTitle = page_title('Quotation ' . $quote['quote_number']);
include __DIR__ . '/../../includes/header.php';
include __DIR__ . '/../../includes/navbar.php';
?>

<style>
.quote-sheet {
    background: #fff;
    border: 1px solid var(--border);
    border-radius: var(--radius-lg);
    box-shadow: var(--shadow);
    max-inline-size: 860px;
    margin-inline: auto;
    overflow: hidden;
}
.quote-top {
    background: var(--dark);
    color: #fff;
    padding: 26px 32px;
    border-block-end: 4px solid var(--primary);
    display: flex;
    justify-content: space-between;
    align-items: flex-start;
    flex-wrap: wrap;
    gap: 16px;
}
.quote-body { padding: 28px 32px; }
@media print {
    .quote-sheet { border: none; box-shadow: none; max-inline-size: 100%; }
}
</style>

<div class="page-head">
    <div>
        <h1 class="page-head__title">Quotation <span class="sku-chip"><?= e($quote['quote_number']) ?></span></h1>
        <p class="page-head__sub">Printable A4 estimate &middot; Valid until <?= date('d M Y', strtotime($quote['valid_until'])) ?></p>
    </div>
    <div class="page-head__actions">
        <button type="button" class="btn btn-dark btn-sm" onclick="window.print()">Print / Save PDF</button>
        <?php if ($quote['status'] !== 'converted'): ?>
        <?= post_action_btn('view.php?id=' . $id, ['id' => $id, 'set_status' => 'accepted'], 'Mark Accepted', 'btn btn-outline-secondary btn-sm') ?>
        <?= post_action_btn('view.php?id=' . $id, ['id' => $id, 'set_status' => 'rejected'], 'Mark Rejected', 'btn btn-outline-secondary btn-sm') ?>
        <a href="<?= BASE_URL ?>/modules/sales/pos.php?quote_id=<?= $id ?>" class="btn btn-primary btn-sm">Convert to Sale in POS</a>
        <?php elseif (!empty($quote['converted_sale_id'])): ?>
        <a href="<?= BASE_URL ?>/modules/sales/receipt.php?sale_id=<?= (int)$quote['converted_sale_id'] ?>" class="btn btn-success btn-sm">View Converted Sale</a>
        <?php endif; ?>
        <a href="index.php" class="btn btn-outline-secondary btn-sm">← All Quotations</a>
    </div>
</div>

<article class="quote-sheet">
    <div class="quote-top">
        <div>
            <div style="font-family:var(--font-display);font-size:1.45rem;font-weight:800;"><?= e(APP_NAME) ?></div>
            <div style="font-family:var(--font-mono);font-size:0.78rem;color:rgba(255,255,255,0.65);margin-top:4px;">Hardware &amp; Building Supplies</div>
        </div>
        <div style="text-align:end;">
            <div style="font-family:var(--font-display);font-size:1.3rem;font-weight:800;color:#ff9b3d;">QUOTATION</div>
            <div class="mono" style="font-size:0.9rem;"><?= e($quote['quote_number']) ?></div>
            <div style="font-size:0.76rem;color:rgba(255,255,255,0.65);">Date: <?= date('d M Y', strtotime($quote['quote_date'])) ?></div>
        </div>
    </div>

    <div class="quote-body">
        <div style="display:flex;justify-content:space-between;flex-wrap:wrap;gap:16px;padding-bottom:18px;margin-bottom:18px;border-bottom:1px dashed var(--border);">
            <div>
                <div style="font-size:0.7rem;text-transform:uppercase;letter-spacing:0.08em;color:var(--muted);font-weight:700;">Prepared For</div>
                <div style="font-size:1rem;font-weight:700;margin-top:2px;"><?= e($quote['customer_name']) ?></div>
                <?php if ($quote['customer_phone']): ?>
                <div class="mono" style="font-size:0.82rem;color:var(--muted);"><?= e($quote['customer_phone']) ?></div>
                <?php endif; ?>
            </div>
            <div style="text-align:end;">
                <div style="font-size:0.7rem;text-transform:uppercase;letter-spacing:0.08em;color:var(--muted);font-weight:700;">Validity &amp; Status</div>
                <div style="font-weight:700;margin-top:2px;">Valid Until: <?= date('d M Y', strtotime($quote['valid_until'])) ?></div>
                <div style="margin-top:4px;"><span class="sku-chip"><?= strtoupper(e($quote['status'])) ?></span></div>
            </div>
        </div>

        <table class="table" style="margin-bottom:18px;">
            <thead>
                <tr>
                    <th>#</th>
                    <th>Description</th>
                    <th style="text-align:end;">Qty</th>
                    <th style="text-align:end;">Unit Price</th>
                    <th style="text-align:end;">Disc.</th>
                    <th style="text-align:end;">Line Total</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($quote['items'] as $idx => $it): ?>
                <tr>
                    <td class="mono" style="color:var(--muted);"><?= $idx + 1 ?></td>
                    <td>
                        <div class="cell-primary"><?= e($it['product_name']) ?></div>
                        <?php if ($it['sku']): ?><div class="cell-sub mono"><?= e($it['sku']) ?></div><?php endif; ?>
                    </td>
                    <td class="cell-num"><?= format_qty($it['qty']) ?> <?= e($it['unit_label']) ?></td>
                    <td class="cell-num"><?= format_money($it['unit_price']) ?></td>
                    <td class="cell-num" style="color:var(--muted);"><?= $it['item_discount'] > 0 ? format_money($it['item_discount']) : '—' ?></td>
                    <td class="cell-num cell-primary"><?= format_money($it['line_total']) ?></td>
                </tr>
                <?php endforeach; ?>
            </tbody>
        </table>

        <div style="max-inline-size:320px;margin-inline-start:auto;background:var(--surface-subtle);border:1px solid var(--border);border-radius:var(--radius);padding:14px 16px;">
            <div style="display:flex;justify-content:space-between;padding:4px 0;font-size:0.86rem;">
                <span style="color:var(--muted);">Subtotal</span>
                <span class="mono"><?= format_money($quote['subtotal']) ?></span>
            </div>
            <?php if ((float)$quote['discount'] > 0): ?>
            <div style="display:flex;justify-content:space-between;padding:4px 0;font-size:0.86rem;">
                <span style="color:var(--muted);">Quotation Discount</span>
                <span class="mono" style="color:var(--danger);">− <?= format_money($quote['discount']) ?></span>
            </div>
            <?php endif; ?>
            <?php if ((float)($quote['tax_amount'] ?? 0) > 0): ?>
            <div style="display:flex;justify-content:space-between;padding:4px 0;font-size:0.86rem;">
                <span style="color:var(--muted);">Tax / VAT (<?= format_qty($quote['tax_rate'] ?? 0) ?>%)</span>
                <span class="mono"><?= format_money($quote['tax_amount']) ?></span>
            </div>
            <?php endif; ?>
            <?php if ((float)($quote['transport_charge'] ?? 0) > 0): ?>
            <div style="display:flex;justify-content:space-between;padding:4px 0;font-size:0.86rem;">
                <span style="color:var(--muted);">Transport / Delivery</span>
                <span class="mono"><?= format_money($quote['transport_charge']) ?></span>
            </div>
            <?php endif; ?>
            <div style="display:flex;justify-content:space-between;padding-top:10px;margin-top:6px;border-top:1.5px solid var(--border);font-family:var(--font-display);font-weight:800;font-size:1.15rem;">
                <span>Total Estimate</span>
                <span style="color:var(--primary);"><?= format_money($quote['total_amount']) ?></span>
            </div>
        </div>

        <?php if (!empty($quote['notes'])): ?>
        <div style="margin-top:20px;padding-top:14px;border-top:1px dashed var(--border);font-size:0.84rem;color:var(--muted);">
            <strong>Notes &amp; Terms:</strong><br><?= nl2br(e($quote['notes'])) ?>
        </div>
        <?php endif; ?>
    </div>
</article>

<?php include __DIR__ . '/../../includes/footer.php'; ?>
