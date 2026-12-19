<?php
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/helpers.php';

use App\Core\Auth;
use App\Core\ErrorHandler;
use App\Core\Flash;
use App\Core\TenantScope;
use App\Services\BoqService;
use App\Services\SaleService;

Auth::requirePermission($pdo, 'quotations.manage');
$tenantId = TenantScope::id($pdo);

$viewId = (int)($_GET['id'] ?? 0);

// Export BOQ CSV
if ($viewId > 0 && ($_GET['export'] ?? '') === 'csv') {
    $boq = BoqService::getWithItems($pdo, $viewId, $tenantId);
    if (!$boq) { http_response_code(404); exit('BOQ not found.'); }
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $boq['boq_number'] . '.csv"');
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF");
    fputcsv($out, ['Item / Material', 'Unit', 'Qty', 'Est. Unit Cost', 'Est. Line Total', 'Notes']);
    foreach ($boq['items'] as $it) {
        fputcsv($out, [$it['item_name'], $it['unit_label'], $it['qty'], $it['estimated_unit_cost'], $it['estimated_total'], $it['notes']]);
    }
    fclose($out);
    exit;
}

if (is_post()) {
    $fa = $_POST['form_action'] ?? '';
    try {
        if ($fa === 'create_boq') {
            $items = [];
            foreach (($_POST['item_name'] ?? []) as $i => $nm) {
                $items[] = [
                    'product_id'          => (int)($_POST['product_id'][$i] ?? 0) ?: null,
                    'item_name'           => trim((string)$nm),
                    'unit_label'          => trim((string)($_POST['unit_label'][$i] ?? 'pcs')),
                    'qty'                 => (float)($_POST['qty'][$i] ?? 0),
                    'estimated_unit_cost' => (float)($_POST['estimated_unit_cost'][$i] ?? 0),
                    'notes'               => trim((string)($_POST['item_notes'][$i] ?? '')),
                ];
            }
            $newId = BoqService::create($pdo, $_POST, $items, (int)Auth::id(), $tenantId);
            Flash::set('success', 'Bill of Quantities created.');
            redirect('boq.php?id=' . $newId);
        } elseif ($fa === 'import_csv') {
            $bid = (int)($_POST['boq_id'] ?? 0);
            if (empty($_FILES['boq_csv']['tmp_name']) || !is_uploaded_file($_FILES['boq_csv']['tmp_name'])) {
                throw new RuntimeException('Please choose a valid CSV file to import.');
            }
            $cnt = BoqService::importCsvIntoBoq($pdo, $bid, $_FILES['boq_csv']['tmp_name'], $tenantId);
            Flash::set('success', "Imported {$cnt} BOQ item(s) and updated cost estimate.");
            redirect('boq.php?id=' . $bid);
        } elseif ($fa === 'convert_quote') {
            $bid = (int)($_POST['boq_id'] ?? 0);
            $valid = $_POST['valid_until'] ?? date('Y-m-d', strtotime('+14 days'));
            $trans = (float)($_POST['transport_charge'] ?? 0);
            $taxR  = (float)($_POST['tax_rate'] ?? SaleService::getStoreTaxRate($pdo, $tenantId));
            $qid = BoqService::convertToQuotation($pdo, $bid, $valid, $trans, $taxR, (int)Auth::id(), $tenantId);
            Flash::set('success', 'BOQ converted into formal Quotation!');
            redirect('view.php?id=' . $qid);
        }
    } catch (RuntimeException $e) {
        Flash::set('danger', $e->getMessage());
        redirect('boq.php' . ($viewId ? '?id=' . $viewId : ''));
    } catch (Throwable $e) {
        ErrorHandler::log('BOQ_ERR', $e->getMessage());
        Flash::set('danger', 'Unable to process BOQ action.');
        redirect('boq.php');
    }
}

$activeBoq = $viewId > 0 ? BoqService::getWithItems($pdo, $viewId, $tenantId) : null;

$bStmt = $pdo->prepare("SELECT b.*, (SELECT COUNT(*) FROM boq_items bi WHERE bi.boq_id = b.id) AS line_count FROM boqs b WHERE b.tenant_id = ? ORDER BY b.id DESC LIMIT 100");
$bStmt->execute([$tenantId]);
$boqs = $bStmt->fetchAll();

