<?php
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/helpers.php';

use App\Core\Auth;
use App\Core\Flash;
use App\Core\TenantScope;
use App\Core\Upload;
use App\Services\InventoryService;
use App\Services\SubscriptionService;

Auth::requirePermission($pdo, 'products.manage');
$tenantId = TenantScope::id($pdo);

$cSt = $pdo->prepare("SELECT id, name FROM categories WHERE is_active = 1 AND tenant_id = ? ORDER BY name");
$cSt->execute([$tenantId]);
$categories = $cSt->fetchAll();

$scSt = $pdo->prepare("SELECT id, category_id, name FROM subcategories WHERE is_active = 1 AND tenant_id = ? ORDER BY name");
$scSt->execute([$tenantId]);
$subcategories = $scSt->fetchAll();

$brSt = $pdo->prepare("SELECT id, name FROM brands WHERE is_active = 1 AND tenant_id = ? ORDER BY name");
$brSt->execute([$tenantId]);
$brands = $brSt->fetchAll();

$supSt = $pdo->prepare("SELECT id, name FROM suppliers WHERE is_active = 1 AND tenant_id = ? ORDER BY name");
$supSt->execute([$tenantId]);
$suppliers = $supSt->fetchAll();

$units = $pdo->query("SELECT id, name, short_name FROM units WHERE is_active = 1 ORDER BY name")->fetchAll();

$errors = [];

