<?php
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/helpers.php';

use App\Core\Auth;

Auth::requirePermission($pdo, 'products.manage');

$selectedId = (int)($_GET['id'] ?? 0);
$products = $pdo->query("
    SELECT id, name, sku, barcode, selling_price
    FROM products
    WHERE is_active = 1
    ORDER BY name ASC
")->fetchAll();

$pageTitle = page_title('Barcode Labels');
include __DIR__ . '/../../includes/header.php';
include __DIR__ . '/../../includes/navbar.php';
?>
<script src="https://cdn.jsdelivr.net/npm/jsbarcode@3.11.6/dist/JsBarcode.all.min.js"></script>

<style>
.label-builder {
    display: grid;
    grid-template-columns: 360px minmax(0, 1fr);
    gap: 18px;
    align-items: start;
}
.label-sheet {
    display: grid;
    grid-template-columns: repeat(auto-fill, minmax(195px, 1fr));
    gap: 12px;
}
.bc-label {
    background: #fff;
    border: 1px dashed var(--border-strong);
    border-radius: var(--radius-sm);
    padding: 10px 10px 8px;
    text-align: center;
    break-inside: avoid;
}
.bc-label__store {
    font-size: 0.64rem;
    text-transform: uppercase;
    letter-spacing: 0.08em;
    color: var(--muted);
    font-weight: 700;
}
.bc-label__name {
    font-family: var(--font-display);
    font-size: 0.78rem;
    font-weight: 700;
    color: #111;
    margin: 2px 0 4px;
    white-space: nowrap;
    overflow: hidden;
    text-overflow: ellipsis;
}
.bc-label svg {
    max-width: 100%;
    height: auto;
}
.bc-label__price {
    font-family: var(--font-mono);
    font-size: 0.84rem;
    font-weight: 700;
    color: #111;
    margin-top: 2px;
}

@media (max-width: 900px) {
    .label-builder { grid-template-columns: 1fr; }
}

@media print {
    .no-print { display: none !important; }
    .label-builder { display: block; }
    .label-sheet { grid-template-columns: repeat(3, 1fr); gap: 8px; }
    .bc-label { border: 1px solid #bbb; }
}
</style>

<div class="page-head no-print">
    <div>
        <h1 class="page-head__title">Barcode Label Generator</h1>
        <p class="page-head__sub">Generate and print adhesive product &amp; shelf barcode labels</p>
    </div>
    <div class="page-head__actions">
        <button type="button" class="btn btn-primary" onclick="window.print()">Print Labels</button>
        <a href="index.php" class="btn btn-outline-secondary btn-sm">← Back to Products</a>
    </div>
</div>

<div class="label-builder">
    <!-- Selector Panel -->
    <section class="card no-print">
        <div class="card-header"><h2 class="card-header__title">Add Labels to Sheet</h2></div>
        <div class="card-body">
            <div class="mb-3">
                <label class="form-label" for="lblProduct">Product</label>
                <select id="lblProduct" class="form-select">
                    <?php foreach ($products as $p):
                        $code = $p['barcode'] ?: ($p['sku'] ?: ('PRD-' . str_pad((string)$p['id'], 5, '0', STR_PAD_LEFT)));
                    ?>
                    <option value="<?= (int)$p['id'] ?>"
                            data-name="<?= e($p['name']) ?>"
                            data-code="<?= e($code) ?>"
                            data-price="<?= number_format((float)$p['selling_price'], 2) ?>"
                            <?= $selectedId === (int)$p['id'] ? 'selected' : '' ?>>
                        <?= e($p['name']) ?> (<?= e($code) ?>)
                    </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="mb-3">
                <label class="form-label" for="lblQty">Number of Copies</label>
                <input id="lblQty" type="number" min="1" max="100" value="6" class="form-control mono">
            </div>
            <div style="display:flex;gap:8px;">
                <button type="button" class="btn btn-primary" style="flex:1;" onclick="addLabels()">Add to Sheet</button>
                <button type="button" class="btn btn-secondary" onclick="clearSheet()">Clear</button>
            </div>
        </div>
    </section>

    <!-- Sheet Preview -->
    <section class="card">
        <div class="card-header no-print">
            <h2 class="card-header__title">Print Preview</h2>
            <span class="toolbar-meta" id="sheetCount">0 labels</span>
        </div>
        <div class="card-body">
            <div id="labelEmpty" class="empty-state no-print" style="padding:36px 16px;">
                <div class="empty-state__title">No labels queued</div>
                <div class="empty-state__desc" style="margin-bottom:0;">Select a product and click "Add to Sheet" to generate scannable barcodes.</div>
            </div>
            <div id="labelSheet" class="label-sheet"></div>
        </div>
    </section>
</div>

<script>
const STORE_NAME = <?= json_encode(APP_NAME) ?>;
const CURR = <?= json_encode(CURRENCY) ?>;
let labelItems = [];

function addLabels() {
    const sel = document.getElementById('lblProduct');
    const opt = sel.selectedOptions[0];
    if (!opt) return;
    const qty = Math.max(1, Math.min(100, parseInt(document.getElementById('lblQty').value, 10) || 1));
    for (let i = 0; i < qty; i++) {
        labelItems.push({
            name: opt.dataset.name,
            code: opt.dataset.code,
            price: opt.dataset.price
        });
    }
    renderSheet();
}

function clearSheet() {
    labelItems = [];
    renderSheet();
}

function renderSheet() {
    const sheet = document.getElementById('labelSheet');
    const empty = document.getElementById('labelEmpty');
    document.getElementById('sheetCount').textContent = `${labelItems.length} label${labelItems.length === 1 ? '' : 's'}`;

    if (labelItems.length === 0) {
        sheet.innerHTML = '';
        empty.style.display = 'block';
        return;
    }
    empty.style.display = 'none';
    sheet.innerHTML = '';

    labelItems.forEach((item, idx) => {
        const card = document.createElement('div');
        card.className = 'bc-label';
        card.innerHTML = `
            <div class="bc-label__store">${esc(STORE_NAME)}</div>
            <div class="bc-label__name" title="${esc(item.name)}">${esc(item.name)}</div>
            <svg id="bc-${idx}"></svg>
            <div class="bc-label__price">${CURR} ${esc(item.price)}</div>
        `;
        sheet.appendChild(card);

        if (typeof JsBarcode === 'function') {
            try {
                JsBarcode(`#bc-${idx}`, item.code, {
                    format: /^\d{13}$/.test(item.code) ? 'EAN13' : 'CODE128',
                    width: 1.5,
                    height: 38,
                    fontSize: 11,
                    margin: 2
                });
            } catch (_) {
                JsBarcode(`#bc-${idx}`, item.code, { format: 'CODE128', width: 1.5, height: 38, fontSize: 11, margin: 2 });
            }
        }
    });
}

function esc(s) {
    return String(s).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;');
}

// Pre-populate if opened for a specific product
<?php if ($selectedId > 0): ?>
addLabels();
<?php endif; ?>
</script>

<?php include __DIR__ . '/../../includes/footer.php'; ?>
