<?php
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/helpers.php';

use App\Core\Auth;
use App\Core\Flash;
use App\Core\TenantScope;
use App\Services\OnlineOrderService;

Auth::requirePermission($pdo, 'online_orders.manage');
$tenantId = TenantScope::id($pdo);

if (is_post()) {
    $act = (string)($_POST['form_action'] ?? '');
    try {
        if ($act === 'set_status') {
            OnlineOrderService::updateStatus($pdo, (int)($_POST['order_id'] ?? 0), (string)($_POST['status'] ?? ''), Auth::id(), $tenantId);
            Flash::set('success', 'Online order status updated.');
        } elseif ($act === 'sync_pos') {
            $res = OnlineOrderService::syncOrderToPosSale($pdo, (int)($_POST['order_id'] ?? 0), (string)($_POST['payment_method'] ?? 'Cash'), Auth::id(), $tenantId);
            Flash::set('success', "Online order synced to POS Sale #{$res['sale_id']}! Inventory deducted once atomically.");
        } elseif ($act === 'toggle_public') {
            $pid = (int)($_POST['product_id'] ?? 0);
            $pdo->prepare("UPDATE products SET is_public = IF(is_public = 1, 0, 1) WHERE id = ? AND tenant_id = ?")->execute([$pid, $tenantId]);
            Flash::set('info', 'Product catalogue visibility toggled.');
        } elseif ($act === 'toggle_featured') {
            $pid = (int)($_POST['product_id'] ?? 0);
            $pdo->prepare("UPDATE products SET is_featured = IF(is_featured = 1, 0, 1) WHERE id = ? AND tenant_id = ?")->execute([$pid, $tenantId]);
            Flash::set('info', 'Product featured badge toggled.');
        }
    } catch (Throwable $e) {
        Flash::set('danger', $e->getMessage());
    }
    redirect('index.php');
}

