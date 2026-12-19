<?php
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/helpers.php';

use App\Core\Auth;
use App\Core\Flash;
use App\Services\InventoryService;

Auth::requirePermission($pdo, 'inventory.manage');

$products = $pdo->query("
    SELECT p.id, p.name, p.sku, p.stock_qty, COALESCE(u.short_name, 'pcs') AS unit_short
    FROM products p
    LEFT JOIN units u ON u.id = p.unit_id
    WHERE p.is_active = 1
    ORDER BY p.name ASC
")->fetchAll();

if (is_post()) {
    $productId = (int)($_POST['product_id'] ?? 0);
    $mode      = $_POST['mode'] ?? 'stock_out';
    $qty       = (float)($_POST['qty'] ?? 0);
    $notes     = trim($_POST['notes'] ?? 'Manual stock out');

    if ($productId <= 0 || ($mode === 'stock_out' && $qty <= 0)) {
        Flash::set('danger', 'Please select a product and enter a valid quantity.');
    } else {
        $pdo->beginTransaction();
        try {
            if ($mode === 'set_exact') {
                $cur = (float)$pdo->query("SELECT stock_qty FROM products WHERE id = {$productId}")->fetchColumn();
                $delta = $qty - $cur;
                $newBal = InventoryService::recordMovement($pdo, $productId, 'adjustment', $delta, 'manual', null, "Stock count adjustment: {$notes}", Auth::id());
            } else {
                $newBal = InventoryService::recordMovement($pdo, $productId, 'stock_out', $qty, 'manual', null, $notes, Auth::id());
            }
            $pdo->commit();
            Flash::set('success', "Inventory updated. New balance: " . format_qty($newBal));
            redirect('stock_history.php?product_id=' . $productId);
        } catch (Throwable $e) {
            $pdo->rollBack();
            Flash::set('danger', $e->getMessage());
        }
    }
}

$pageTitle = page_title('Stock Out & Adjustment');
include __DIR__ . '/../../includes/header.php';
include __DIR__ . '/../../includes/navbar.php';
?>

<div class="page-head">
    <div>
        <h1 class="page-head__title">Stock Out &amp; Adjustments</h1>
        <p class="page-head__sub">Record damaged goods, workshop consumption, shrinkage, or physical stock count corrections</p>
    </div>
    <div class="page-head__actions">
        <a href="stock_history.php" class="btn btn-outline-secondary btn-sm">← Inventory History</a>
    </div>
</div>

<div class="card form-card">
    <div class="card-body">
        <form method="post" class="form-grid">
            <div class="span-2">
                <label class="form-label" for="soProd">Product *</label>
                <select id="soProd" name="product_id" class="form-select" required>
                    <option value="">— Select Product —</option>
                    <?php foreach ($products as $p): ?>
                    <option value="<?= (int)$p['id'] ?>">
                        <?= e($p['name']) ?><?= $p['sku'] ? ' [' . e($p['sku']) . ']' : '' ?> — Current: <?= format_qty($p['stock_qty']) ?> <?= e($p['unit_short']) ?>
                    </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div>
                <label class="form-label" for="soMode">Action Type *</label>
                <select id="soMode" name="mode" class="form-select">
                    <option value="stock_out">Deduct Quantity (Stock Out / Damaged)</option>
                    <option value="set_exact">Set Exact Physical Count (Audit Adjustment)</option>
                </select>
            </div>
            <div>
                <label class="form-label" for="soQty">Quantity (Base Unit) *</label>
                <input id="soQty" type="number" name="qty" class="form-control mono" min="0" step="0.01" required>
            </div>
            <div class="span-2">
                <label class="form-label" for="soNotes">Reason *</label>
                <input id="soNotes" type="text" name="notes" class="form-control" required placeholder="e.g. Broken tiles during handling, monthly physical count">
            </div>
            <div class="span-2 form-actions">
                <button type="submit" class="btn btn-danger">Submit Adjustment</button>
                <a href="stock_history.php" class="btn btn-secondary">Cancel</a>
            </div>
        </form>
    </div>
</div>

<?php include __DIR__ . '/../../includes/footer.php'; ?>
