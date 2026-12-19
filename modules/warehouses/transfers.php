<?php
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/helpers.php';

use App\Core\Auth;
use App\Core\Flash;
use App\Services\WarehouseService;

Auth::requirePermission($pdo, 'branches.manage');

if (is_post()) {
    $fromWh = (int)($_POST['from_warehouse_id'] ?? 0);
    $toWh   = (int)($_POST['to_warehouse_id'] ?? 0);
    $notes  = trim($_POST['notes'] ?? '');
    $items  = [];
    foreach (($_POST['product_id'] ?? []) as $i => $pid) {
        $items[] = ['product_id' => (int)$pid, 'qty' => (float)($_POST['qty'][$i] ?? 0)];
    }

    try {
        $trNo = WarehouseService::transfer($pdo, $fromWh, $toWh, $items, $notes, Auth::id());
        Flash::set('success', "Stock transfer {$trNo} completed successfully.");
        redirect('transfers.php');
    } catch (Throwable $e) {
        Flash::set('danger', $e->getMessage());
    }
}

$warehouses = $pdo->query("
    SELECT w.id, w.name, w.code, b.name AS branch_name
    FROM warehouses w
    JOIN branches b ON b.id = w.branch_id
    WHERE w.is_active = 1
    ORDER BY w.is_default DESC, w.name ASC
")->fetchAll();

$products = $pdo->query("SELECT id, name, sku, stock_qty FROM products WHERE is_active = 1 ORDER BY name ASC")->fetchAll();

$transfers = $pdo->query("
    SELECT t.*,
           fw.name AS from_wh, tw.name AS to_wh,
           u.full_name AS staff_name,
           (SELECT COUNT(*) FROM stock_transfer_items ti WHERE ti.transfer_id = t.id) AS item_count,
           (SELECT COALESCE(SUM(ti.qty), 0) FROM stock_transfer_items ti WHERE ti.transfer_id = t.id) AS total_qty
    FROM stock_transfers t
    JOIN warehouses fw ON fw.id = t.from_warehouse_id
    JOIN warehouses tw ON tw.id = t.to_warehouse_id
    LEFT JOIN users u ON u.id = t.user_id
    ORDER BY t.created_at DESC
    LIMIT 60
")->fetchAll();

$pageTitle = page_title('Inter-Warehouse Stock Transfers');
include __DIR__ . '/../../includes/header.php';
include __DIR__ . '/../../includes/navbar.php';
?>

<div class="page-head">
    <div>
        <h1 class="page-head__title">Inter-Warehouse Stock Transfers</h1>
        <p class="page-head__sub">Move inventory between main yard, branch showrooms, and storage depots</p>
    </div>
    <div class="page-head__actions">
        <a href="index.php" class="btn btn-outline-secondary btn-sm">← Warehouses</a>
    </div>
</div>

<section class="card form-card" style="margin-block-end:20px;">
    <div class="card-header"><h2 class="card-header__title">New Stock Transfer</h2></div>
    <div class="card-body">
        <?php if (count($warehouses) < 2): ?>
        <div class="alert alert-info">Create at least 2 warehouses under <a href="index.php">Warehouses</a> before recording a stock transfer.</div>
        <?php else: ?>
        <form method="post">
            <div class="form-grid" style="margin-block-end:16px;">
                <div>
                    <label class="form-label" for="trFrom">From Warehouse *</label>
                    <select id="trFrom" name="from_warehouse_id" class="form-select" required>
                        <?php foreach ($warehouses as $w): ?>
                        <option value="<?= (int)$w['id'] ?>"><?= e($w['name']) ?> (<?= e($w['branch_name']) ?>)</option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div>
                    <label class="form-label" for="trTo">To Warehouse *</label>
                    <select id="trTo" name="to_warehouse_id" class="form-select" required>
                        <?php foreach ($warehouses as $idx => $w): ?>
                        <option value="<?= (int)$w['id'] ?>" <?= $idx === 1 ? 'selected' : '' ?>><?= e($w['name']) ?> (<?= e($w['branch_name']) ?>)</option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div>
                    <label class="form-label" for="trProd">Product *</label>
                    <select id="trProd" name="product_id[]" class="form-select" required>
                        <option value="">— Select Product —</option>
                        <?php foreach ($products as $p): ?>
                        <option value="<?= (int)$p['id'] ?>"><?= e($p['name']) ?><?= $p['sku'] ? ' [' . e($p['sku']) . ']' : '' ?> (Total: <?= format_qty($p['stock_qty']) ?>)</option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div>
                    <label class="form-label" for="trQty">Transfer Qty *</label>
                    <input id="trQty" type="number" name="qty[]" class="form-control mono" min="0.01" step="0.01" required>
                </div>
                <div class="span-2">
                    <label class="form-label" for="trNotes">Notes / Vehicle Ref</label>
                    <input id="trNotes" type="text" name="notes" class="form-control" placeholder="e.g. Lorry dispatch to Branch 2">
                </div>
                <div class="span-2">
                    <button type="submit" class="btn btn-primary">Execute Transfer</button>
                </div>
            </div>
        </form>
        <?php endif; ?>
    </div>
</section>

<section class="card">
    <div class="card-header"><h2 class="card-header__title">Transfer History</h2></div>
    <?php if (empty($transfers)): ?>
    <div class="empty-state">
        <div class="empty-state__title">No transfers recorded yet</div>
        <div class="empty-state__desc">Completed inter-warehouse stock movements will appear here.</div>
    </div>
    <?php else: ?>
    <div class="table-responsive">
        <table class="table table-stack">
            <thead><tr><th>Transfer #</th><th>Date</th><th>From → To</th><th style="text-align:end;">Items / Qty</th><th>Staff</th></tr></thead>
            <tbody>
                <?php foreach ($transfers as $t): ?>
                <tr>
                    <td data-label="Transfer #" class="mono cell-primary" style="color:var(--primary);"><?= e($t['transfer_number']) ?></td>
                    <td data-label="Date" class="mono" style="color:var(--muted);"><?= date('d M Y, H:i', strtotime($t['created_at'])) ?></td>
                    <td data-label="Route">
                        <span class="sku-chip"><?= e($t['from_wh']) ?></span> → <span class="sku-chip"><?= e($t['to_wh']) ?></span>
                        <?php if ($t['notes']): ?><div class="cell-sub"><?= e($t['notes']) ?></div><?php endif; ?>
                    </td>
                    <td data-label="Qty" class="cell-num"><?= (int)$t['item_count'] ?> item(s) / <?= format_qty($t['total_qty']) ?></td>
                    <td data-label="Staff"><?= e($t['staff_name'] ?: 'Staff') ?></td>
                </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <?php endif; ?>
</section>

<?php include __DIR__ . '/../../includes/footer.php'; ?>
