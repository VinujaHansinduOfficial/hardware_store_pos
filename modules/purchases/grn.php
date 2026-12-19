<?php
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/helpers.php';

use App\Core\Auth;
use App\Core\ErrorHandler;
use App\Core\Flash;
use App\Core\TenantScope;
use App\Services\PurchaseService;

Auth::requirePermission($pdo, 'purchases.manage');
$tenantId = TenantScope::id($pdo);

$poId = (int)($_GET['po_id'] ?? $_POST['purchase_id'] ?? 0);

// Process GRN submission
if (is_post() && $poId > 0) {
    $receivedRows = [];
    $piIds = $_POST['purchase_item_id'] ?? [];
    $pIds  = $_POST['product_id'] ?? [];
    $qtys  = $_POST['qty_received'] ?? [];
    $costs = $_POST['unit_cost'] ?? [];

    foreach ($piIds as $i => $piId) {
        $receivedRows[] = [
            'purchase_item_id' => (int)$piId,
            'product_id'       => (int)($pIds[$i] ?? 0),
            'qty_received'     => (float)($qtys[$i] ?? 0),
            'unit_cost'        => (float)($costs[$i] ?? 0),
        ];
    }

    $paidNow     = (float)($_POST['paid_now'] ?? 0);
    $notes       = trim($_POST['notes'] ?? '');
    $supInvNo    = trim((string)($_POST['supplier_invoice_no'] ?? ''));
    $supInvDate  = trim((string)($_POST['supplier_invoice_date'] ?? ''));

    try {
        $grnId = PurchaseService::receiveGrn(
            $pdo,
            $poId,
            $receivedRows,
            $paidNow,
            $notes,
            Auth::id(),
            $supInvNo,
            $supInvDate,
            $tenantId
        );
        Flash::set('success', "GRN #{$grnId} recorded! Inventory stock, supplier invoice, and supplier balance updated.");
        redirect('grn.php?po_id=' . $poId);
    } catch (RuntimeException $e) {
        Flash::set('danger', $e->getMessage());
        redirect('grn.php?po_id=' . $poId);
    } catch (Throwable $e) {
        ErrorHandler::log('GRN_ERR', $e->getMessage());
        Flash::set('danger', 'Unable to record GRN. Please try again.');
        redirect('grn.php?po_id=' . $poId);
    }
}

