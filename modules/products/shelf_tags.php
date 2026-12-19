<?php
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/helpers.php';

use App\Core\Auth;
use App\Core\TenantScope;

Auth::requirePermission($pdo, 'products.manage');
$tenantId = TenantScope::id($pdo);

$catId    = (int)($_GET['category_id'] ?? 0);
$branchId = (int)($_GET['branch_id'] ?? Auth::activeBranchId($pdo));
$size     = in_array($_GET['size'] ?? '', ['50x30', '70x40', 'a4grid'], true) ? (string)$_GET['size'] : '70x40';
$copies   = max(1, min(10, (int)($_GET['copies'] ?? 1)));

$cats = $pdo->prepare("SELECT id, name FROM categories WHERE tenant_id = ? AND is_active = 1 ORDER BY name ASC");
$cats->execute([$tenantId]);
$categories = $cats->fetchAll();

$brs = $pdo->prepare("SELECT id, name FROM branches WHERE tenant_id = ? AND is_active = 1 ORDER BY is_default DESC, name ASC");
$brs->execute([$tenantId]);
$branches = $brs->fetchAll();

$where = "p.tenant_id = ? AND p.is_active = 1";
$params = [$branchId, $tenantId];
if ($catId > 0) {
    $where .= " AND p.category_id = ?";
    $params[] = $catId;
}

$pSt = $pdo->prepare("
    SELECT p.id, p.name, p.sku, p.barcode,
           COALESCE(bpp.selling_price, p.selling_price) AS label_price,
           b.name AS brand_name, COALESCE(u.short_name, 'pcs') AS unit_short
    FROM products p
    LEFT JOIN branch_product_prices bpp ON bpp.product_id = p.id AND bpp.branch_id = ? AND bpp.tenant_id = p.tenant_id
    LEFT JOIN brands b ON b.id = p.brand_id
    LEFT JOIN units u ON u.id = p.unit_id
    WHERE {$where}
    ORDER BY p.name ASC
    LIMIT 60
");
$pSt->execute($params);
$products = $pSt->fetchAll();

$pageTitle = page_title('Shelf-Tag & Bulk Barcode Designer');
include __DIR__ . '/../../includes/header.php';
include __DIR__ . '/../../includes/navbar.php';
?>
<script src="https://cdn.jsdelivr.net/npm/jsbarcode@3.11.6/dist/JsBarcode.all.min.js"></script>
<style>
.tag-grid { display: grid; gap: 10px; }
.tag-grid--50x30 { grid-template-columns: repeat(auto-fill, minmax(190px, 1fr)); }
.tag-grid--70x40 { grid-template-columns: repeat(auto-fill, minmax(255px, 1fr)); }
.tag-grid--a4grid { grid-template-columns: repeat(3, 1fr); }
.shelf-tag {
    background: #fff; color: #111; border: 1.5px solid #222; border-radius: 6px;
    padding: 8px 10px; break-inside: avoid; display: flex; flex-direction: column; justify-content: space-between;
}
.shelf-tag__head { display: flex; justify-content: space-between; align-items: baseline; gap: 6px; border-bottom: 1px dashed #ccc; padding-bottom: 4px; }
.shelf-tag__name { font-weight: 700; font-size: 0.86rem; line-height: 1.2; }
.shelf-tag__price { font-family: var(--font-mono); font-size: 1.2rem; font-weight: 800; color: #000; margin: 6px 0 2px; }
.shelf-tag__unit { font-size: 0.72rem; font-weight: 500; color: #555; }
.shelf-tag__bc { width: 100%; max-height: 44px; }
@media print {
    .site-header, .page-head, .no-print { display: none !important; }
    .app-main, .app-container { padding: 0 !important; margin: 0 !important; max-width: 100% !important; }
    body { background: #fff !important; }
    .shelf-tag { border: 1px solid #000; }
}
</style>

<div class="page-head no-print">
    <div>
        <h1 class="page-head__title">Shelf-Tag &amp; Bulk Barcode Label Designer</h1>
        <p class="page-head__sub">Generate branch-priced hardware aisle shelf tags and scannable Code-128 barcode sheets</p>
    </div>
    <div class="page-head__actions">
        <button type="button" class="btn btn-primary btn-sm" onclick="window.print()">Print Shelf Tags</button>
        <a href="index.php" class="btn btn-outline-secondary btn-sm">&larr; Products</a>
    </div>
</div>

<section class="card no-print" style="margin-block-end:18px;">
    <div class="card-body">
        <form method="get" style="display:flex;gap:10px;flex-wrap:wrap;align-items:end;">
            <div>
                <label class="form-label">Branch Pricing</label>
                <select name="branch_id" class="form-select">
                    <?php foreach ($branches as $br): ?>
                    <option value="<?= (int)$br['id'] ?>" <?= (int)$br['id'] === $branchId ? 'selected' : '' ?>><?= e($br['name']) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div>
                <label class="form-label">Category</label>
                <select name="category_id" class="form-select">
                    <option value="0">All Categories</option>
                    <?php foreach ($categories as $c): ?>
                    <option value="<?= (int)$c['id'] ?>" <?= (int)$c['id'] === $catId ? 'selected' : '' ?>><?= e($c['name']) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div>
                <label class="form-label">Tag Size / Layout</label>
                <select name="size" class="form-select">
                    <option value="50x30" <?= $size === '50x30' ? 'selected' : '' ?>>Compact 50 &times; 30 mm</option>
                    <option value="70x40" <?= $size === '70x40' ? 'selected' : '' ?>>Standard Aisle 70 &times; 40 mm</option>
                    <option value="a4grid" <?= $size === 'a4grid' ? 'selected' : '' ?>>A4 Sheet (3 Columns)</option>
                </select>
            </div>
            <div>
                <label class="form-label">Copies / SKU</label>
                <input type="number" name="copies" min="1" max="10" value="<?= $copies ?>" class="form-control mono" style="width:82px;">
            </div>
            <button type="submit" class="btn btn-dark">Apply Layout</button>
        </form>
    </div>
</section>

<section class="tag-grid tag-grid--<?= e($size) ?>">
    <?php foreach ($products as $p):
        $codeVal = $p['barcode'] ?: ($p['sku'] ?: ('SKU' . $p['id']));
        for ($c = 0; $c < $copies; $c++):
    ?>
    <div class="shelf-tag">
        <div class="shelf-tag__head">
            <span class="shelf-tag__name"><?= e($p['name']) ?></span>
            <?php if ($p['brand_name']): ?><span style="font-size:0.68rem;color:#555;"><?= e($p['brand_name']) ?></span><?php endif; ?>
        </div>
        <div class="shelf-tag__price">
            <?= format_money($p['label_price']) ?>
            <span class="shelf-tag__unit">/ <?= e($p['unit_short']) ?></span>
        </div>
        <svg class="shelf-tag__bc js-barcode" data-code="<?= e($codeVal) ?>"></svg>
    </div>
    <?php endfor; endforeach; ?>
</section>

<script>
if (typeof JsBarcode !== 'undefined') {
    document.querySelectorAll('.js-barcode').forEach(el => {
        try {
            JsBarcode(el, el.getAttribute('data-code') || '0000', {
                format: 'CODE128',
                height: 30,
                width: 1.4,
                fontSize: 11,
                margin: 2,
                displayValue: true
            });
        } catch (_) {}
    });
}
</script>

<?php include __DIR__ . '/../../includes/footer.php'; ?>
