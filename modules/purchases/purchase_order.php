<?php
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/helpers.php';

use App\Core\Auth;
use App\Core\Flash;
use App\Services\PurchaseService;

Auth::requirePermission($pdo, 'purchases.manage');

$suppliers = $pdo->query("SELECT id, name, phone FROM suppliers WHERE is_active = 1 ORDER BY name ASC")->fetchAll();
$products  = $pdo->query("
    SELECT p.id, p.name, p.sku, p.cost_price, p.stock_qty, COALESCE(u.short_name, 'pcs') AS unit_short
    FROM products p
    LEFT JOIN units u ON u.id = p.unit_id
    WHERE p.is_active = 1
    ORDER BY p.name ASC
")->fetchAll();

$prefillSupplierId = (int)($_GET['supplier_id'] ?? 0);
$prefillItems = [];
if ($prefillSupplierId > 0 && !empty($_GET['low_stock'])) {
    $lsStmt = $pdo->prepare("
        SELECT id, cost_price, stock_qty, reorder_level
        FROM products
        WHERE is_active = 1 AND supplier_id = ? AND stock_qty <= reorder_level
        ORDER BY name ASC
    ");
    $lsStmt->execute([$prefillSupplierId]);
    foreach ($lsStmt->fetchAll() as $lp) {
        $prefillItems[] = [
            'product_id' => (int)$lp['id'],
            'qty'        => max(5, ceil(((float)$lp['reorder_level'] * 2) - (float)$lp['stock_qty'])),
            'unit_cost'  => (float)$lp['cost_price'],
        ];
    }
}

$defaultPoNumber = PurchaseService::generatePoNumber($pdo);
$error = '';

if (is_post()) {
    $supplierId = (int)($_POST['supplier_id'] ?? 0);
    $poNumber   = trim($_POST['po_number'] ?? $defaultPoNumber);
    $notes      = trim($_POST['notes'] ?? '');
    $pids       = $_POST['product_id'] ?? [];
    $qtys       = $_POST['qty'] ?? [];
    $costs      = $_POST['unit_cost'] ?? [];

    $items = [];
    foreach ($pids as $i => $pid) {
        $pid = (int)$pid;
        $q   = (float)($qtys[$i] ?? 0);
        $c   = (float)($costs[$i] ?? 0);
        if ($pid > 0 && $q > 0) {
            $items[] = ['product_id' => $pid, 'qty' => $q, 'unit_cost' => $c];
        }
    }

    try {
        $poId = PurchaseService::createPurchaseOrder($pdo, $supplierId, $poNumber, $items, $notes, Auth::id());
        Flash::set('success', "Purchase Order {$poNumber} created. Ready to receive via GRN.");
        redirect('grn.php?po_id=' . $poId);
    } catch (Throwable $e) {
        $error = $e->getMessage();
    }
}

$pageTitle = page_title('Create Purchase Order');
include __DIR__ . '/../../includes/header.php';
include __DIR__ . '/../../includes/navbar.php';
?>

<div class="page-head">
    <div>
        <h1 class="page-head__title">New Purchase Order</h1>
        <p class="page-head__sub">Order hardware stock from a supplier and receive it via GRN upon delivery</p>
    </div>
    <div class="page-head__actions">
        <a href="orders.php" class="btn btn-outline-secondary btn-sm">← All Purchase Orders</a>
    </div>
</div>

<?php if ($error !== ''): ?>
<div class="alert alert-danger"><?= e($error) ?></div>
<?php endif; ?>

<form method="post" id="poForm">
    <section class="card" style="margin-block-end:18px;">
        <div class="card-header"><h2 class="card-header__title">Order Details</h2></div>
        <div class="card-body">
            <div class="form-grid">
                <div>
                    <label class="form-label" for="poSupplier">Supplier *</label>
                    <select id="poSupplier" name="supplier_id" class="form-select" required>
                        <option value="">— Select Supplier —</option>
                        <?php foreach ($suppliers as $s): ?>
                        <option value="<?= (int)$s['id'] ?>" <?= $prefillSupplierId === (int)$s['id'] ? 'selected' : '' ?>><?= e($s['name']) ?><?= $s['phone'] ? ' (' . e($s['phone']) . ')' : '' ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div>
                    <label class="form-label" for="poNumber">PO Number *</label>
                    <input id="poNumber" type="text" name="po_number" class="form-control mono" value="<?= e($defaultPoNumber) ?>" required>
                </div>
                <div class="span-2">
                    <label class="form-label" for="poNotes">Notes / Delivery Instructions</label>
                    <input id="poNotes" type="text" name="notes" class="form-control" placeholder="Expected delivery date, invoice terms…">
                </div>
            </div>
        </div>
    </section>

    <section class="card">
        <div class="card-header">
            <h2 class="card-header__title">Line Items</h2>
            <button type="button" class="btn btn-sm btn-dark" onclick="addPoRow()">+ Add Line</button>
        </div>
        <div class="table-responsive">
            <table class="table" id="poItemsTable">
                <thead>
                    <tr>
                        <th style="width:44%;">Product</th>
                        <th style="width:16%;">Order Qty</th>
                        <th style="width:18%;">Unit Cost (<?= CURRENCY ?>)</th>
                        <th style="width:16%;text-align:end;">Line Total</th>
                        <th style="width:6%;"></th>
                    </tr>
                </thead>
                <tbody id="poItemsBody"></tbody>
                <tfoot>
                    <tr>
                        <td colspan="3" style="text-align:end;color:var(--muted);">Estimated PO Total</td>
                        <td class="cell-num" style="color:var(--primary);font-size:1.1rem;" id="poGrandTotal"><?= CURRENCY ?> 0.00</td>
                        <td></td>
                    </tr>
                </tfoot>
            </table>
        </div>
        <div class="card-body" style="border-block-start:1px solid var(--border);display:flex;gap:10px;">
            <button type="submit" class="btn btn-primary">Create Purchase Order</button>
            <a href="orders.php" class="btn btn-secondary">Cancel</a>
        </div>
    </section>
</form>

<script>
const PO_PRODUCTS = <?= json_encode($products) ?>;
const PREFILL_PO  = <?= json_encode($prefillItems) ?>;
const CURR = <?= json_encode(CURRENCY) ?>;

function addPoRow(prefill = null) {
    const tbody = document.getElementById('poItemsBody');
    const tr = document.createElement('tr');

    const opts = ['<option value="">— Select Product —</option>']
        .concat(PO_PRODUCTS.map(p => `<option value="${p.id}" data-cost="${p.cost_price}">${esc(p.name)}${p.sku ? ' [' + esc(p.sku) + ']' : ''} (Stock: ${p.stock_qty} ${esc(p.unit_short)})</option>`))
        .join('');

    tr.innerHTML = `
        <td><select name="product_id[]" class="form-select po-prod" required onchange="onProductPick(this)">${opts}</select></td>
        <td><input type="number" name="qty[]" class="form-control mono po-qty" min="0.01" step="0.01" value="1" required oninput="recalcPo()"></td>
        <td><input type="number" name="unit_cost[]" class="form-control mono po-cost" min="0" step="0.01" value="0.00" required oninput="recalcPo()"></td>
        <td class="cell-num cell-primary po-line">${CURR} 0.00</td>
        <td style="text-align:end;"><button type="button" class="btn btn-sm btn-danger" onclick="this.closest('tr').remove();recalcPo();" aria-label="Remove row">✕</button></td>
    `;
    tbody.appendChild(tr);
    if (prefill) {
        tr.querySelector('.po-prod').value = String(prefill.product_id);
        tr.querySelector('.po-qty').value  = prefill.qty;
        tr.querySelector('.po-cost').value = parseFloat(prefill.unit_cost || 0).toFixed(2);
    }
}

function onProductPick(sel) {
    const opt = sel.selectedOptions[0];
    const row = sel.closest('tr');
    if (opt && opt.dataset.cost !== undefined) {
        row.querySelector('.po-cost').value = parseFloat(opt.dataset.cost || 0).toFixed(2);
    }
    recalcPo();
}

function recalcPo() {
    let total = 0;
    document.querySelectorAll('#poItemsBody tr').forEach(tr => {
        const q = parseFloat(tr.querySelector('.po-qty').value) || 0;
        const c = parseFloat(tr.querySelector('.po-cost').value) || 0;
        const line = q * c;
        total += line;
        tr.querySelector('.po-line').textContent = CURR + ' ' + line.toFixed(2).replace(/\B(?=(\d{3})+(?!\d))/g, ',');
    });
    document.getElementById('poGrandTotal').textContent = CURR + ' ' + total.toFixed(2).replace(/\B(?=(\d{3})+(?!\d))/g, ',');
}

function esc(s) {
    return String(s ?? '').replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;').replace(/"/g,'&quot;');
}

if (PREFILL_PO.length > 0) {
    PREFILL_PO.forEach(item => addPoRow(item));
    recalcPo();
} else {
    addPoRow();
}
</script>

<?php include __DIR__ . '/../../includes/footer.php'; ?>