$cStmt = $pdo->prepare("SELECT id, name, phone FROM customers WHERE is_active = 1 AND tenant_id = ? ORDER BY name ASC");
$cStmt->execute([$tenantId]);
$customers = $cStmt->fetchAll();

$pStmt = $pdo->prepare("SELECT p.id, p.name, p.sku, p.selling_price, COALESCE(u.short_name, 'pcs') AS unit_short FROM products p LEFT JOIN units u ON u.id = p.unit_id WHERE p.is_active = 1 AND p.tenant_id = ? ORDER BY p.name ASC");
$pStmt->execute([$tenantId]);
$products = $pStmt->fetchAll();

$defaultTax = SaleService::getStoreTaxRate($pdo, $tenantId);
$pageTitle = page_title('Bill of Quantities (BOQ)');
include __DIR__ . '/../../includes/header.php';
include __DIR__ . '/../../includes/navbar.php';
?>

<div class="page-head no-print">
    <div>
        <h1 class="page-head__title">Bill of Quantities (BOQ)</h1>
        <p class="page-head__sub">Prepare construction material takeoffs, import/export CSV schedules, estimate costs, and convert into Quotations</p>
    </div>
    <div class="page-head__actions">
        <?php if ($activeBoq): ?>
        <a href="boq.php" class="btn btn-outline-secondary btn-sm">← All BOQs</a>
        <a href="boq.php?id=<?= $viewId ?>&export=csv" class="btn btn-outline-secondary btn-sm">Export CSV</a>
        <button type="button" class="btn btn-dark btn-sm" onclick="window.print()">Print / PDF</button>
        <?php else: ?>
        <a href="index.php" class="btn btn-outline-secondary btn-sm">← Quotations</a>
        <?php endif; ?>
    </div>
</div>

<?php if ($activeBoq): ?>
<section class="card" style="margin-block-end:18px;">
    <div class="card-header">
        <div>
            <h2 class="card-header__title"><?= e($activeBoq['title']) ?> <span class="sku-chip"><?= e($activeBoq['boq_number']) ?></span></h2>
            <div style="font-size:0.8rem;color:var(--muted);">
                <?= e($activeBoq['customer_name']) ?><?= $activeBoq['project_name'] ? ' · Project: ' . e($activeBoq['project_name']) : '' ?>
                &middot; Status: <strong><?= strtoupper(e($activeBoq['status'])) ?></strong>
            </div>
        </div>
        <div style="text-align:end;">
            <div style="font-size:0.72rem;text-transform:uppercase;color:var(--muted);font-weight:700;">Estimated Cost</div>
            <div style="font-family:var(--font-display);font-size:1.3rem;font-weight:800;color:var(--primary);"><?= format_money($activeBoq['estimated_total']) ?></div>
        </div>
    </div>

    <div class="table-responsive">
        <table class="table">
            <thead>
                <tr><th>#</th><th>Material / Specification</th><th>Catalog Link</th><th style="text-align:end;">Qty</th><th style="text-align:end;">Est. Unit Cost</th><th style="text-align:end;">Est. Total</th></tr>
            </thead>
            <tbody>
                <?php if (empty($activeBoq['items'])): ?>
                <tr><td colspan="6" style="text-align:center;color:var(--muted);padding:24px;">No materials added yet. Import a CSV below.</td></tr>
                <?php else: foreach ($activeBoq['items'] as $idx => $it): ?>
                <tr>
                    <td class="mono" style="color:var(--muted);"><?= $idx + 1 ?></td>
                    <td>
                        <div class="cell-primary"><?= e($it['item_name']) ?></div>
                        <?php if ($it['notes']): ?><div class="cell-sub"><?= e($it['notes']) ?></div><?php endif; ?>
                    </td>
                    <td><?= $it['catalog_name'] ? '<span class="sku-chip">' . e($it['sku'] ?: ('#' . $it['product_id'])) . '</span>' : '<span style="color:var(--muted);font-size:0.78rem;">Custom item</span>' ?></td>
                    <td class="cell-num"><?= format_qty($it['qty']) ?> <?= e($it['unit_label']) ?></td>
                    <td class="cell-num"><?= format_money($it['estimated_unit_cost']) ?></td>
                    <td class="cell-num cell-primary"><?= format_money($it['estimated_total']) ?></td>
                </tr>
                <?php endforeach; endif; ?>
            </tbody>
        </table>
    </div>

    <?php if ($activeBoq['status'] !== 'converted'): ?>
    <div class="card-body no-print" style="border-block-start:1px solid var(--border);display:grid;grid-template-columns:1fr 1fr;gap:18px;">
        <form method="post" enctype="multipart/form-data">
            <?= csrf_field() ?>
            <input type="hidden" name="form_action" value="import_csv">
            <input type="hidden" name="boq_id" value="<?= $viewId ?>">
            <label class="form-label" for="boqCsv">Import Additional Items (CSV: Item/SKU, Unit, Qty, Unit Cost, Notes)</label>
            <div style="display:flex;gap:8px;">
                <input id="boqCsv" type="file" name="boq_csv" accept=".csv,text/csv" class="form-control" required>
                <button type="submit" class="btn btn-secondary">Import</button>
            </div>
        </form>

        <form method="post">
            <?= csrf_field() ?>
            <input type="hidden" name="form_action" value="convert_quote">
            <input type="hidden" name="boq_id" value="<?= $viewId ?>">
            <div style="display:grid;grid-template-columns:1fr 1fr 1fr auto;gap:8px;align-items:end;">
                <div>
                    <label class="form-label" for="cvValid">Valid Until</label>
                    <input id="cvValid" type="date" name="valid_until" class="form-control" value="<?= date('Y-m-d', strtotime('+14 days')) ?>" required>
                </div>
                <div>
                    <label class="form-label" for="cvTr">Transport</label>
                    <input id="cvTr" type="number" name="transport_charge" class="form-control mono" min="0" step="0.01" value="0.00">
                </div>
                <div>
                    <label class="form-label" for="cvTax">Tax %</label>
                    <input id="cvTax" type="number" name="tax_rate" class="form-control mono" min="0" max="50" step="0.01" value="<?= e($defaultTax) ?>">
                </div>
                <button type="submit" class="btn btn-primary">Convert → Quotation</button>
            </div>
        </form>
    </div>
    <?php elseif (!empty($activeBoq['converted_quotation_id'])): ?>
    <div class="card-body no-print" style="border-block-start:1px solid var(--border);">
        <a href="view.php?id=<?= (int)$activeBoq['converted_quotation_id'] ?>" class="btn btn-success btn-sm">Open Linked Quotation →</a>
    </div>
    <?php endif; ?>
