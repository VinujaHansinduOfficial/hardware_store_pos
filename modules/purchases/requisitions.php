<?php
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/helpers.php';

use App\Core\Auth;
use App\Core\ErrorHandler;
use App\Core\Flash;
use App\Core\TenantScope;
use App\Services\ProcurementService;

Auth::requirePermission($pdo, 'purchases.manage');
$tenantId = TenantScope::id($pdo);
$canApprove = Auth::can($pdo, 'procurement.approve');

if (is_post()) {
    $fa = $_POST['form_action'] ?? '';
    try {
        if ($fa === 'create_req') {
            $items = [];
            foreach (($_POST['product_id'] ?? []) as $i => $pid) {
                $items[] = [
                    'product_id'          => (int)$pid,
                    'qty'                 => (float)($_POST['qty'][$i] ?? 0),
                    'estimated_unit_cost' => (float)($_POST['estimated_unit_cost'][$i] ?? 0),
                ];
            }
            ProcurementService::createRequisition($pdo, $items, trim((string)($_POST['department'] ?? 'General')), trim((string)($_POST['notes'] ?? '')), (int)Auth::id(), $tenantId);
            Flash::set('success', 'Purchase requisition submitted for approval.');
        } elseif ($fa === 'decide_req') {
            Auth::requirePermission($pdo, 'procurement.approve');
            ProcurementService::approveRequisition($pdo, (int)$_POST['id'], ($_POST['decision'] ?? '') === 'approve', (int)Auth::id(), $tenantId);
            Flash::set('success', 'Requisition status updated.');
        } elseif ($fa === 'convert_req') {
            $poId = ProcurementService::convertRequisitionToPo($pdo, (int)$_POST['id'], (int)$_POST['supplier_id'], (int)Auth::id(), $tenantId);
            Flash::set('success', "Requisition converted to Purchase Order #{$poId}.");
            redirect('view.php?id=' . $poId);
        } elseif ($fa === 'decide_po') {
            Auth::requirePermission($pdo, 'procurement.approve');
            ProcurementService::approvePurchaseOrder($pdo, (int)$_POST['id'], ($_POST['decision'] ?? '') === 'approve', (int)Auth::id(), $tenantId);
            Flash::set('success', 'Purchase order approval updated.');
        } elseif ($fa === 'save_quote') {
            ProcurementService::saveSupplierQuote(
                $pdo,
                (int)$_POST['supplier_id'],
                (int)$_POST['product_id'],
                (float)$_POST['quoted_price'],
                (float)($_POST['min_order_qty'] ?? 1),
                (int)($_POST['lead_time_days'] ?? 3),
                $_POST['valid_until'] ?: null,
                $tenantId
            );
            Flash::set('success', 'Supplier catalog quotation saved.');
        }
    } catch (RuntimeException $e) {
        Flash::set('danger', $e->getMessage());
    } catch (Throwable $e) {
        ErrorHandler::log('PROCURE_ERR', $e->getMessage());
        Flash::set('danger', 'Unable to complete procurement action.');
    }
    redirect('requisitions.php');
}

$pSt = $pdo->prepare("SELECT id, name, sku, cost_price FROM products WHERE is_active = 1 AND tenant_id = ? ORDER BY name ASC");
$pSt->execute([$tenantId]);
$products = $pSt->fetchAll();

$sSt = $pdo->prepare("SELECT id, name FROM suppliers WHERE is_active = 1 AND tenant_id = ? ORDER BY name ASC");
$sSt->execute([$tenantId]);
$suppliers = $sSt->fetchAll();