if (is_post()) {
    $name              = trim($_POST['name'] ?? '');
    $sku               = trim($_POST['sku'] ?? '');
    $barcode           = trim($_POST['barcode'] ?? '');
    $category_id       = (int)($_POST['category_id'] ?? 0) ?: null;
    $subcategory_id    = (int)($_POST['subcategory_id'] ?? 0) ?: null;
    $brand_id          = (int)($_POST['brand_id'] ?? 0) ?: null;
    $supplier_id       = (int)($_POST['supplier_id'] ?? 0) ?: null;
    $unit_id           = (int)($_POST['unit_id'] ?? 0) ?: null;
    $cost_price        = (float)($_POST['cost_price'] ?? 0);
    $selling_price     = (float)($_POST['selling_price'] ?? 0);
    $wholesale_price   = max(0.0, (float)($_POST['wholesale_price'] ?? 0));
    $contractor_price  = max(0.0, (float)($_POST['contractor_price'] ?? 0));
    $min_selling_price = max(0.0, (float)($_POST['min_selling_price'] ?? 0));
    $wholesale_min_qty = max(1.0, (float)($_POST['wholesale_min_qty'] ?? 10));
    $stock_qty         = (float)($_POST['stock_qty'] ?? 0);
    $reorder_level     = (float)($_POST['reorder_level'] ?? 5);
    $max_stock_level   = max(0.0, (float)($_POST['max_stock_level'] ?? 0));
    $dimensions        = trim($_POST['dimensions'] ?? '');
    $specifications    = trim($_POST['specifications'] ?? '');
    $description       = trim($_POST['description'] ?? '');

    if ($name === '') $errors[] = 'Product name is required.';
    if ($selling_price <= 0) $errors[] = 'Selling price must be greater than 0.';
    if ($min_selling_price > $selling_price) $errors[] = 'Minimum selling price cannot exceed retail selling price.';

    if ($sku !== '') {
        $chk = $pdo->prepare("SELECT id FROM products WHERE sku = ? AND tenant_id = ?");
        $chk->execute([$sku, $tenantId]);
        if ($chk->fetch()) $errors[] = 'SKU "' . $sku . '" is already in use.';
    }
    if ($barcode !== '') {
        $chk = $pdo->prepare("SELECT id FROM products WHERE barcode = ? AND tenant_id = ?");
        $chk->execute([$barcode, $tenantId]);
        if ($chk->fetch()) $errors[] = 'Barcode "' . $barcode . '" is already assigned to another product.';
    }

    if (empty($errors)) {
        try {
            SubscriptionService::assertWithinQuota($pdo, $tenantId, 'products');
        } catch (RuntimeException $e) {
            $errors[] = $e->getMessage();
        }
    }

    $imagePath = null;
    if (empty($errors)) {
        try {
            $imagePath = Upload::saveProductImage($_FILES['product_image'] ?? null);
        } catch (RuntimeException $e) {
            $errors[] = $e->getMessage();
        }
    }

    if (empty($errors)) {
        $pdo->beginTransaction();
        try {
            $stmt = $pdo->prepare("
                INSERT INTO products
                    (tenant_id, name, sku, barcode, category_id, subcategory_id, brand_id, supplier_id, unit_id,
                     cost_price, selling_price, wholesale_price, contractor_price, min_selling_price, wholesale_min_qty,
                     stock_qty, reorder_level, max_stock_level, dimensions, specifications, image_path, description, is_active)
                VALUES
                    (:tenant_id, :name, :sku, :barcode, :category_id, :subcategory_id, :brand_id, :supplier_id, :unit_id,
                     :cost_price, :selling_price, :wholesale_price, :contractor_price, :min_selling_price, :wholesale_min_qty,
                     0, :reorder_level, :max_stock_level, :dimensions, :specifications, :image_path, :description, 1)
            ");
            $stmt->execute([
                ':tenant_id'         => $tenantId,
                ':name'              => $name,
                ':sku'               => $sku ?: null,
                ':barcode'           => $barcode ?: null,
                ':category_id'       => $category_id,
                ':subcategory_id'    => $subcategory_id,
                ':brand_id'          => $brand_id,
                ':supplier_id'       => $supplier_id,
                ':unit_id'           => $unit_id,
                ':cost_price'        => $cost_price,
                ':selling_price'     => $selling_price,
                ':wholesale_price'   => $wholesale_price,
                ':contractor_price'  => $contractor_price,
                ':min_selling_price' => $min_selling_price,
                ':wholesale_min_qty' => $wholesale_min_qty,
                ':reorder_level'     => max(0, $reorder_level),
                ':max_stock_level'   => $max_stock_level,
                ':dimensions'        => $dimensions ?: null,
                ':specifications'    => $specifications ?: null,
                ':image_path'        => $imagePath,
                ':description'       => $description ?: null,
            ]);
            $newId = (int)$pdo->lastInsertId();

            if ($stock_qty > 0) {
                InventoryService::recordMovement(
                    $pdo,
                    $newId,
                    'stock_in',
                    $stock_qty,
                    'opening',
                    $newId,
                    'Opening stock on product creation',
                    Auth::id(),
                    null,
                    null,
                    $tenantId
                );
            }

            $pdo->commit();
            Flash::set('success', "Product '{$name}' created. You can configure extra selling unit conversions on the Edit screen.");
            redirect('edit.php?id=' . $newId);
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            \App\Core\ErrorHandler::log('PRODUCT_ADD_ERR', $e->getMessage());
            $errors[] = 'Unable to save product. Please verify fields and try again.';
        }
    }
}

$pageTitle = page_title('Add Product');
include __DIR__ . '/../../includes/header.php';
include __DIR__ . '/../../includes/navbar.php';
?>

<div class="page-head">
    <div>
        <h1 class="page-head__title">Add Product</h1>
        <p class="page-head__sub">Register a hardware item with SKU, barcode, base unit, and opening stock</p>
    </div>
    <div class="page-head__actions">
        <a href="index.php" class="btn btn-outline-secondary btn-sm">← Back to Products</a>
    </div>
</div>

<?php if (!empty($errors)): ?>
<div class="alert alert-danger" role="alert">
    <div><?php foreach ($errors as $err): ?><div><?= e($err) ?></div><?php endforeach; ?></div>
</div>
<?php endif; ?>

<div class="card form-card">
    <div class="card-body">
        <form method="post" enctype="multipart/form-data" class="form-grid">
            <div class="span-2">
                <label class="form-label" for="prodName">Product Name <span style="color:var(--danger)">*</span></label>
                <input id="prodName" type="text" name="name" class="form-control"
                       value="<?= e(old('name')) ?>" required autofocus placeholder="e.g. PVC Pipe 1/2 inch (4m)">
            </div>

            <div>
                <label class="form-label" for="prodSku">SKU</label>
                <input id="prodSku" type="text" name="sku" class="form-control mono"
                       value="<?= e(old('sku')) ?>" placeholder="e.g. PVC-050">
            </div>

            <div>
                <label class="form-label" for="prodBarcode">Barcode (EAN-13 / Code128)</label>
                <div style="display:flex;gap:6px;">
                    <input id="prodBarcode" type="text" name="barcode" class="form-control mono"
                           value="<?= e(old('barcode')) ?>" placeholder="Scan or generate">
                    <button type="button" class="btn btn-secondary btn-sm" onclick="generateBarcode()">Generate</button>
                </div>
            </div>

            <div>
                <label class="form-label" for="categorySelect">Category</label>
                <select name="category_id" class="form-select" id="categorySelect" onchange="filterSubcategories()">
                    <option value="">— None —</option>
                    <?php foreach ($categories as $cat): ?>
                    <option value="<?= (int)$cat['id'] ?>" <?= (old('category_id') == $cat['id']) ? 'selected' : '' ?>>
                        <?= e($cat['name']) ?>
                    </option>
                    <?php endforeach; ?>
                </select>
            </div>

            <div>
                <label class="form-label" for="subcategorySelect">Subcategory</label>
                <select name="subcategory_id" class="form-select" id="subcategorySelect">
                    <option value="">— None —</option>
                    <?php foreach ($subcategories as $sub): ?>
                    <option value="<?= (int)$sub['id'] ?>"
                            data-cat="<?= (int)$sub['category_id'] ?>"
                            <?= (old('subcategory_id') == $sub['id']) ? 'selected' : '' ?>>
                        <?= e($sub['name']) ?>
                    </option>
                    <?php endforeach; ?>
                </select>
            </div>

            <div>
                <label class="form-label" for="prodBrand">Brand / Manufacturer</label>
                <select id="prodBrand" name="brand_id" class="form-select">
                    <option value="">— None —</option>
                    <?php foreach ($brands as $br): ?>
                    <option value="<?= (int)$br['id'] ?>" <?= (old('brand_id') == $br['id']) ? 'selected' : '' ?>><?= e($br['name']) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>

            <div>
                <label class="form-label" for="prodSupplier">Primary Supplier</label>
                <select id="prodSupplier" name="supplier_id" class="form-select">
                    <option value="">— None —</option>
                    <?php foreach ($suppliers as $sup): ?>
                    <option value="<?= (int)$sup['id'] ?>" <?= (old('supplier_id') == $sup['id']) ? 'selected' : '' ?>>
                        <?= e($sup['name']) ?>
                    </option>
                    <?php endforeach; ?>
                </select>
            </div>

            <div>
                <label class="form-label" for="prodUnit">Base Measurement Unit</label>
                <select id="prodUnit" name="unit_id" class="form-select">
                    <?php foreach ($units as $u): ?>
                    <option value="<?= (int)$u['id'] ?>"
                            <?= (old('unit_id') ? old('unit_id') == $u['id'] : $u['short_name'] === 'pcs') ? 'selected' : '' ?>>
                        <?= e($u['name']) ?> (<?= e($u['short_name']) ?>)
                    </option>
                    <?php endforeach; ?>
                </select>
                <small class="form-hint">Stock is tracked in this base unit. Add pack/box conversions after saving.</small>
            </div>

            <div>
                <label class="form-label" for="prodCost">Cost Price (<?= CURRENCY ?>)</label>
                <input id="prodCost" type="number" name="cost_price" class="form-control mono"
                       value="<?= e(old('cost_price', '0.00')) ?>" min="0" step="0.01">
            </div>

            <div>
                <label class="form-label" for="prodSell">Retail Price (<?= CURRENCY ?>) <span style="color:var(--danger)">*</span></label>
                <input id="prodSell" type="number" name="selling_price" class="form-control mono"
                       value="<?= e(old('selling_price', '0.00')) ?>" min="0.01" step="0.01" required>
            </div>

            <div>
                <label class="form-label" for="prodWholesale">Wholesale Price (<?= CURRENCY ?>)</label>
                <input id="prodWholesale" type="number" name="wholesale_price" class="form-control mono"
                       value="<?= e(old('wholesale_price', '0.00')) ?>" min="0" step="0.01">
                <small class="form-hint">Applied in Wholesale mode or when qty meets min qty.</small>
            </div>

            <div>
                <label class="form-label" for="prodWMin">Wholesale Min Qty</label>
                <input id="prodWMin" type="number" name="wholesale_min_qty" class="form-control mono"
                       value="<?= e(old('wholesale_min_qty', '10')) ?>" min="1" step="1">
            </div>

            <div>
                <label class="form-label" for="prodContractor">Contractor Price (<?= CURRENCY ?>)</label>
                <input id="prodContractor" type="number" name="contractor_price" class="form-control mono"
                       value="<?= e(old('contractor_price', '0.00')) ?>" min="0" step="0.01">
                <small class="form-hint">Dedicated trade price for registered contractors.</small>
            </div>

            <div>
                <label class="form-label" for="prodMinPrice">Minimum Selling Price (<?= CURRENCY ?>)</label>
                <input id="prodMinPrice" type="number" name="min_selling_price" class="form-control mono"
                       value="<?= e(old('min_selling_price', '0.00')) ?>" min="0" step="0.01">
                <small class="form-hint">Cashiers cannot sell below this floor without Manager PIN.</small>
            </div>

            <div>
                <label class="form-label" for="prodStock">Opening Stock Qty</label>
                <input id="prodStock" type="number" name="stock_qty" class="form-control mono"
                       value="<?= e(old('stock_qty', '0')) ?>" min="0" step="0.01">
            </div>

            <div>
                <label class="form-label" for="prodReorder">Low-Stock Alert Threshold</label>
                <input id="prodReorder" type="number" name="reorder_level" class="form-control mono"
                       value="<?= e(old('reorder_level', '5')) ?>" min="0" step="0.01">
            </div>

            <div>
                <label class="form-label" for="prodMaxStock">Maximum Stock Level</label>
                <input id="prodMaxStock" type="number" name="max_stock_level" class="form-control mono"
                       value="<?= e(old('max_stock_level', '0')) ?>" min="0" step="0.01">
            </div>

            <div>
                <label class="form-label" for="prodDims">Dimensions / Size</label>
                <input id="prodDims" type="text" name="dimensions" class="form-control"
                       value="<?= e(old('dimensions')) ?>" placeholder="e.g. 2 inch x 6m, 50 kg bag">
            </div>

            <div>
                <label class="form-label" for="prodImg">Product Image (JPG/PNG/WebP, max 2 MB)</label>
                <input id="prodImg" type="file" name="product_image" class="form-control" accept="image/jpeg,image/png,image/webp">
            </div>

            <div>
                <label class="form-label" for="prodSpecs">Technical Specifications</label>
                <input id="prodSpecs" type="text" name="specifications" class="form-control"
                       value="<?= e(old('specifications')) ?>" placeholder="e.g. SLS 147, Grade 500B, 220V 750W">
            </div>

            <div class="span-2">
                <label class="form-label" for="prodDesc">Description</label>
                <textarea id="prodDesc" name="description" rows="2" class="form-control" placeholder="Notes, shelf bin, handling instructions…"><?= e(old('description')) ?></textarea>
            </div>

            <div class="span-2 form-actions">
                <button type="submit" class="btn btn-primary">Save Product</button>
                <a href="index.php" class="btn btn-secondary">Cancel</a>
            </div>
        </form>
    </div>
</div>

<script>
function generateBarcode() {
    // Generate valid EAN-13 (200 internal prefix + 9 random digits + check digit)
    let base = '200';
    for (let i = 0; i < 9; i++) base += Math.floor(Math.random() * 10);
    let sum = 0;
    for (let i = 0; i < 12; i++) sum += parseInt(base[i], 10) * (i % 2 === 0 ? 1 : 3);
    const check = (10 - (sum % 10)) % 10;
    document.getElementById('prodBarcode').value = base + check;
}

function filterSubcategories() {
    const catId = document.getElementById('categorySelect').value;
    const opts  = document.querySelectorAll('#subcategorySelect option');
    opts.forEach(opt => {
        if (!opt.value) return;
        opt.hidden = Boolean(catId && opt.dataset.cat !== catId);
    });
    const sel = document.getElementById('subcategorySelect');
    if (sel.selectedOptions[0] && sel.selectedOptions[0].hidden) sel.value = '';
}
filterSubcategories();
</script>

<?php include __DIR__ . '/../../includes/footer.php'; ?>
