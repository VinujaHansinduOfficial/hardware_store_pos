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

if (is_post() && $poId > 0) {
    $productId = (int)($_POST['product_id'] ?? 0);
    $qty       = (float)($_POST['qty'] ?? 0);
    $reason    = trim((string)($_POST['reason'] ?? ''));

    try {
        $credit = PurchaseService::processPurchaseReturn($pdo, $poId, $productId, $qty, $reason, Auth::id(), $tenantId);
        Flash::set('success', 'Purchase return recorded! Deducted inventory and credited supplier balance by ' . format_money($credit) . '.');
    } catch (RuntimeException $e) {
        Flash::set('danger', $e->getMessage());
    } catch (Throwable $e) {
        ErrorHandler::log('PURCHASE_RET_ERR', $e->getMessage());
        Flash::set('danger', 'Unable to process purchase return.');
    }
    redirect('returns.php?po_id=' . $poId);
}

$poListStmt = $pdo->prepare("
    SELECT po.id, po.po_number, po.purchase_date, s.name AS supplier_name
    FROM purchases po
    JOIN suppliers s ON s.id = po.supplier_id
    WHERE po.tenant_id = ? AND po.status IN ('partial', 'received')
    ORDER BY po.id DESC
    LIMIT 100
");
$poListStmt->execute([$tenantId]);
$poList = $poListStmt->fetchAll();

$poItems = [];
if ($poId > 0) {
    $itStmt = $pdo->prepare("
        SELECT pi.*, p.name AS product_name, p.sku,
               COALESCE((SELECT SUM(pr.qty) FROM purchase_returns pr WHERE pr.purchase_id = pi.purchase_id AND pr.product_id = pi.product_id), 0) AS already_returned
        FROM purchase_items pi
        JOIN purchases po ON po.id = pi.purchase_id
        JOIN products p ON p.id = pi.product_id
        WHERE pi.purchase_id = ? AND po.tenant_id = ? AND pi.received_qty > 0
    ");
    $itStmt->execute([$poId, $tenantId]);
    $poItems = $itStmt->fetchAll();
}

$histStmt = $pdo->prepare("
    SELECT pr.*, po.po_number, s.name AS supplier_name, p.name AS product_name
    FROM purchase_returns pr
    JOIN purchases po ON po.id = pr.purchase_id
    JOIN suppliers s ON s.id = pr.supplier_id
    JOIN products p ON p.id = pr.product_id
    WHERE pr.tenant_id = ?
    ORDER BY pr.id DESC
    LIMIT 60
");
$histStmt->execute([$tenantId]);
$returns = $histStmt->fetchAll();

$pageTitle = page_title('Purchase Returns');
include __DIR__ . '/../../includes/header.php';
include __DIR__ . '/../../includes/navbar.php';
?>

<div class="page-head">
    <div>
        <h1 class="page-head__title">Purchase Returns to Supplier</h1>
        <p class="page-head__sub">Return damaged or excess received goods, automatically deduct stock, and credit down supplier payables</p>
    </div>
    <div class="page-head__actions">
        <a href="orders.php" class="btn btn-outline-secondary btn-sm">← Purchase Orders</a>
    </div>
</div>

<section class="card" style="margin-block-end:18px;">
    <div class="card-body">
        <form method="get" style="display:flex;gap:10px;align-items:end;flex-wrap:wrap;">
            <div style="flex:1;max-inline-size:400px;">
                <label class="form-label" for="prPo">Select Received Purchase Order</label>
                <select id="prPo" name="po_id" class="form-select" onchange="this.form.submit()">
                    <option value="0">— Select PO —</option>
                    <?php foreach ($poList as $p): ?>
                    <option value="<?= (int)$p['id'] ?>" <?= $poId === (int)$p['id'] ? 'selected' : '' ?>>
                        <?= e($p['po_number']) ?> — <?= e($p['supplier_name']) ?> (<?= date('d M Y', strtotime($p['purchase_date'])) ?>)
                    </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <button type="submit" class="btn btn-primary">Load Items</button>
        </form>
    </div>
</section>

<?php if ($poId > 0 && !empty($poItems)): ?>
<section class="card form-card" style="margin-block-end:20px;">
    <div class="card-header"><h2 class="card-header__title">Return Received Goods</h2></div>
    <div class="card-body">
        <form method="post" class="form-grid">
            <?= csrf_field() ?>
            <input type="hidden" name="purchase_id" value="<?= $poId ?>">
            <div class="span-2">
                <label class="form-label" for="prProd">Product to Return *</label>
                <select id="prProd" name="product_id" class="form-select" required>
                    <?php foreach ($poItems as $it):
                        $rem = max(0.0, (float)$it['received_qty'] - (float)$it['already_returned']);
                        if ($rem <= 0) continue;
                    ?>
                    <option value="<?= (int)$it['product_id'] ?>">
                        <?= e($it['product_name']) ?> — Returnable: <?= format_qty($rem) ?> @ <?= format_money($it['unit_cost']) ?>
                    </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div>
                <label class="form-label" for="prQty">Return Qty *</label>
                <input id="prQty" type="number" name="qty" class="form-control mono" min="0.01" step="0.01" required>
            </div>
            <div>
                <label class="form-label" for="prReason">Reason *</label>
                <input id="prReason" type="text" name="reason" class="form-control" required placeholder="e.g. Damaged packaging, wrong gauge delivered">
            </div>
            <div class="span-2">
                <button type="submit" class="btn btn-danger">Submit Purchase Return &amp; Deduct Stock</button>
            </div>
        </form>
    </div>
</section>
<?php endif; ?>

<section class="card">
    <div class="card-header"><h2 class="card-header__title">Purchase Return History</h2><span class="toolbar-meta"><?= count($returns) ?> entries</span></div>
    <?php if (empty($returns)): ?>
    <div class="empty-state">
        <div class="empty-state__title">No purchase returns logged</div>
        <div class="empty-state__desc">Returned supplier deliveries will appear here with stock and payable adjustments.</div>
    </div>
    <?php else: ?>
    <div class="table-responsive">
        <table class="table table-stack">
            <thead><tr><th>Date</th><th>PO #</th><th>Supplier</th><th>Product</th><th style="text-align:end;">Qty</th><th style="text-align:end;">Credit Value</th><th>Reason</th></tr></thead>
            <tbody>
                <?php foreach ($returns as $r): ?>
                <tr>
                    <td class="mono" style="color:var(--muted);font-size:0.8rem;"><?= date('d M Y, H:i', strtotime($r['return_date'])) ?></td>
                    <td class="mono cell-primary"><?= e($r['po_number']) ?></td>
                    <td><?= e($r['supplier_name']) ?></td>
                    <td class="cell-primary"><?= e($r['product_name']) ?></td>
                    <td class="cell-num"><?= format_qty($r['qty']) ?></td>
                    <td class="cell-num" style="color:var(--success);font-weight:700;"><?= format_money($r['refund_amount']) ?></td>
                    <td><?= e($r['reason'] ?: '—') ?></td>
                </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <?php endif; ?>
</section>

<?php include __DIR__ . '/../../includes/footer.php'; ?>
