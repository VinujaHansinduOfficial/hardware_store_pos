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
    $qty       = (float)($_POST['qty'] ?? 0);
    $notes     = trim($_POST['notes'] ?? 'Manual stock in');

    if ($productId <= 0 || $qty <= 0) {
        Flash::set('danger', 'Please select a product and enter a quantity greater than 0.');
    } else {
        $pdo->beginTransaction();
        try {
            $newBal = InventoryService::recordMovement($pdo, $productId, 'stock_in', $qty, 'manual', null, $notes, Auth::id());
            $pdo->commit();
            Flash::set('success', "Stock added successfully. New balance: " . format_qty($newBal));
            redirect('stock_history.php?product_id=' . $productId);
        } catch (Throwable $e) {
            $pdo->rollBack();
            Flash::set('danger', $e->getMessage());
        }
    }
}

$pageTitle = page_title('Stock In');
include __DIR__ . '/../../includes/header.php';
include __DIR__ . '/../../includes/navbar.php';
?>

<div class="page-head">
    <div>
        <h1 class="page-head__title">Manual Stock In</h1>
        <p class="page-head__sub">Add inventory outside of Purchase Orders (found stock, samples, opening adjustments)</p>
    </div>
    <div class="page-head__actions">
        <a href="stock_history.php" class="btn btn-outline-secondary btn-sm">← Inventory History</a>
    </div>
</div>

<div class="card form-card">
    <div class="card-body">
        <form method="post" class="form-grid">
            <div class="span-2">
                <label class="form-label" for="siProd">Product *</label>
                <select id="siProd" name="product_id" class="form-select" required>
                    <option value="">— Select Product —</option>
                    <?php foreach ($products as $p): ?>
                    <option value="<?= (int)$p['id'] ?>">
                        <?= e($p['name']) ?><?= $p['sku'] ? ' [' . e($p['sku']) . ']' : '' ?> — Current: <?= format_qty($p['stock_qty']) ?> <?= e($p['unit_short']) ?>
                    </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div>
                <label class="form-label" for="siQty">Quantity to Add (Base Unit) *</label>
                <input id="siQty" type="number" name="qty" class="form-control mono" min="0.01" step="0.01" required>
            </div>
            <div>
                <label class="form-label" for="siNotes">Reason / Reference Note *</label>
                <input id="siNotes" type="text" name="notes" class="form-control" required placeholder="e.g. Stock count surplus, direct vendor drop">
            </div>
            <div class="span-2 form-actions">
                <button type="submit" class="btn btn-success">Record Stock In</button>
                <a href="stock_history.php" class="btn btn-secondary">Cancel</a>
            </div>
        </form>
    </div>
</div>

<?php include __DIR__ . '/../../includes/footer.php'; ?>
