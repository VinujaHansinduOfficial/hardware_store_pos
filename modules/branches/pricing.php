<?php
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/helpers.php';

use App\Core\Auth;
use App\Core\Flash;
use App\Core\TenantScope;
use App\Services\BranchPricingService;

Auth::requirePermission($pdo, 'branches.manage');
$tenantId = TenantScope::id($pdo);

$bSt = $pdo->prepare("SELECT id, name, code FROM branches WHERE tenant_id = ? AND is_active = 1 ORDER BY is_default DESC, name ASC");
$bSt->execute([$tenantId]);
$branches = $bSt->fetchAll();

$branchId = (int)($_GET['branch_id'] ?? $_POST['branch_id'] ?? ($branches[0]['id'] ?? 0));

if (is_post()) {
    try {
        $pid = (int)($_POST['product_id'] ?? 0);
        $sp = trim((string)($_POST['selling_price'] ?? '')) !== '' ? (float)$_POST['selling_price'] : null;
        $wp = trim((string)($_POST['wholesale_price'] ?? '')) !== '' ? (float)$_POST['wholesale_price'] : null;
        $avail = !empty($_POST['is_available']);
        BranchPricingService::setBranchPrice($pdo, $branchId, $pid, $sp, $wp, $avail, $tenantId, Auth::id());
        Flash::set('success', 'Branch pricing & availability updated.');
    } catch (Throwable $e) {
        Flash::set('danger', $e->getMessage());
    }
    redirect('pricing.php?branch_id=' . $branchId);
}

$pSt = $pdo->prepare("
    SELECT p.id, p.name, p.sku, p.selling_price AS base_selling, p.wholesale_price AS base_wholesale,
           bpp.selling_price AS branch_selling, bpp.wholesale_price AS branch_wholesale,
           COALESCE(bpp.is_available, 1) AS is_available
    FROM products p
    LEFT JOIN branch_product_prices bpp ON bpp.product_id = p.id AND bpp.branch_id = ? AND bpp.tenant_id = p.tenant_id
    WHERE p.tenant_id = ? AND p.is_active = 1
    ORDER BY (bpp.id IS NOT NULL) DESC, p.name ASC
    LIMIT 200
");
$pSt->execute([$branchId, $tenantId]);
$products = $pSt->fetchAll();

$pageTitle = page_title('Branch-Specific Pricing & Availability');
include __DIR__ . '/../../includes/header.php';
include __DIR__ . '/../../includes/navbar.php';
?>

<div class="page-head">
    <div>
        <h1 class="page-head__title">Branch-Specific Pricing &amp; Availability</h1>
        <p class="page-head__sub">Override retail/wholesale prices or hide unavailable SKUs per branch location</p>
    </div>
    <div class="page-head__actions">
        <a href="index.php" class="btn btn-outline-secondary btn-sm">&larr; Branches</a>
    </div>
</div>

<section class="card" style="margin-block-end:18px;">
    <div class="card-body" style="display:flex;gap:12px;align-items:center;flex-wrap:wrap;">
        <form method="get" style="display:flex;gap:8px;align-items:center;">
            <label for="selBr" class="form-label" style="margin:0;">Select Branch:</label>
            <select id="selBr" name="branch_id" class="form-select" style="width:auto;" onchange="this.form.submit()">
                <?php foreach ($branches as $b): ?>
                <option value="<?= (int)$b['id'] ?>" <?= (int)$b['id'] === $branchId ? 'selected' : '' ?>><?= e($b['name']) ?> (<?= e($b['code']) ?>)</option>
                <?php endforeach; ?>
            </select>
        </form>
        <span class="toolbar-meta">Leave price blank to inherit company base price.</span>
    </div>
</section>

<section class="card">
    <div class="card-header"><h2 class="card-header__title">Product Catalog Overrides</h2></div>
    <div class="table-responsive">
        <table class="table table-stack">
            <thead>
                <tr>
                    <th>Product</th>
                    <th style="text-align:end;">Base Retail / Wholesale</th>
                    <th>Branch Override (Retail / Wholesale / Availability)</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($products as $p): ?>
                <tr>
                    <td data-label="Product">
                        <div class="cell-primary"><?= e($p['name']) ?></div>
                        <div class="cell-sub mono"><?= e($p['sku'] ?: '#' . $p['id']) ?></div>
                    </td>
                    <td data-label="Base" class="cell-num mono">
                        <?= format_money($p['base_selling']) ?> / <?= format_money($p['base_wholesale']) ?>
                    </td>
                    <td data-label="Override">
                        <form method="post" style="display:flex;gap:8px;align-items:center;flex-wrap:wrap;">
                            <?= csrf_field() ?>
                            <input type="hidden" name="branch_id" value="<?= $branchId ?>">
                            <input type="hidden" name="product_id" value="<?= (int)$p['id'] ?>">
                            <input type="number" name="selling_price" step="0.01" min="0.01" class="form-control mono" style="width:110px;height:32px;" placeholder="Retail" value="<?= $p['branch_selling'] !== null ? e($p['branch_selling']) : '' ?>">
                            <input type="number" name="wholesale_price" step="0.01" min="0.01" class="form-control mono" style="width:110px;height:32px;" placeholder="Wholesale" value="<?= $p['branch_wholesale'] !== null ? e($p['branch_wholesale']) : '' ?>">
                            <label style="display:flex;align-items:center;gap:5px;font-size:0.84rem;cursor:pointer;">
                                <input type="checkbox" name="is_available" value="1" <?= (int)$p['is_available'] === 1 ? 'checked' : '' ?>> Available
                            </label>
                            <button type="submit" class="btn btn-sm btn-primary">Save</button>
                        </form>
                    </td>
                </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</section>

<?php include __DIR__ . '/../../includes/footer.php'; ?>
