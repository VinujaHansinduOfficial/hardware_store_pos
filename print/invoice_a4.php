<?php
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/helpers.php';

use App\Core\Auth;
use App\Core\TenantScope;
use App\Services\SaleService;

Auth::requireLogin();
$tenantId = TenantScope::id($pdo);
$saleId = (int)($_GET['sale_id'] ?? 0);
if ($saleId <= 0) {
    http_response_code(400);
    exit('Invalid sale ID.');
}

$stmt = $pdo->prepare("
    SELECT s.*, c.name AS customer_name, c.company_name, c.phone AS customer_phone, c.address AS customer_address,
           u.full_name AS cashier_name, b.name AS branch_name
    FROM sales s
    LEFT JOIN customers c ON c.id = s.customer_id
    LEFT JOIN users u ON u.id = s.user_id
    LEFT JOIN branches b ON b.id = s.branch_id
    WHERE s.id = ? AND s.tenant_id = ?
");
$stmt->execute([$saleId, $tenantId]);
$sale = $stmt->fetch();
if (!$sale) {
    http_response_code(404);
    exit('Invoice not found.');
}

$itStmt = $pdo->prepare("
    SELECT si.*, p.name AS product_name, p.sku
    FROM sale_items si
    JOIN products p ON p.id = si.product_id
    WHERE si.sale_id = ?
    ORDER BY si.id ASC
");
$itStmt->execute([$saleId]);
$items = $itStmt->fetchAll();

$payments = SaleService::getPayments($pdo, $saleId, $tenantId);
$tpl = SaleService::getReceiptSettings($pdo, $tenantId);
$invNo = $sale['invoice_number'] ?: ('INV-' . str_pad((string)$saleId, 5, '0', STR_PAD_LEFT));
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title>Tax Invoice <?= e($invNo) ?> — <?= e(APP_NAME) ?></title>
    <style>
        * { box-sizing: border-box; margin: 0; padding: 0; }
        body { font-family: 'Segoe UI', system-ui, -apple-system, sans-serif; color: #1c1f26; background: #eef0f4; padding: 20px; font-size: 13px; }
        .toolbar { max-width: 820px; margin: 0 auto 14px; display: flex; gap: 8px; justify-content: flex-end; }
        .btn { padding: 8px 16px; border-radius: 6px; border: 1px solid #cbd5e1; background: #fff; color: #1c1f26; font-weight: 600; cursor: pointer; text-decoration: none; font-size: 13px; }
        .btn-primary { background: #d96b06; border-color: #d96b06; color: #fff; }
        .a4-sheet { max-width: 820px; margin: 0 auto; background: #fff; border: 1px solid #d5cec3; border-radius: 8px; overflow: hidden; box-shadow: 0 8px 28px rgba(0,0,0,0.08); }
        .inv-head { background: #14171f; color: #fff; padding: 26px 32px; border-bottom: 4px solid #d96b06; display: flex; justify-content: space-between; align-items: flex-start; gap: 16px; }
        .inv-brand { font-size: 22px; font-weight: 800; letter-spacing: -0.02em; }
        .inv-sub { font-size: 12px; color: rgba(255,255,255,0.72); margin-top: 4px; line-height: 1.5; }
        .inv-tag { font-size: 20px; font-weight: 800; color: #ff9b3d; text-align: right; }
        .inv-meta { font-family: Consolas, ui-monospace, monospace; font-size: 12px; color: rgba(255,255,255,0.85); text-align: right; margin-top: 4px; line-height: 1.6; }
        .inv-body { padding: 26px 32px; }
        .party-grid { display: flex; justify-content: space-between; gap: 20px; padding-bottom: 18px; margin-bottom: 18px; border-bottom: 1px dashed #cbd5e1; }
        .lbl { font-size: 10px; font-weight: 700; text-transform: uppercase; letter-spacing: 0.08em; color: #64748b; margin-bottom: 4px; }
        table { width: 100%; border-collapse: collapse; margin-bottom: 18px; }
        th { background: #faf8f5; text-align: left; font-size: 11px; text-transform: uppercase; letter-spacing: 0.05em; color: #475569; padding: 9px 10px; border-bottom: 2px solid #d5cec3; }
        td { padding: 9px 10px; border-bottom: 1px solid #eef0f4; vertical-align: top; }
        .num { text-align: right; font-family: Consolas, ui-monospace, monospace; }
        .bottom-grid { display: grid; grid-template-columns: 1fr 310px; gap: 24px; align-items: start; }
        .totals-card { background: #faf8f5; border: 1px solid #d5cec3; border-radius: 6px; padding: 14px 16px; }
        .t-row { display: flex; justify-content: space-between; padding: 4px 0; font-size: 13px; }
        .t-grand { border-top: 2px solid #14171f; margin-top: 8px; padding-top: 10px; font-size: 16px; font-weight: 800; color: #d96b06; }
        .sig-row { display: grid; grid-template-columns: 1fr 1fr; gap: 40px; margin-top: 44px; padding-top: 16px; }
        .sig-line { border-top: 1px solid #94a3b8; padding-top: 6px; font-size: 11px; color: #64748b; text-align: center; }
        .inv-foot { background: #faf8f5; border-top: 1px solid #e2e8f0; padding: 14px 32px; font-size: 11px; color: #64748b; text-align: center; }
        @media print {
            body { background: #fff; padding: 0; }
            .toolbar { display: none !important; }
            .a4-sheet { box-shadow: none; border: none; max-width: 100%; border-radius: 0; }
        }
    </style>
</head>
<body>
<div class="toolbar">
    <button class="btn btn-primary" onclick="window.print()">Print / Save PDF (A4)</button>
    <a class="btn" href="<?= BASE_URL ?>/modules/sales/receipt.php?sale_id=<?= $saleId ?>">← Back to Receipt</a>
</div>

<article class="a4-sheet">
    <header class="inv-head">
        <div>
            <div class="inv-brand"><?= e(APP_NAME) ?></div>
            <div class="inv-sub">
                <?= e($tpl['receipt_header']) ?><br>
                <?php if ($tpl['receipt_address']): ?><?= e($tpl['receipt_address']) ?><br><?php endif; ?>
                <?php if ($tpl['receipt_phone']): ?>Tel: <?= e($tpl['receipt_phone']) ?><?php endif; ?>
                <?php if ($tpl['tax_reg_no']): ?> &middot; <?= e($tpl['tax_label']) ?> Reg: <?= e($tpl['tax_reg_no']) ?><?php endif; ?>
            </div>
        </div>
        <div>
            <div class="inv-tag"><?= (float)$sale['tax_amount'] > 0 ? 'TAX INVOICE' : 'SALES INVOICE' ?></div>
            <div class="inv-meta">
                No: <strong><?= e($invNo) ?></strong><br>
                Date: <?= date('d M Y, H:i', strtotime($sale['sale_date'])) ?><br>
                Status: <strong><?= strtoupper(e($sale['status'])) ?></strong>
                <?php if ($sale['branch_name']): ?><br>Branch: <?= e($sale['branch_name']) ?><?php endif; ?>
            </div>
        </div>
    </header>

    <div class="inv-body">
        <div class="party-grid">
            <div>
                <div class="lbl">Bill To</div>
                <div style="font-size:15px;font-weight:700;"><?= e($sale['customer_name'] ?: 'Walk-in Customer') ?></div>
                <?php if (!empty($sale['company_name'])): ?><div><?= e($sale['company_name']) ?></div><?php endif; ?>
                <?php if (!empty($sale['customer_phone'])): ?><div style="font-family:Consolas,monospace;color:#475569;"><?= e($sale['customer_phone']) ?></div><?php endif; ?>
                <?php if (!empty($sale['customer_address'])): ?><div style="color:#475569;"><?= e($sale['customer_address']) ?></div><?php endif; ?>
            </div>
            <div style="text-align:right;">
                <div class="lbl">Issued By</div>
                <div style="font-weight:600;"><?= e($sale['cashier_name'] ?: 'POS Terminal') ?></div>
                <div style="color:#475569;font-size:12px;">Pricing Tier: <?= strtoupper(e($sale['price_tier'] ?? 'retail')) ?></div>
                <?php if (!empty($sale['exchange_of_sale_id'])): ?>
                <div style="color:#d96b06;font-size:12px;font-weight:600;">Exchange for Sale #<?= str_pad((string)$sale['exchange_of_sale_id'], 5, '0', STR_PAD_LEFT) ?></div>
                <?php endif; ?>
            </div>
        </div>

        <table>
            <thead>
                <tr>
                    <th style="width:5%;">#</th>
                    <th style="width:41%;">Item Description</th>
                    <th class="num" style="width:14%;">Qty / Unit</th>
                    <th class="num" style="width:14%;">Unit Price</th>
                    <th class="num" style="width:11%;">Disc.</th>
                    <th class="num" style="width:15%;">Line Total</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($items as $idx => $it): ?>
                <tr>
                    <td style="color:#64748b;"><?= $idx + 1 ?></td>
                    <td>
                        <strong><?= e($it['product_name']) ?></strong>
                        <?php if (!empty($it['variant_name'])): ?> — <em><?= e($it['variant_name']) ?></em><?php endif; ?>
                        <?php if ($tpl['receipt_show_sku'] && !empty($it['sku'])): ?>
                        <div style="font-size:11px;color:#64748b;font-family:Consolas,monospace;">SKU: <?= e($it['sku']) ?></div>
                        <?php endif; ?>
                    </td>
                    <td class="num"><?= format_qty($it['qty']) ?> <?= e($it['unit_label'] ?: 'pcs') ?></td>
                    <td class="num"><?= number_format((float)$it['unit_price'], 2) ?></td>
                    <td class="num" style="color:#c03227;"><?= (float)$it['item_discount'] > 0 ? number_format((float)$it['item_discount'], 2) : '—' ?></td>
                    <td class="num"><strong><?= number_format((float)$it['line_total'], 2) ?></strong></td>
                </tr>
                <?php endforeach; ?>
            </tbody>
        </table>

        <div class="bottom-grid">
            <div>
                <div class="lbl">Payment Details</div>
                <?php if (!empty($payments)): ?>
                <table style="margin-bottom:8px;">
                    <tbody>
                        <?php foreach ($payments as $p): ?>
                        <tr>
                            <td style="padding:5px 0;"><?= $p['payment_method'] === 'Outstanding' ? 'Credit / On Account' : e($p['payment_method']) ?><?= !empty($p['reference_no']) ? ' (' . e($p['reference_no']) . ')' : '' ?></td>
                            <td class="num" style="padding:5px 0;"><?= CURRENCY ?> <?= number_format((float)$p['amount'], 2) ?></td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
                <?php endif; ?>
                <?php if ((float)($sale['balance_due'] ?? 0) > 0): ?>
                <div style="color:#c03227;font-weight:700;font-size:12px;">Balance Charged to Customer Account: <?= format_money($sale['balance_due']) ?></div>
                <?php endif; ?>
            </div>

            <div class="totals-card">
                <div class="t-row"><span>Subtotal</span><span class="num"><?= format_money($sale['total_amount']) ?></span></div>
                <?php if ((float)$sale['bill_discount'] > 0): ?>
                <div class="t-row" style="color:#c03227;"><span>Invoice Discount</span><span class="num">− <?= format_money($sale['bill_discount']) ?></span></div>
                <?php endif; ?>
                <?php if ((float)$sale['tax_amount'] > 0): ?>
                <div class="t-row"><span><?= e($tpl['tax_label']) ?> (<?= format_qty($sale['tax_rate']) ?>%)</span><span class="num"><?= format_money($sale['tax_amount']) ?></span></div>
                <?php endif; ?>
                <div class="t-row t-grand"><span>Grand Total</span><span class="num"><?= format_money($sale['net_amount']) ?></span></div>
                <div class="t-row" style="font-size:12px;color:#475569;margin-top:4px;"><span>Amount Paid</span><span class="num"><?= format_money($sale['paid_amount']) ?></span></div>
                <?php if ((float)($sale['change_due'] ?? 0) > 0): ?>
                <div class="t-row" style="font-size:12px;color:#157a49;"><span>Change Returned</span><span class="num"><?= format_money($sale['change_due']) ?></span></div>
                <?php endif; ?>
            </div>
        </div>

        <div class="sig-row">
            <div class="sig-line">Authorized Store Signature</div>
            <div class="sig-line">Customer / Receiver Signature</div>
        </div>
    </div>

    <footer class="inv-foot"><?= e($tpl['receipt_footer']) ?></footer>
</article>
</body>
</html>