$oSt = $pdo->prepare("
    SELECT o.*, b.name AS branch_name,
           (SELECT COUNT(*) FROM online_order_items oi WHERE oi.order_id = o.id) AS item_count
    FROM online_orders o
    LEFT JOIN branches b ON b.id = o.branch_id
    WHERE o.tenant_id = ?
    ORDER BY FIELD(o.status,'pending_confirmation','confirmed','processing','synced_to_pos','completed','cancelled'), o.id DESC
    LIMIT 100
");
$oSt->execute([$tenantId]);
$orders = $oSt->fetchAll();

$catSt = $pdo->prepare("SELECT id, name, sku, selling_price, is_public, is_featured FROM products WHERE tenant_id = ? AND is_active = 1 ORDER BY is_featured DESC, name ASC LIMIT 80");
$catSt->execute([$tenantId]);
$catalogueProducts = $catSt->fetchAll();

$pageTitle = page_title('Online Orders & Public Catalogue Admin');
include __DIR__ . '/../../includes/header.php';
include __DIR__ . '/../../includes/navbar.php';
?>

<div class="page-head">
    <div>
        <h1 class="page-head__title">Online Orders &amp; Storefront Catalogue</h1>
        <p class="page-head__sub">Confirm incoming online orders, synchronize atomically to POS sales (zero double stock deduction), and control public catalogue visibility</p>
    </div>
    <div class="page-head__actions">
        <a href="<?= BASE_URL ?>/store/index.php" target="_blank" class="btn btn-outline-secondary btn-sm">Open Public Catalogue &#8599;</a>
        <a href="<?= BASE_URL ?>/store/portal.php" target="_blank" class="btn btn-outline-secondary btn-sm">Customer Portal &#8599;</a>
    </div>
</div>

<section class="card" style="margin-block-end:20px;">
    <div class="card-header"><h2 class="card-header__title">Incoming Online Orders</h2></div>
    <?php if (empty($orders)): ?>
    <div class="empty-state">
        <div class="empty-state__title">No online orders yet</div>
        <div class="empty-state__desc">Customer orders placed from the public catalogue will appear here for manual confirmation and POS sync.</div>
    </div>
    <?php else: ?>
    <div class="table-responsive">
        <table class="table table-stack">
            <thead><tr><th>Order #</th><th>Customer &amp; Branch</th><th>Fulfillment</th><th style="text-align:end;">Total</th><th>Status</th><th>Actions</th></tr></thead>
            <tbody>
                <?php foreach ($orders as $o):
                    $st = (string)$o['status'];
                    $cls = in_array($st, ['synced_to_pos', 'completed'], true) ? 'status-badge--success'
                         : ($st === 'cancelled' ? 'status-badge--danger' : 'status-badge--warning');
                ?>
                <tr>
                    <td data-label="Order #">
                        <div class="mono cell-primary" style="color:var(--primary);"><?= e($o['order_number']) ?></div>
                        <div class="cell-sub"><?= (int)$o['item_count'] ?> item(s) &middot; <?= date('d M Y H:i', strtotime($o['created_at'])) ?></div>
                    </td>
                    <td data-label="Customer">
                        <div class="cell-primary"><?= e($o['customer_name']) ?></div>
                        <div class="cell-sub mono"><?= e($o['customer_phone']) ?> &middot; <?= e($o['branch_name'] ?: 'Main') ?></div>
                    </td>
                    <td data-label="Fulfillment">
                        <span class="sku-chip"><?= ucfirst(e($o['fulfillment_type'])) ?></span>
                        <div class="cell-sub"><?= e($o['payment_policy']) ?></div>
                    </td>
                    <td data-label="Total" class="cell-num mono"><?= format_money($o['total_amount']) ?></td>
                    <td data-label="Status">
                        <span class="status-badge <?= $cls ?>"><?= ucfirst(str_replace('_', ' ', e($st))) ?></span>
                        <?php if ($o['synced_sale_id']): ?>
                        <div class="cell-sub"><a href="<?= BASE_URL ?>/modules/sales/receipt.php?id=<?= (int)$o['synced_sale_id'] ?>">POS Sale #<?= (int)$o['synced_sale_id'] ?></a></div>
                        <?php endif; ?>
                    </td>
                    <td data-label="Actions">
                        <div class="module-actions">
                            <?php if ($st === 'pending_confirmation'): ?>
                            <?= post_action_btn('index.php', ['form_action' => 'set_status', 'order_id' => (int)$o['id'], 'status' => 'confirmed'], 'Confirm', 'btn btn-sm btn-primary') ?>
                            <?php endif; ?>
                            <?php if (in_array($st, ['pending_confirmation', 'confirmed', 'processing'], true) && empty($o['synced_sale_id'])): ?>
                            <?= post_action_btn('index.php', ['form_action' => 'sync_pos', 'order_id' => (int)$o['id'], 'payment_method' => 'Cash'], 'Sync to POS Sale', 'btn btn-sm btn-success', 'Convert this online order to a POS Sale and deduct stock once?') ?>
                            <?= post_action_btn('index.php', ['form_action' => 'set_status', 'order_id' => (int)$o['id'], 'status' => 'cancelled'], 'Cancel', 'btn btn-sm btn-outline-secondary') ?>
                            <?php endif; ?>
                        </div>
                    </td>
                </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <?php endif; ?>
</section>

<section class="card">
    <div class="card-header"><h2 class="card-header__title">Public Catalogue Visibility &amp; Featured Products</h2></div>
    <div class="table-responsive">
        <table class="table table-stack">
            <thead><tr><th>Product</th><th style="text-align:end;">Public Price</th><th>Visibility</th><th>Featured</th></tr></thead>
            <tbody>
                <?php foreach ($catalogueProducts as $cp): ?>
                <tr>
                    <td data-label="Product"><div class="cell-primary"><?= e($cp['name']) ?></div><div class="cell-sub mono"><?= e($cp['sku'] ?: '#' . $cp['id']) ?></div></td>
                    <td data-label="Price" class="cell-num mono"><?= format_money($cp['selling_price']) ?></td>
                    <td data-label="Public">
                        <?= post_action_btn('index.php', ['form_action' => 'toggle_public', 'product_id' => (int)$cp['id']], $cp['is_public'] ? 'Public' : 'Hidden', 'btn btn-sm ' . ($cp['is_public'] ? 'btn-success' : 'btn-outline-secondary')) ?>
                    </td>
                    <td data-label="Featured">
                        <?= post_action_btn('index.php', ['form_action' => 'toggle_featured', 'product_id' => (int)$cp['id']], $cp['is_featured'] ? 'Featured' : 'Standard', 'btn btn-sm ' . ($cp['is_featured'] ? 'btn-primary' : 'btn-outline-secondary')) ?>
                    </td>
                </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</section>

<?php include __DIR__ . '/../../includes/footer.php'; ?>