$rSt = $pdo->prepare("
    SELECT r.*, u.full_name AS requester_name,
           (SELECT COUNT(*) FROM purchase_requisition_items ri WHERE ri.requisition_id = r.id) AS line_count
    FROM purchase_requisitions r
    LEFT JOIN users u ON u.id = r.requested_by
    WHERE r.tenant_id = ?
    ORDER BY r.id DESC
    LIMIT 60
");
$rSt->execute([$tenantId]);
$reqs = $rSt->fetchAll();

$poAppSt = $pdo->prepare("
    SELECT po.*, s.name AS supplier_name
    FROM purchases po
    JOIN suppliers s ON s.id = po.supplier_id
    WHERE po.tenant_id = ? AND po.approval_status = 'pending'
    ORDER BY po.id DESC
");
$poAppSt->execute([$tenantId]);
$pendingPos = $poAppSt->fetchAll();

$qSt = $pdo->prepare("
    SELECT scp.*, s.name AS supplier_name, p.name AS product_name, p.sku
    FROM supplier_catalog_prices scp
    JOIN suppliers s ON s.id = scp.supplier_id
    JOIN products p ON p.id = scp.product_id
    WHERE scp.tenant_id = ?
    ORDER BY p.name ASC, scp.quoted_price ASC
    LIMIT 100
");
$qSt->execute([$tenantId]);
$catalogQuotes = $qSt->fetchAll();

$threshold = ProcurementService::getPoApprovalThreshold($pdo, $tenantId);
$pageTitle = page_title('Procurement & Approvals');
include __DIR__ . '/../../includes/header.php';
include __DIR__ . '/../../includes/navbar.php';
?>

<div class="page-head">
    <div>
        <h1 class="page-head__title">Procurement Workflow &amp; Supplier Quotes</h1>
        <p class="page-head__sub">Requisition → Approval → Supplier Quote Comparison → PO (Threshold: <?= format_money($threshold) ?>) → GRN</p>
    </div>
    <div class="page-head__actions">
        <a href="orders.php" class="btn btn-outline-secondary btn-sm">← Purchase Orders</a>
        <a href="price_comparison.php" class="btn btn-outline-secondary btn-sm">Historical Price Compare</a>
    </div>
</div>

<?php if (!empty($pendingPos)): ?>
<section class="card" style="margin-block-end:18px;border-color:var(--warning-border);">
    <div class="card-header"><h2 class="card-header__title" style="color:var(--warning);">High-Value Purchase Orders Awaiting Approval (<?= count($pendingPos) ?>)</h2></div>
    <div class="table-responsive">
        <table class="table">
            <thead><tr><th>PO #</th><th>Supplier</th><th style="text-align:end;">Order Value</th><th>Actions</th></tr></thead>
            <tbody>
                <?php foreach ($pendingPos as $po): ?>
                <tr>
                    <td class="mono cell-primary"><a href="view.php?id=<?= (int)$po['id'] ?>"><?= e($po['po_number']) ?></a></td>
                    <td><?= e($po['supplier_name']) ?></td>
                    <td class="cell-num cell-primary"><?= format_money($po['total_amount']) ?></td>
                    <td>
                        <?php if ($canApprove): ?>
                        <?= post_action_btn('requisitions.php', ['form_action' => 'decide_po', 'id' => (int)$po['id'], 'decision' => 'approve'], 'Approve PO', 'btn btn-sm btn-success') ?>
                        <?= post_action_btn('requisitions.php', ['form_action' => 'decide_po', 'id' => (int)$po['id'], 'decision' => 'reject'], 'Reject', 'btn btn-sm btn-danger') ?>
                        <?php else: ?>
                        <span class="status-badge status-badge--warning">Awaiting Manager</span>
                        <?php endif; ?>
                    </td>
                </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</section>
<?php endif; ?>

<div style="display:grid;grid-template-columns:1.1fr 1fr;gap:18px;align-items:start;margin-block-end:20px;">
    <!-- New Requisition -->
    <section class="card">
        <div class="card-header"><h2 class="card-header__title">New Purchase Requisition</h2></div>
        <div class="card-body">
            <form method="post">
                <?= csrf_field() ?>
                <input type="hidden" name="form_action" value="create_req">
                <div style="display:grid;grid-template-columns:1fr 1fr;gap:10px;" class="mb-3">
                    <div>
                        <label class="form-label" for="rqDept">Department</label>
                        <input id="rqDept" type="text" name="department" class="form-control" value="Warehouse & Yard" required>
                    </div>
                    <div>
                        <label class="form-label" for="rqNote">Justification / Notes</label>
                        <input id="rqNote" type="text" name="notes" class="form-control" placeholder="e.g. Monthly cement restock">
                    </div>
                </div>
                <div style="display:grid;grid-template-columns:1.6fr 90px 110px;gap:8px;" class="mb-3">
                    <div>
                        <label class="form-label" for="rqProd">Product *</label>
                        <select id="rqProd" name="product_id[]" class="form-select" required onchange="const o=this.selectedOptions[0]; if(o&&o.dataset.cost) document.getElementById('rqCost').value=o.dataset.cost;">
                            <option value="">— Select Product —</option>
                            <?php foreach ($products as $p): ?>
                            <option value="<?= (int)$p['id'] ?>" data-cost="<?= number_format((float)$p['cost_price'], 2, '.', '') ?>"><?= e($p['name']) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div>
                        <label class="form-label" for="rqQty">Qty *</label>
                        <input id="rqQty" type="number" name="qty[]" class="form-control mono" min="0.01" step="0.01" value="10" required>
                    </div>
                    <div>
                        <label class="form-label" for="rqCost">Est. Cost</label>
                        <input id="rqCost" type="number" name="estimated_unit_cost[]" class="form-control mono" min="0" step="0.01" value="0.00" required>
                    </div>
                </div>
                <button type="submit" class="btn btn-primary">Submit Requisition</button>
            </form>
        </div>
    </section>

    <!-- Supplier Catalog Quote -->
    <section class="card">
        <div class="card-header"><h2 class="card-header__title">Record Supplier Catalog Quote</h2></div>
        <div class="card-body">
            <form method="post" class="form-grid">
                <?= csrf_field() ?>
                <input type="hidden" name="form_action" value="save_quote">
                <div>
                    <label class="form-label" for="sqSup">Supplier *</label>
                    <select id="sqSup" name="supplier_id" class="form-select" required>
                        <option value="">— Select Supplier —</option>
                        <?php foreach ($suppliers as $s): ?><option value="<?= (int)$s['id'] ?>"><?= e($s['name']) ?></option><?php endforeach; ?>
                    </select>
                </div>
                <div>
                    <label class="form-label" for="sqProd">Product *</label>
                    <select id="sqProd" name="product_id" class="form-select" required>
                        <option value="">— Select Product —</option>
                        <?php foreach ($products as $p): ?><option value="<?= (int)$p['id'] ?>"><?= e($p['name']) ?></option><?php endforeach; ?>
                    </select>
                </div>
                <div>
                    <label class="form-label" for="sqPrice">Quoted Price (<?= CURRENCY ?>) *</label>
                    <input id="sqPrice" type="number" name="quoted_price" class="form-control mono" min="0.01" step="0.01" required>
                </div>
                <div>
                    <label class="form-label" for="sqLead">Lead Time (Days)</label>
                    <input id="sqLead" type="number" name="lead_time_days" class="form-control mono" min="0" value="3">
                </div>
                <div class="span-2">
                    <button type="submit" class="btn btn-dark btn-sm">Save Supplier Quote</button>
                </div>
            </form>
        </div>
    </section>
</div>

<!-- Requisitions Queue -->
<section class="card" style="margin-block-end:20px;">
    <div class="card-header"><h2 class="card-header__title">Purchase Requisitions</h2><span class="toolbar-meta"><?= count($reqs) ?> records</span></div>
    <div class="table-responsive">
        <table class="table table-stack">
            <thead><tr><th>Req #</th><th>Department &amp; Requester</th><th style="text-align:end;">Est. Total</th><th>Status</th><th>Actions</th></tr></thead>
            <tbody>
                <?php if (empty($reqs)): ?>
                <tr><td colspan="5" style="text-align:center;color:var(--muted);padding:24px;">No purchase requisitions yet.</td></tr>
                <?php else: foreach ($reqs as $r): ?>
                <tr>
                    <td class="mono cell-primary" style="color:var(--primary);"><?= e($r['req_number']) ?></td>
                    <td>
                        <div class="cell-primary"><?= e($r['department'] ?: 'General') ?></div>
                        <div class="cell-sub"><?= e($r['requester_name'] ?: 'Staff') ?> &middot; <?= (int)$r['line_count'] ?> item(s)</div>
                    </td>
                    <td class="cell-num cell-primary"><?= format_money($r['estimated_total']) ?></td>
                    <td><span class="sku-chip"><?= strtoupper(str_replace('_', ' ', e($r['status']))) ?></span></td>
                    <td>
                        <div class="module-actions">
                            <?php if ($r['status'] === 'pending_approval' && $canApprove): ?>
                            <?= post_action_btn('requisitions.php', ['form_action' => 'decide_req', 'id' => (int)$r['id'], 'decision' => 'approve'], 'Approve', 'btn btn-sm btn-success') ?>
                            <?= post_action_btn('requisitions.php', ['form_action' => 'decide_req', 'id' => (int)$r['id'], 'decision' => 'reject'], 'Reject', 'btn btn-sm btn-danger') ?>
                            <?php elseif ($r['status'] === 'approved' && !empty($suppliers)): ?>
                            <form method="post" style="display:inline-flex;gap:5px;align-items:center;">
                                <?= csrf_field() ?>
                                <input type="hidden" name="form_action" value="convert_req">
                                <input type="hidden" name="id" value="<?= (int)$r['id'] ?>">
                                <select name="supplier_id" class="form-select" style="height:30px;padding:2px 6px;font-size:0.78rem;width:auto;" required>
                                    <?php foreach ($suppliers as $s): ?><option value="<?= (int)$s['id'] ?>"><?= e($s['name']) ?></option><?php endforeach; ?>
                                </select>
                                <button type="submit" class="btn btn-sm btn-primary">Convert → PO</button>
                            </form>
                            <?php elseif (!empty($r['converted_po_id'])): ?>
                            <a href="view.php?id=<?= (int)$r['converted_po_id'] ?>" class="btn btn-sm btn-outline-secondary">View PO</a>
                            <?php endif; ?>
                        </div>
                    </td>
                </tr>
                <?php endforeach; endif; ?>
            </tbody>
        </table>
    </div>
</section>

<!-- Supplier Catalog Quotes Comparison -->
<section class="card">
    <div class="card-header"><h2 class="card-header__title">Supplier Catalog Price Quotes</h2><span class="toolbar-meta"><?= count($catalogQuotes) ?> quotes</span></div>
    <div class="table-responsive">
        <table class="table">
            <thead><tr><th>Product</th><th>Supplier</th><th style="text-align:end;">Quoted Price</th><th style="text-align:center;">Lead Time</th></tr></thead>
            <tbody>
                <?php if (empty($catalogQuotes)): ?>
                <tr><td colspan="4" style="text-align:center;color:var(--muted);padding:20px;">No supplier catalog quotes entered yet.</td></tr>
                <?php else: foreach ($catalogQuotes as $cq): ?>
                <tr>
                    <td class="cell-primary"><?= e($cq['product_name']) ?></td>
                    <td><?= e($cq['supplier_name']) ?></td>
                    <td class="cell-num cell-primary" style="color:var(--success);"><?= format_money($cq['quoted_price']) ?></td>
                    <td style="text-align:center;" class="mono"><?= (int)$cq['lead_time_days'] ?> days</td>
                </tr>
                <?php endforeach; endif; ?>
            </tbody>
        </table>
    </div>
</section>

<?php include __DIR__ . '/../../includes/footer.php'; ?>
