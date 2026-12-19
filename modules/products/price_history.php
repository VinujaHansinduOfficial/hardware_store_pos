<?php
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/helpers.php';

use App\Core\Auth;

Auth::requirePermission($pdo, 'products.manage');

$productId = (int)($_GET['id'] ?? 0);

if ($productId > 0) {
    $stmt = $pdo->prepare("
        SELECT h.*, p.name AS product_name, p.sku
        FROM product_price_history h
        JOIN products p ON p.id = h.product_id
        WHERE h.product_id = ?
        ORDER BY h.changed_at DESC
    ");
    $stmt->execute([$productId]);
} else {
    $stmt = $pdo->query("
        SELECT h.*, p.name AS product_name, p.sku
        FROM product_price_history h
        JOIN products p ON p.id = h.product_id
        ORDER BY h.changed_at DESC
        LIMIT 250
    ");
}
$rows = $stmt->fetchAll();

$pageTitle = page_title('Product Price History');
include __DIR__ . '/../../includes/header.php';
include __DIR__ . '/../../includes/navbar.php';
?>

<div class="page-head">
    <div>
        <h1 class="page-head__title">Product Price History</h1>
        <p class="page-head__sub">Audit log of selling price changes across your catalog</p>
    </div>
    <div class="page-head__actions">
        <?php if ($productId > 0): ?>
        <a href="price_history.php" class="btn btn-outline-secondary btn-sm">Show All Products</a>
        <?php endif; ?>
        <a href="index.php" class="btn btn-outline-secondary btn-sm">← Back to Products</a>
    </div>
</div>

<section class="card">
    <?php if (empty($rows)): ?>
    <div class="empty-state">
        <div class="empty-state__title">No price changes recorded yet</div>
        <div class="empty-state__desc">Whenever a product's selling price is updated, the old and new prices are logged here.</div>
    </div>
    <?php else: ?>
    <div class="table-responsive" tabindex="0" role="region" aria-label="Price change history">
        <table class="table table-stack">
            <thead>
                <tr>
                    <th>Date &amp; Time</th>
                    <th>Product</th>
                    <th style="text-align:end;">Old Price</th>
                    <th style="text-align:end;">New Price</th>
                    <th style="text-align:end;">Change</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($rows as $row):
                    $diff = (float)$row['new_price'] - (float)$row['old_price'];
                    $cls  = $diff > 0 ? 'status-badge--danger' : 'status-badge--success';
                ?>
                <tr>
                    <td data-label="Changed At" class="mono" style="color:var(--muted);"><?= date('d M Y, H:i', strtotime($row['changed_at'])) ?></td>
                    <td data-label="Product">
                        <div class="cell-primary"><?= e($row['product_name']) ?></div>
                        <?php if (!empty($row['sku'])): ?><div class="cell-sub mono"><?= e($row['sku']) ?></div><?php endif; ?>
                    </td>
                    <td data-label="Old Price" class="cell-num" style="color:var(--muted);"><?= format_money($row['old_price']) ?></td>
                    <td data-label="New Price" class="cell-num cell-primary"><?= format_money($row['new_price']) ?></td>
                    <td data-label="Change" style="text-align:end;">
                        <span class="status-badge <?= $cls ?>">
                            <?= ($diff >= 0 ? '+' : '') . format_money($diff) ?>
                        </span>
                    </td>
                </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <?php endif; ?>
</section>

<?php include __DIR__ . '/../../includes/footer.php'; ?>
