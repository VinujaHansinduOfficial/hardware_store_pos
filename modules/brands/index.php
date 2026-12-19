<?php
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/helpers.php';

use App\Core\Auth;
use App\Core\Flash;
use App\Core\TenantScope;

Auth::requirePermission($pdo, 'products.manage');
$tenantId = TenantScope::id($pdo);

if (is_post() && ($_POST['form_action'] ?? '') === 'toggle') {
    $bid = (int)($_POST['id'] ?? 0);
    if (TenantScope::toggleActive($pdo, 'brands', $bid, $tenantId)) {
        Flash::set('success', 'Brand status updated.');
    }
    redirect('index.php');
}

if (is_post()) {
    $name = trim((string)($_POST['name'] ?? ''));
    $mfr  = trim((string)($_POST['manufacturer'] ?? ''));
    if ($name === '') {
        Flash::set('danger', 'Brand name is required.');
    } else {
        try {
            $pdo->prepare("INSERT INTO brands (tenant_id, name, manufacturer, is_active) VALUES (?, ?, ?, 1)")
                ->execute([$tenantId, $name, $mfr ?: null]);
            Flash::set('success', "Brand '{$name}' added.");
        } catch (Throwable $e) {
            Flash::set('danger', 'Brand name already exists.');
        }
    }
    redirect('index.php');
}

$st = $pdo->prepare("
    SELECT b.*, (SELECT COUNT(*) FROM products p WHERE p.brand_id = b.id AND p.tenant_id = ?) AS product_count
    FROM brands b
    WHERE b.tenant_id = ?
    ORDER BY b.name ASC
");
$st->execute([$tenantId, $tenantId]);
$brands = $st->fetchAll();

$pageTitle = page_title('Brands & Manufacturers');
include __DIR__ . '/../../includes/header.php';
include __DIR__ . '/../../includes/navbar.php';
?>

<div class="page-head">
    <div>
        <h1 class="page-head__title">Brands &amp; Manufacturers</h1>
        <p class="page-head__sub">Organize hardware items by brand (Makita, Bosch, Dulux, S-Lon, Tokyo Super, etc.) for faster POS search</p>
    </div>
    <div class="page-head__actions">
        <a href="<?= BASE_URL ?>/modules/products/index.php" class="btn btn-outline-secondary btn-sm">← Back to Products</a>
    </div>
</div>

<div style="display:grid;grid-template-columns:340px minmax(0,1fr);gap:18px;align-items:start;">
    <section class="card">
        <div class="card-header"><h2 class="card-header__title">Add Brand</h2></div>
        <div class="card-body">
            <form method="post">
                <?= csrf_field() ?>
                <div class="mb-3">
                    <label class="form-label" for="brName">Brand Name *</label>
                    <input id="brName" type="text" name="name" class="form-control" required placeholder="e.g. Makita, Bosch, S-Lon">
                </div>
                <div class="mb-3">
                    <label class="form-label" for="brMfr">Manufacturer / Group</label>
                    <input id="brMfr" type="text" name="manufacturer" class="form-control" placeholder="e.g. Makita Corporation">
                </div>
                <button type="submit" class="btn btn-primary" style="width:100%;">Save Brand</button>
            </form>
        </div>
    </section>

    <section class="card">
        <div class="card-header">
            <h2 class="card-header__title">Registered Brands</h2>
            <span class="toolbar-meta"><?= count($brands) ?> brands</span>
        </div>
        <?php if (empty($brands)): ?>
        <div class="empty-state">
            <div class="empty-state__title">No brands added yet</div>
            <div class="empty-state__desc">Add hardware brands on the left to enable brand filtering in POS and catalog.</div>
        </div>
        <?php else: ?>
        <div class="table-responsive">
            <table class="table table-stack">
                <thead><tr><th>Brand</th><th>Manufacturer</th><th style="text-align:center;">Products</th><th>Status</th><th>Action</th></tr></thead>
                <tbody>
                    <?php foreach ($brands as $b): ?>
                    <tr>
                        <td data-label="Brand" class="cell-primary"><?= e($b['name']) ?></td>
                        <td data-label="Manufacturer" style="color:var(--muted);"><?= e($b['manufacturer'] ?: '—') ?></td>
                        <td data-label="Products" style="text-align:center;" class="mono"><?= (int)$b['product_count'] ?></td>
                        <td data-label="Status"><?= active_badge($b['is_active']) ?></td>
                        <td data-label="Action"><?= post_action_btn('index.php', ['form_action' => 'toggle', 'id' => (int)$b['id']], 'Toggle', 'btn btn-sm btn-secondary') ?></td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php endif; ?>
    </section>
</div>

<?php include __DIR__ . '/../../includes/footer.php'; ?>
