<?php
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/helpers.php';

use App\Core\Auth;
use App\Core\ErrorHandler;
use App\Core\Flash;
use App\Core\TenantScope;
use App\Services\QuotationService;
use App\Services\SaleService;

Auth::requirePermission($pdo, 'quotations.manage');
$tenantId = TenantScope::id($pdo);
$defaultTaxRate = SaleService::getStoreTaxRate($pdo, $tenantId);

$cSt = $pdo->prepare("SELECT id, name, phone FROM customers WHERE is_active = 1 AND tenant_id = ? ORDER BY name ASC");
$cSt->execute([$tenantId]);
$customers = $cSt->fetchAll();

$pSt = $pdo->prepare("
    SELECT p.id, p.name, p.sku, p.unit_id, p.selling_price, p.stock_qty, COALESCE(u.short_name, 'pcs') AS unit_short
    FROM products p
    LEFT JOIN units u ON u.id = p.unit_id
    WHERE p.is_active = 1 AND p.tenant_id = ?
    ORDER BY p.name ASC
");
$pSt->execute([$tenantId]);
$products = $pSt->fetchAll();

$error = '';
if (is_post()) {
    $cid        = (int)($_POST['customer_id'] ?? 0) ?: null;
    $custName   = trim($_POST['customer_name'] ?? 'Walk-in Customer');
    $custPhone  = trim($_POST['customer_phone'] ?? '');
    $validUntil = $_POST['valid_until'] ?? date('Y-m-d', strtotime('+14 days'));
    $discount   = (float)($_POST['discount'] ?? 0);
    $transport  = (float)($_POST['transport_charge'] ?? 0);
    $taxRate    = (float)($_POST['tax_rate'] ?? $defaultTaxRate);
    $initStatus = (string)($_POST['status'] ?? 'sent');
    $notes      = trim($_POST['notes'] ?? '');

    $items = [];
    foreach (($_POST['product_id'] ?? []) as $i => $pid) {
        $pid = (int)$pid;
        $qty = (float)($_POST['qty'][$i] ?? 0);
        if ($pid <= 0 || $qty <= 0) continue;
        $items[] = [
            'product_id'    => $pid,
            'unit_id'       => (int)($_POST['unit_id'][$i] ?? 0) ?: null,
            'unit_label'    => trim($_POST['unit_label'][$i] ?? 'pcs'),
            'qty'           => $qty,
            'unit_price'    => (float)($_POST['unit_price'][$i] ?? 0),
            'item_discount' => (float)($_POST['item_discount'][$i] ?? 0),
        ];
    }

    try {
        $qid = QuotationService::create($pdo, $cid, $custName, $custPhone, $validUntil, $discount, $items, $notes, Auth::id(), $transport, $taxRate, $initStatus, null, $tenantId);
        Flash::set('success', 'Quotation created successfully.');
        redirect('view.php?id=' . $qid);
    } catch (RuntimeException $e) {
        $error = $e->getMessage();
    } catch (Throwable $e) {
        ErrorHandler::log('QUOTE_CREATE_ERR', $e->getMessage());
        $error = 'Unable to save quotation.';
    }
}

$pageTitle = page_title('New Quotation');
include __DIR__ . '/../../includes/header.php';
include __DIR__ . '/../../includes/navbar.php';
?>

<div class="page-head">
    <div>
        <h1 class="page-head__title">Create Quotation</h1>
        <p class="page-head__sub">Build an itemized hardware estimate with validity date and custom pricing</p>
    </div>
    <div class="page-head__actions">
        <a href="index.php" class="btn btn-outline-secondary btn-sm">← All Quotations</a>
    </div>
</div>

<?php if ($error !== ''): ?><div class="alert alert-danger"><?= e($error) ?></div><?php endif; ?>

<form method="post">
    <section class="card" style="margin-block-end:18px;">
        <div class="card-header"><h2 class="card-header__title">Customer &amp; Validity</h2></div>
        <div class="card-body">
            <div class="form-grid">
                <div>
                    <label class="form-label" for="qtCustSel">Existing Customer (Optional)</label>
                    <select id="qtCustSel" name="customer_id" class="form-select" onchange="pickCustomer(this)">
                        <option value="">— Walk-in / Custom Name —</option>
                        <?php foreach ($customers as $c): ?>
                        <option value="<?= (int)$c['id'] ?>" data-name="<?= e($c['name']) ?>" data-phone="<?= e($c['phone'] ?? '') ?>"><?= e($c['name']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div>
                    <label class="form-label" for="qtValid">Valid Until *</label>
                    <input id="qtValid" type="date" name="valid_until" class="form-control" value="<?= date('Y-m-d', strtotime('+14 days')) ?>" required>
                </div>
                <div>
                    <label class="form-label" for="qtName">Customer / Contractor Name *</label>
                    <input id="qtName" type="text" name="customer_name" class="form-control" value="Walk-in Customer" required>
                </div>
                <div>
                    <label class="form-label" for="qtPhone">Phone Number</label>
                    <input id="qtPhone" type="tel" name="customer_phone" class="form-control mono" placeholder="07X-XXXXXXX">
                </div>
            </div>
        </div>
    </section>

    <section class="card">
        <div class="card-header">
            <h2 class="card-header__title">Quoted Items</h2>
            <button type="button" class="btn btn-sm btn-dark" onclick="addQtRow()">+ Add Product</button>
        </div>
        <div class="table-responsive">
            <table class="table">
                <thead>
                    <tr>
                        <th style="width:38%;">Product</th>
                        <th style="width:12%;">Qty</th>
                        <th style="width:16%;">Unit Price</th>
                        <th style="width:14%;">Line Disc.</th>
                        <th style="width:15%;text-align:end;">Line Total</th>
                        <th style="width:5%;"></th>
                    </tr>
                </thead>
                <tbody id="qtBody"></tbody>
            </table>
        </div>
        <div class="card-body" style="border-block-start:1px solid var(--border);">
            <div class="form-grid" style="align-items:end;">
                <div>
                    <label class="form-label" for="qtNotes">Terms / Delivery Notes</label>
                    <textarea id="qtNotes" name="notes" rows="2" class="form-control" placeholder="Prices valid for 14 days. Subject to stock availability."></textarea>
                </div>
                <div>
                    <label class="form-label" for="qtDisc">Quotation Discount (<?= CURRENCY ?>)</label>
                    <input id="qtDisc" type="number" name="discount" class="form-control mono" min="0" step="0.01" value="0.00" oninput="recalcQt()">
                </div>
                <div>
                    <label class="form-label" for="qtTrans">Transportation Charge (<?= CURRENCY ?>)</label>
                    <input id="qtTrans" type="number" name="transport_charge" class="form-control mono" min="0" step="0.01" value="0.00" oninput="recalcQt()">
                </div>
                <div>
                    <label class="form-label" for="qtTax">Applicable Tax / VAT (%)</label>
                    <input id="qtTax" type="number" name="tax_rate" class="form-control mono" min="0" max="50" step="0.01" value="<?= e($defaultTaxRate) ?>" oninput="recalcQt()">
                </div>
                <div>
                    <label class="form-label" for="qtStat">Initial Status</label>
                    <select id="qtStat" name="status" class="form-select">
                        <option value="sent">Sent</option>
                        <option value="draft">Draft</option>
                        <option value="pending">Pending Approval</option>
                    </select>
                </div>
                <div class="span-2" style="display:flex;justify-content:space-between;align-items:center;padding:12px 14px;background:var(--surface-subtle);border:1px solid var(--border);border-radius:var(--radius-sm);font-weight:800;font-family:var(--font-display);font-size:1.15rem;">
                    <span>Quoted Grand Total (incl. Tax &amp; Transport):</span>
                    <span style="color:var(--primary);" id="qtGrand"><?= CURRENCY ?> 0.00</span>
                </div>
                <div class="span-2 form-actions">
                    <button type="submit" class="btn btn-primary">Save &amp; Preview Quotation</button>
                    <a href="index.php" class="btn btn-secondary">Cancel</a>
                </div>
            </div>
        </div>
    </section>
</form>

<script>
const QT_PRODS = <?= json_encode($products) ?>;
const CURR = <?= json_encode(CURRENCY) ?>;

function pickCustomer(sel) {
    const opt = sel.selectedOptions[0];
    if (opt && opt.value) {
        document.getElementById('qtName').value = opt.dataset.name || '';
        document.getElementById('qtPhone').value = opt.dataset.phone || '';
    }
}

function addQtRow() {
    const tr = document.createElement('tr');
    const opts = ['<option value="">— Select Product —</option>']
        .concat(QT_PRODS.map(p => `<option value="${p.id}" data-price="${p.selling_price}" data-uid="${p.unit_id || ''}" data-ulbl="${esc(p.unit_short)}">${esc(p.name)}${p.sku ? ' [' + esc(p.sku) + ']' : ''}</option>`))
        .join('');
    tr.innerHTML = `
        <td>
            <select name="product_id[]" class="form-select qt-prod" required onchange="onQtPick(this)">${opts}</select>
            <input type="hidden" name="unit_id[]" class="qt-uid" value="">
            <input type="hidden" name="unit_label[]" class="qt-ulbl" value="pcs">
        </td>
        <td><input type="number" name="qty[]" class="form-control mono qt-qty" min="0.01" step="0.01" value="1" required oninput="recalcQt()"></td>
        <td><input type="number" name="unit_price[]" class="form-control mono qt-price" min="0" step="0.01" value="0.00" required oninput="recalcQt()"></td>
        <td><input type="number" name="item_discount[]" class="form-control mono qt-disc" min="0" step="0.01" value="0.00" oninput="recalcQt()"></td>
        <td class="cell-num cell-primary qt-line">${CURR} 0.00</td>
        <td style="text-align:end;"><button type="button" class="btn btn-sm btn-danger" onclick="this.closest('tr').remove();recalcQt();">✕</button></td>
    `;
    document.getElementById('qtBody').appendChild(tr);
}

function onQtPick(sel) {
    const opt = sel.selectedOptions[0];
    const tr = sel.closest('tr');
    if (opt && opt.value) {
        tr.querySelector('.qt-price').value = parseFloat(opt.dataset.price || 0).toFixed(2);
        tr.querySelector('.qt-uid').value = opt.dataset.uid || '';
        tr.querySelector('.qt-ulbl').value = opt.dataset.ulbl || 'pcs';
    }
    recalcQt();
}

function recalcQt() {
    let sub = 0;
    document.querySelectorAll('#qtBody tr').forEach(tr => {
        const q = parseFloat(tr.querySelector('.qt-qty').value) || 0;
        const p = parseFloat(tr.querySelector('.qt-price').value) || 0;
        const d = parseFloat(tr.querySelector('.qt-disc').value) || 0;
        const line = Math.max(0, (q * p) - d);
        sub += line;
        tr.querySelector('.qt-line').textContent = CURR + ' ' + line.toFixed(2).replace(/\B(?=(\d{3})+(?!\d))/g, ',');
    });
    const billDisc  = Math.max(0, parseFloat(document.getElementById('qtDisc').value) || 0);
    const transport = Math.max(0, parseFloat(document.getElementById('qtTrans')?.value) || 0);
    const taxRate   = Math.max(0, parseFloat(document.getElementById('qtTax')?.value) || 0);
    const taxable   = Math.max(0, sub - billDisc);
    const taxAmt    = Math.round(taxable * (taxRate / 100) * 100) / 100;
    const grand     = taxable + taxAmt + transport;
    document.getElementById('qtGrand').textContent = CURR + ' ' + grand.toFixed(2).replace(/\B(?=(\d{3})+(?!\d))/g, ',');
}

function esc(s) { return String(s ?? '').replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;').replace(/"/g,'&quot;'); }
addQtRow();
</script>

<?php include __DIR__ . '/../../includes/footer.php'; ?>