</section>
<?php else: ?>
<form method="post" style="margin-block-end:22px;">
    <?= csrf_field() ?>
    <input type="hidden" name="form_action" value="create_boq">
    <section class="card" style="margin-block-end:16px;">
        <div class="card-header"><h2 class="card-header__title">Create New Bill of Quantities</h2></div>
        <div class="card-body">
            <div class="form-grid">
                <div>
                    <label class="form-label" for="bqTitle">BOQ Title *</label>
                    <input id="bqTitle" type="text" name="title" class="form-control" required placeholder="e.g. Two-Storey House Electrical & Plumbing BOQ">
                </div>
                <div>
                    <label class="form-label" for="bqProj">Construction Project / Site</label>
                    <input id="bqProj" type="text" name="project_name" class="form-control" placeholder="e.g. Nawala Residence">
                </div>
                <div>
                    <label class="form-label" for="bqCust">Customer / Contractor</label>
                    <select id="bqCust" name="customer_id" class="form-select" onchange="pickBoqCust(this)">
                        <option value="">— Walk-in / Custom —</option>
                        <?php foreach ($customers as $c): ?>
                        <option value="<?= (int)$c['id'] ?>" data-name="<?= e($c['name']) ?>" data-phone="<?= e($c['phone'] ?? '') ?>"><?= e($c['name']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div>
                    <label class="form-label" for="bqCName">Client Name *</label>
                    <input id="bqCName" type="text" name="customer_name" class="form-control" value="Walk-in Customer" required>
                    <input id="bqCPhone" type="hidden" name="customer_phone" value="">
                </div>
            </div>
        </div>
        <div class="card-header" style="border-block-start:1px solid var(--border);">
            <h3 class="card-header__title">Material Lines</h3>
            <button type="button" class="btn btn-sm btn-dark" onclick="addBoqRow()">+ Add Material</button>
        </div>
        <div class="table-responsive">
            <table class="table">
                <thead><tr><th style="width:28%;">Catalog Product (Optional)</th><th style="width:26%;">Material Description *</th><th style="width:11%;">Unit</th><th style="width:11%;">Qty</th><th style="width:14%;">Est. Unit Cost</th><th style="width:10%;"></th></tr></thead>
                <tbody id="boqBody"></tbody>
            </table>
        </div>
        <div class="card-body" style="border-block-start:1px solid var(--border);display:flex;justify-content:flex-end;">
            <button type="submit" class="btn btn-primary">Save BOQ</button>
        </div>
    </section>
</form>

<section class="card">
    <div class="card-header"><h2 class="card-header__title">Saved BOQ Documents</h2><span class="toolbar-meta"><?= count($boqs) ?> BOQs</span></div>
    <?php if (empty($boqs)): ?>
    <div class="empty-state">
        <div class="empty-state__title">No BOQs created yet</div>
        <div class="empty-state__desc">Create a construction material schedule above or import items from CSV.</div>
    </div>
    <?php else: ?>
    <div class="table-responsive">
        <table class="table table-stack">
            <thead><tr><th>BOQ #</th><th>Title &amp; Project</th><th>Client</th><th style="text-align:center;">Lines</th><th style="text-align:end;">Est. Total</th><th>Status</th><th></th></tr></thead>
            <tbody>
                <?php foreach ($boqs as $b): ?>
                <tr>
                    <td class="mono cell-primary" style="color:var(--primary);"><?= e($b['boq_number']) ?></td>
                    <td>
                        <div class="cell-primary"><?= e($b['title']) ?></div>
                        <?php if ($b['project_name']): ?><div class="cell-sub"><?= e($b['project_name']) ?></div><?php endif; ?>
                    </td>
                    <td><?= e($b['customer_name']) ?></td>
                    <td style="text-align:center;" class="mono"><?= (int)$b['line_count'] ?></td>
                    <td class="cell-num cell-primary"><?= format_money($b['estimated_total']) ?></td>
                    <td><span class="sku-chip"><?= strtoupper(e($b['status'])) ?></span></td>
                    <td style="text-align:end;"><a href="boq.php?id=<?= (int)$b['id'] ?>" class="btn btn-sm btn-outline-secondary">Open</a></td>
                </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <?php endif; ?>
</section>

<script>
const BOQ_PRODS = <?= json_encode($products) ?>;
function pickBoqCust(sel) {
    const o = sel.selectedOptions[0];
    if (o && o.value) {
        document.getElementById('bqCName').value = o.dataset.name || '';
        document.getElementById('bqCPhone').value = o.dataset.phone || '';
    }
}
function addBoqRow() {
    const tr = document.createElement('tr');
    const opts = ['<option value="">— Custom Material —</option>']
        .concat(BOQ_PRODS.map(p => `<option value="${p.id}" data-name="${esc(p.name)}" data-unit="${esc(p.unit_short)}" data-price="${p.selling_price}">${esc(p.name)}</option>`))
        .join('');
    tr.innerHTML = `
        <td><select name="product_id[]" class="form-select" onchange="onBoqProd(this)">${opts}</select></td>
        <td><input type="text" name="item_name[]" class="form-control bq-nm" required placeholder="Material description"></td>
        <td><input type="text" name="unit_label[]" class="form-control mono bq-un" value="pcs"></td>
        <td><input type="number" name="qty[]" class="form-control mono" min="0.01" step="0.01" value="1" required></td>
        <td><input type="number" name="estimated_unit_cost[]" class="form-control mono bq-pr" min="0" step="0.01" value="0.00"></td>
        <td style="text-align:end;"><button type="button" class="btn btn-sm btn-danger" onclick="this.closest('tr').remove()">✕</button></td>
    `;
    document.getElementById('boqBody').appendChild(tr);
}
function onBoqProd(sel) {
    const o = sel.selectedOptions[0];
    const tr = sel.closest('tr');
    if (o && o.value) {
        tr.querySelector('.bq-nm').value = o.dataset.name || '';
        tr.querySelector('.bq-un').value = o.dataset.unit || 'pcs';
        tr.querySelector('.bq-pr').value = parseFloat(o.dataset.price || 0).toFixed(2);
    }
}
function esc(s) { return String(s ?? '').replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;').replace(/"/g,'&quot;'); }
addBoqRow();
</script>
<?php endif; ?>

<?php include __DIR__ . '/../../includes/footer.php'; ?>