$openStmt = $pdo->prepare("
    SELECT po.id, po.po_number, po.status, po.purchase_date, s.name AS supplier_name
    FROM purchases po
    JOIN suppliers s ON s.id = po.supplier_id
    WHERE po.tenant_id = ?
    ORDER BY FIELD(po.status, 'pending', 'partial', 'received'), po.id DESC
    LIMIT 100
");
$openStmt->execute([$tenantId]);
$openPos = $openStmt->fetchAll();

$selectedPo = null;
$poItems = [];
$poGrns = [];

if ($poId > 0) {
    $st = $pdo->prepare("
        SELECT po.*, s.name AS supplier_name, s.phone AS supplier_phone
        FROM purchases po
        JOIN suppliers s ON s.id = po.supplier_id
        WHERE po.id = ? AND po.tenant_id = ?
    ");
    $st->execute([$poId, $tenantId]);
    $selectedPo = $st->fetch();

    if ($selectedPo) {
        $it = $pdo->prepare("
            SELECT pi.*, p.name AS product_name, p.sku, COALESCE(u.short_name, 'pcs') AS unit_short
            FROM purchase_items pi
            JOIN products p ON p.id = pi.product_id
            LEFT JOIN units u ON u.id = p.unit_id
            WHERE pi.purchase_id = ?
            ORDER BY pi.id ASC
        ");
        $it->execute([$poId]);
        $poItems = $it->fetchAll();

        $gr = $pdo->prepare("
            SELECT g.*, usr.full_name AS staff_name
            FROM grns g
            LEFT JOIN users usr ON usr.id = g.received_by
            WHERE g.purchase_id = ?
            ORDER BY g.received_date DESC
        ");
        $gr->execute([$poId]);
        $poGrns = $gr->fetchAll();
    }
}

$pageTitle = page_title('Goods Received Note (GRN)');
include __DIR__ . '/../../includes/header.php';
include __DIR__ . '/../../includes/navbar.php';
?>

<div class="page-head">
    <div>
        <h1 class="page-head__title">Goods Received Note (GRN)</h1>
        <p class="page-head__sub">Verify delivered quantities against Purchase Orders and post stock into inventory</p>
    </div>
    <div class="page-head__actions">
        <a href="purchase_order.php" class="btn btn-outline-secondary btn-sm">+ New PO</a>
        <a href="orders.php" class="btn btn-outline-secondary btn-sm">← Purchase Orders</a>
    </div>
</div>

<!-- PO Selector -->
<section class="card" style="margin-block-end:18px;">
    <div class="card-body">
        <form method="get" style="display:flex;gap:10px;align-items:end;flex-wrap:wrap;">
            <div style="flex:1;min-width:260px;">
                <label class="form-label" for="selPo">Select Purchase Order</label>
                <select id="selPo" name="po_id" class="form-select" onchange="this.form.submit()">
                    <option value="0">— Choose a Purchase Order —</option>
                    <?php foreach ($openPos as $op): ?>
                    <option value="<?= (int)$op['id'] ?>" <?= $poId === (int)$op['id'] ? 'selected' : '' ?>>
                        <?= e($op['po_number']) ?> — <?= e($op['supplier_name']) ?> [<?= strtoupper(e($op['status'])) ?>] (<?= date('d M Y', strtotime($op['purchase_date'])) ?>)
                    </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <button type="submit" class="btn btn-primary">Load PO</button>
        </form>
    </div>
</section>

<?php if ($selectedPo): ?>
    <?php $canReceive = ($selectedPo['status'] !== 'received'); ?>
    <section class="card" style="margin-block-end:18px;">
        <div class="card-header">
            <h2 class="card-header__title">
                <?= e($selectedPo['po_number']) ?> &middot; <?= e($selectedPo['supplier_name']) ?>
            </h2>
            <span class="status-badge <?= $selectedPo['status'] === 'received' ? 'status-badge--success' : ($selectedPo['status'] === 'partial' ? 'status-badge--info' : 'status-badge--warning') ?>">
                <?= ucfirst(e($selectedPo['status'])) ?>
            </span>
        </div>

        <form method="post">
            <input type="hidden" name="purchase_id" value="<?= (int)$selectedPo['id'] ?>">
            <div class="table-responsive">
                <table class="table">
                    <thead>
                        <tr>
                            <th>Product</th>
                            <th style="text-align:end;">Ordered</th>
                            <th style="text-align:end;">Received So Far</th>
                            <th style="text-align:end;">Remaining</th>
                            <th style="width:140px;">Receive Now</th>
                            <th style="width:150px;">Unit Cost (<?= CURRENCY ?>)</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($poItems as $item):
                            $rem = max(0.0, (float)$item['qty'] - (float)$item['received_qty']);
                        ?>
                        <tr>
                            <td>
                                <div class="cell-primary"><?= e($item['product_name']) ?></div>
                                <?php if ($item['sku']): ?><div class="cell-sub mono"><?= e($item['sku']) ?></div><?php endif; ?>
                            </td>
                            <td class="cell-num"><?= format_qty($item['qty']) ?> <?= e($item['unit_short']) ?></td>
                            <td class="cell-num" style="color:var(--success);"><?= format_qty($item['received_qty']) ?></td>
                            <td class="cell-num cell-primary"><?= format_qty($rem) ?></td>
                            <td>
                                <input type="hidden" name="purchase_item_id[]" value="<?= (int)$item['id'] ?>">
                                <input type="hidden" name="product_id[]" value="<?= (int)$item['product_id'] ?>">
                                <input type="number" name="qty_received[]" class="form-control mono"
                                       min="0" max="<?= $rem ?>" step="0.01" value="<?= $rem ?>"
                                       <?= $rem <= 0 ? 'readonly' : '' ?>>
                            </td>
                            <td>
                                <input type="number" name="unit_cost[]" class="form-control mono"
                                       min="0" step="0.01" value="<?= number_format((float)$item['unit_cost'], 2, '.', '') ?>"
                                       <?= $rem <= 0 ? 'readonly' : '' ?>>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>

            <?php if ($canReceive): ?>
            <div class="card-body" style="border-block-start:1px solid var(--border);">
                <div class="form-grid">
                    <div>
                        <label class="form-label" for="grnInvNo">Supplier Invoice #</label>
                        <input id="grnInvNo" type="text" name="supplier_invoice_no" class="form-control mono" placeholder="e.g. INV-2026-4021">
                    </div>
                    <div>
                        <label class="form-label" for="grnInvDate">Supplier Invoice Date</label>
                        <input id="grnInvDate" type="date" name="supplier_invoice_date" class="form-control" value="<?= date('Y-m-d') ?>">
                    </div>
                    <div>
                        <label class="form-label" for="grnPaid">Paid on Delivery (<?= CURRENCY ?>)</label>
                        <input id="grnPaid" type="number" name="paid_now" class="form-control mono" min="0" step="0.01" value="0.00">
                        <small class="form-hint">Any unpaid balance is added to supplier's outstanding payable.</small>
                    </div>
                    <div>
                        <label class="form-label" for="grnNotes">Delivery / Receiving Note</label>
                        <input id="grnNotes" type="text" name="notes" class="form-control" placeholder="e.g. Lorry WP-LD-2011, all intact">
                    </div>
                    <div class="span-2">
                        <button type="submit" class="btn btn-success">Confirm GRN &amp; Post Stock</button>
                    </div>
                </div>
            </div>
            <?php endif; ?>
        </form>
    </section>

    <!-- GRN History for this PO -->
    <?php if (!empty($poGrns)): ?>
    <section class="card">
        <div class="card-header"><h2 class="card-header__title">GRN History for <?= e($selectedPo['po_number']) ?></h2></div>
        <div class="table-responsive">
            <table class="table">
                <thead>
                    <tr>
                        <th>GRN #</th>
                        <th>Supplier Invoice</th>
                        <th>Received Date</th>
                        <th>Received By</th>
                        <th>Notes</th>
                        <th style="text-align:end;">Value Received</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($poGrns as $g): ?>
                    <tr>
                        <td class="mono cell-primary" style="color:var(--primary);"><?= e($g['grn_number']) ?></td>
                        <td class="mono"><?= !empty($g['supplier_invoice_no']) ? e($g['supplier_invoice_no']) : '—' ?></td>
                        <td class="mono" style="color:var(--muted);"><?= date('d M Y, H:i', strtotime($g['received_date'])) ?></td>
                        <td><?= e($g['staff_name'] ?: 'System') ?></td>
                        <td><?= e($g['notes'] ?: '—') ?></td>
                        <td class="cell-num cell-primary"><?= format_money($g['total_received_value']) ?></td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </section>
    <?php endif; ?>
<?php endif; ?>

<?php include __DIR__ . '/../../includes/footer.php'; ?>
