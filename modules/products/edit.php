<?php
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/helpers.php';

use App\Core\Auth;
use App\Core\Flash;
use App\Core\TenantScope;
use App\Core\Upload;
use App\Services\AuditService;

Auth::requirePermission($pdo, 'products.manage');
$tenantId = TenantScope::id($pdo);

$id = (int)($_GET['id'] ?? 0);
$row = TenantScope::find($pdo, 'products', $id, $tenantId);

if (!$row) {
    http_response_code(404);
    exit('Product not found.');
}

$cStmt = $pdo->prepare("SELECT id, name FROM categories WHERE is_active = 1 AND tenant_id = ? ORDER BY name");
$cStmt->execute([$tenantId]);
$categories = $cStmt->fetchAll();

$scStmt = $pdo->prepare("SELECT id, category_id, name FROM subcategories WHERE is_active = 1 AND tenant_id = ? ORDER BY name");
$scStmt->execute([$tenantId]);
$subcategories = $scStmt->fetchAll();

$brStmt = $pdo->prepare("SELECT id, name FROM brands WHERE is_active = 1 AND tenant_id = ? ORDER BY name");
$brStmt->execute([$tenantId]);
$brands = $brStmt->fetchAll();

$sStmt = $pdo->prepare("SELECT id, name FROM suppliers WHERE is_active = 1 AND tenant_id = ? ORDER BY name");
$sStmt->execute([$tenantId]);
$suppliers = $sStmt->fetchAll();

$units = $pdo->query("SELECT id, name, short_name FROM units WHERE is_active = 1 ORDER BY name")->fetchAll();

$errors = [];

if (is_post()) {
    $fa = $_POST['form_action'] ?? '';
    if ($fa === 'del_unit') {
        $pdo->prepare("DELETE FROM product_units WHERE id = ? AND product_id = ?")->execute([(int)($_POST['item_id'] ?? 0), $id]);
        Flash::set('success', 'Unit conversion removed.');
        redirect('edit.php?id=' . $id);
    }
    if ($fa === 'del_bulk') {
        $pdo->prepare("DELETE FROM product_bulk_prices WHERE id = ? AND product_id = ?")->execute([(int)($_POST['item_id'] ?? 0), $id]);
        Flash::set('success', 'Bulk pricing tier removed.');
        redirect('edit.php?id=' . $id);
    }
    if ($fa === 'del_variant') {
        $pdo->prepare("DELETE FROM product_variants WHERE id = ? AND product_id = ?")->execute([(int)($_POST['item_id'] ?? 0), $id]);
        Flash::set('success', 'Product variant removed.');
        redirect('edit.php?id=' . $id);
    }
    // Form 2: Add/Update Unit Conversion
    if (($_POST['form_action'] ?? '') === 'add_unit') {
        $convUnitId = (int)($_POST['conv_unit_id'] ?? 0);
        $factor     = (float)($_POST['conversion_factor'] ?? 0);
        $uPrice     = (float)($_POST['unit_selling_price'] ?? 0);
        $uBarcode   = trim($_POST['unit_barcode'] ?? '') ?: null;

        if ($convUnitId <= 0 || $factor <= 0 || $uPrice <= 0) {
            Flash::set('danger', 'Please select a unit and enter positive conversion factor & selling price.');
        } elseif ($convUnitId === (int)($row['unit_id'] ?? 0)) {
            Flash::set('warning', 'That is already the base unit for this product.');
        } else {
            $pdo->prepare("
                INSERT INTO product_units (product_id, unit_id, conversion_factor, selling_price, barcode)
                VALUES (?, ?, ?, ?, ?)
                ON DUPLICATE KEY UPDATE
                    conversion_factor = VALUES(conversion_factor),
                    selling_price = VALUES(selling_price),
                    barcode = VALUES(barcode)
            ")->execute([$id, $convUnitId, $factor, $uPrice, $uBarcode]);
            Flash::set('success', 'Unit conversion saved.');
        }
        redirect('edit.php?id=' . $id);
    }

    // Form 3: Add/Update Bulk Pricing Tier
    if (($_POST['form_action'] ?? '') === 'add_bulk') {
        $minQty  = (float)($_POST['bulk_min_qty'] ?? 0);
        $uPrice  = ($_POST['bulk_unit_price'] ?? '') !== '' ? (float)$_POST['bulk_unit_price'] : null;
        $discPct = ($_POST['bulk_discount_pct'] ?? '') !== '' ? (float)$_POST['bulk_discount_pct'] : null;
        $label   = trim($_POST['bulk_label'] ?? '') ?: null;

        if ($minQty <= 0 || ($uPrice === null && $discPct === null)) {
            Flash::set('danger', 'Enter minimum quantity and either a fixed unit price or discount %.');
        } else {
            $pdo->prepare("
                INSERT INTO product_bulk_prices (product_id, min_qty, unit_price, discount_percent, label)
                VALUES (?, ?, ?, ?, ?)
                ON DUPLICATE KEY UPDATE unit_price = VALUES(unit_price), discount_percent = VALUES(discount_percent), label = VALUES(label)
            ")->execute([$id, $minQty, $uPrice, $discPct, $label]);
            Flash::set('success', 'Bulk pricing tier saved.');
        }
        redirect('edit.php?id=' . $id);
    }

    // Form 4: Add Product Variant (Size / Color / Grade)
    if (($_POST['form_action'] ?? '') === 'add_variant') {
        $vName  = trim($_POST['variant_name'] ?? '');
        $vSku   = trim($_POST['variant_sku'] ?? '') ?: null;
        $vBc    = trim($_POST['variant_barcode'] ?? '') ?: null;
        $vCost  = max(0.0, (float)($_POST['variant_cost'] ?? 0));
        $vPrice = (float)($_POST['variant_price'] ?? 0);
        $vWhol  = max(0.0, (float)($_POST['variant_wholesale'] ?? 0));
        $vStock = max(0.0, (float)($_POST['variant_stock'] ?? 0));

        if ($vName === '' || $vPrice <= 0) {
            Flash::set('danger', 'Variant name and retail selling price are required.');
        } else {
            try {
                $pdo->prepare("
                    INSERT INTO product_variants (product_id, variant_name, sku, barcode, cost_price, selling_price, wholesale_price, stock_qty, is_active)
                    VALUES (?, ?, ?, ?, ?, ?, ?, ?, 1)
                ")->execute([$id, $vName, $vSku, $vBc, $vCost, $vPrice, $vWhol, $vStock]);
                Flash::set('success', "Variant '{$vName}' added.");
            } catch (Throwable $e) {
                Flash::set('danger', 'Could not add variant (SKU or barcode may already exist).');
            }
        }
        redirect('edit.php?id=' . $id);
    }

    // Form 1: Update Product Core Fields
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
        $chk = $pdo->prepare("SELECT id FROM products WHERE sku = ? AND tenant_id = ? AND id != ?");
        $chk->execute([$sku, $tenantId, $id]);
        if ($chk->fetch()) $errors[] = 'SKU "' . $sku . '" is already in use.';
    }
    if ($barcode !== '') {
        $chk = $pdo->prepare("SELECT id FROM products WHERE barcode = ? AND tenant_id = ? AND id != ?");
        $chk->execute([$barcode, $tenantId, $id]);
        if ($chk->fetch()) $errors[] = 'Barcode "' . $barcode . '" is already in use.';
    }

    $imagePath = $row['image_path'] ?? null;
    if (empty($errors)) {
        try {
            $newImg = Upload::saveProductImage($_FILES['product_image'] ?? null);
            if ($newImg !== null) $imagePath = $newImg;
        } catch (RuntimeException $e) {
            $errors[] = $e->getMessage();
        }
    }

    if (empty($errors)) {
        if ((float)$row['selling_price'] !== $selling_price || (float)($row['wholesale_price'] ?? 0) !== $wholesale_price) {
            if ((float)$row['selling_price'] !== $selling_price) {
                $pdo->prepare("INSERT INTO product_price_history (product_id, old_price, new_price) VALUES (?, ?, ?)")
                    ->execute([$id, $row['selling_price'], $selling_price]);
            }
            AuditService::log($pdo, 'product.price_change', 'product', $id, [
                'old_retail'    => (float)$row['selling_price'],
                'new_retail'    => $selling_price,
                'old_wholesale' => (float)($row['wholesale_price'] ?? 0),
                'new_wholesale' => $wholesale_price,
            ]);
        }

        $pdo->prepare("
            UPDATE products
            SET name=:name, sku=:sku, barcode=:barcode, category_id=:category_id,
                subcategory_id=:subcategory_id, brand_id=:brand_id, supplier_id=:supplier_id, unit_id=:unit_id,
                cost_price=:cost_price, selling_price=:selling_price, wholesale_price=:wholesale_price,
                contractor_price=:contractor_price, min_selling_price=:min_selling_price,
                wholesale_min_qty=:wholesale_min_qty, stock_qty=:stock_qty,
                reorder_level=:reorder_level, max_stock_level=:max_stock_level,
                dimensions=:dimensions, specifications=:specifications, image_path=:image_path,
                description=:description
            WHERE id=:id AND tenant_id=:tenant_id
        ")->execute([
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
            ':stock_qty'         => $stock_qty,
            ':reorder_level'     => max(0, $reorder_level),
            ':max_stock_level'   => $max_stock_level,
            ':dimensions'        => $dimensions ?: null,
            ':specifications'    => $specifications ?: null,
            ':image_path'        => $imagePath,
            ':description'       => $description ?: null,
            ':id'                => $id,
            ':tenant_id'         => $tenantId,
        ]);
        Flash::set('success', 'Product updated successfully.');
        redirect('index.php');
    }
    $row = array_merge($row, $_POST);
}

$conversions = $pdo->prepare("
    SELECT pu.*, u.name AS unit_name, u.short_name
    FROM product_units pu
    JOIN units u ON u.id = pu.unit_id
    WHERE pu.product_id = ?
    ORDER BY pu.conversion_factor ASC
");
$conversions->execute([$id]);
$conversions = $conversions->fetchAll();

$bulkStmt = $pdo->prepare("SELECT * FROM product_bulk_prices WHERE product_id = ? ORDER BY min_qty ASC");
$bulkStmt->execute([$id]);
$bulkTiers = $bulkStmt->fetchAll();

$varStmt = $pdo->prepare("SELECT * FROM product_variants WHERE product_id = ? ORDER BY variant_name ASC");
$varStmt->execute([$id]);
$variants = $varStmt->fetchAll();

$baseUnitShort = 'pcs';
foreach ($units as $u) {
    if ((int)$u['id'] === (int)($row['unit_id'] ?? 0)) {
        $baseUnitShort = $u['short_name'];
        break;
    }
}

$pageTitle = page_title('Edit Product');
include __DIR__ . '/../../includes/header.php';
include __DIR__ . '/../../includes/navbar.php';
?>

<div class="page-head">
    <div>
        <h1 class="page-head__title">Edit Product <span class="sku-chip">#<?= $id ?></span></h1>
        <p class="page-head__sub">Update pricing, barcode, base unit, and pack conversions</p>
    </div>
    <div class="page-head__actions">
        <a href="barcode_labels.php?id=<?= $id ?>" class="btn btn-outline-secondary btn-sm">Print Barcode</a>
        <a href="price_history.php?id=<?= $id ?>" class="btn btn-outline-secondary btn-sm">Price History</a>
        <a href="index.php" class="btn btn-outline-secondary btn-sm">← Back to Products</a>
    </div>
</div>

<?php if (!empty($errors)): ?>
<div class="alert alert-danger" role="alert">
    <div><?php foreach ($errors as $err): ?><div><?= e($err) ?></div><?php endforeach; ?></div>
</div>
<?php endif; ?>

<div class="card form-card" style="margin-block-end:20px;">
    <div class="card-header"><h2 class="card-header__title">Product Details</h2></div>
    <div class="card-body">
        <form method="post" enctype="multipart/form-data" class="form-grid">
            <div class="span-2">
                <label class="form-label" for="prodName">Product Name <span style="color:var(--danger)">*</span></label>
                <input id="prodName" type="text" name="name" class="form-control" value="<?= e($row['name'] ?? '') ?>" required>
            </div>

            <div>
                <label class="form-label" for="prodSku">SKU</label>
                <input id="prodSku" type="text" name="sku" class="form-control mono" value="<?= e($row['sku'] ?? '') ?>">
            </div>

            <div>
                <label class="form-label" for="prodBarcode">Barcode</label>
                <div style="display:flex;gap:6px;">
                    <input id="prodBarcode" type="text" name="barcode" class="form-control mono" value="<?= e($row['barcode'] ?? '') ?>">
                    <button type="button" class="btn btn-secondary btn-sm" onclick="generateBarcode()">Generate</button>
                </div>
            </div>

            <div>
                <label class="form-label" for="categorySelect">Category</label>
                <select name="category_id" class="form-select" id="categorySelect" onchange="filterSubcategories()">
                    <option value="">— None —</option>
                    <?php foreach ($categories as $cat): ?>
                    <option value="<?= (int)$cat['id'] ?>" <?= ((int)($row['category_id'] ?? 0) === (int)$cat['id']) ? 'selected' : '' ?>>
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
                            <?= ((int)($row['subcategory_id'] ?? 0) === (int)$sub['id']) ? 'selected' : '' ?>>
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
                    <option value="<?= (int)$br['id'] ?>" <?= ((int)($row['brand_id'] ?? 0) === (int)$br['id']) ? 'selected' : '' ?>><?= e($br['name']) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>

            <div>
                <label class="form-label" for="prodSupplier">Supplier</label>
                <select id="prodSupplier" name="supplier_id" class="form-select">
                    <option value="">— None —</option>
                    <?php foreach ($suppliers as $sup): ?>
                    <option value="<?= (int)$sup['id'] ?>" <?= ((int)($row['supplier_id'] ?? 0) === (int)$sup['id']) ? 'selected' : '' ?>>
                        <?= e($sup['name']) ?>
                    </option>
                    <?php endforeach; ?>
                </select>
            </div>

            <div>
                <label class="form-label" for="prodUnit">Base Measurement Unit</label>
                <select id="prodUnit" name="unit_id" class="form-select">
                    <?php foreach ($units as $u): ?>
                    <option value="<?= (int)$u['id'] ?>" <?= ((int)($row['unit_id'] ?? 0) === (int)$u['id']) ? 'selected' : '' ?>>
                        <?= e($u['name']) ?> (<?= e($u['short_name']) ?>)
                    </option>
                    <?php endforeach; ?>
                </select>
            </div>

            <div>
                <label class="form-label" for="prodCost">Cost Price (<?= CURRENCY ?>)</label>
                <input id="prodCost" type="number" name="cost_price" class="form-control mono" value="<?= e($row['cost_price'] ?? '0.00') ?>" min="0" step="0.01">
            </div>

            <div>
                <label class="form-label" for="prodSell">Retail Price (<?= CURRENCY ?>) <span style="color:var(--danger)">*</span></label>
                <input id="prodSell" type="number" name="selling_price" class="form-control mono" value="<?= e($row['selling_price'] ?? '0.00') ?>" min="0.01" step="0.01" required>
                <small class="form-hint">Price changes are logged automatically.</small>
            </div>

            <div>
                <label class="form-label" for="prodWholesale">Wholesale Price (<?= CURRENCY ?>)</label>
                <input id="prodWholesale" type="number" name="wholesale_price" class="form-control mono" value="<?= e($row['wholesale_price'] ?? '0.00') ?>" min="0" step="0.01">
                <small class="form-hint">Used in Wholesale POS mode or contractor billing.</small>
            </div>

            <div>
                <label class="form-label" for="prodWMin">Wholesale Min Qty</label>
                <input id="prodWMin" type="number" name="wholesale_min_qty" class="form-control mono" value="<?= e($row['wholesale_min_qty'] ?? '10') ?>" min="1" step="1">
            </div>

            <div>
                <label class="form-label" for="prodContractor">Contractor Price (<?= CURRENCY ?>)</label>
                <input id="prodContractor" type="number" name="contractor_price" class="form-control mono" value="<?= e($row['contractor_price'] ?? '0.00') ?>" min="0" step="0.01">
            </div>

            <div>
                <label class="form-label" for="prodMinPrice">Minimum Selling Price (<?= CURRENCY ?>)</label>
                <input id="prodMinPrice" type="number" name="min_selling_price" class="form-control mono" value="<?= e($row['min_selling_price'] ?? '0.00') ?>" min="0" step="0.01">
            </div>

            <div>
                <label class="form-label" for="prodStock">Current Stock (<?= e($baseUnitShort) ?>)</label>
                <input id="prodStock" type="number" name="stock_qty" class="form-control mono" value="<?= e($row['stock_qty'] ?? '0') ?>" min="0" step="0.01">
            </div>

            <div>
                <label class="form-label" for="prodReorder">Low-Stock Alert Threshold</label>
                <input id="prodReorder" type="number" name="reorder_level" class="form-control mono" value="<?= e($row['reorder_level'] ?? '5') ?>" min="0" step="0.01">
            </div>

            <div>
                <label class="form-label" for="prodMaxStock">Maximum Stock Level</label>
                <input id="prodMaxStock" type="number" name="max_stock_level" class="form-control mono" value="<?= e($row['max_stock_level'] ?? '0') ?>" min="0" step="0.01">
            </div>

            <div>
                <label class="form-label" for="prodDims">Dimensions / Size</label>
                <input id="prodDims" type="text" name="dimensions" class="form-control" value="<?= e($row['dimensions'] ?? '') ?>" placeholder="e.g. 2 inch x 6m">
            </div>

            <div>
                <label class="form-label" for="prodImg">Product Image</label>
                <input id="prodImg" type="file" name="product_image" class="form-control" accept="image/jpeg,image/png,image/webp">
                <?php if (!empty($row['image_path'])): ?>
                <div style="margin-top:6px;"><img src="<?= BASE_URL . '/' . e($row['image_path']) ?>" alt="" style="height:44px;border-radius:6px;border:1px solid var(--border);"></div>
                <?php endif; ?>
            </div>

            <div>
                <label class="form-label" for="prodSpecs">Technical Specifications</label>
                <input id="prodSpecs" type="text" name="specifications" class="form-control" value="<?= e($row['specifications'] ?? '') ?>">
            </div>

            <div class="span-2">
                <label class="form-label" for="prodDesc">Description</label>
                <textarea id="prodDesc" name="description" rows="2" class="form-control"><?= e($row['description'] ?? '') ?></textarea>
            </div>

            <div class="span-2 form-actions">
                <button type="submit" class="btn btn-primary">Update Product</button>
                <a href="index.php" class="btn btn-secondary">Cancel</a>
            </div>
        </form>
    </div>
</div>

<!-- Unit Conversions Card -->
<section class="card form-card" aria-labelledby="unitConvTitle">
    <div class="card-header">
        <h2 class="card-header__title" id="unitConvTitle">Selling Unit Conversions</h2>
        <span class="toolbar-meta">Base unit: 1 <?= e($baseUnitShort) ?> = <?= format_money($row['selling_price']) ?></span>
    </div>
    <div class="card-body">
        <p style="font-size:0.84rem;color:var(--muted);margin-block-start:0;">
            Sell this item in larger or smaller units at POS (for example: <strong>1 Box = 12 <?= e($baseUnitShort) ?></strong> or <strong>1 Roll = 100 m</strong>). Stock is automatically converted back to <?= e($baseUnitShort) ?> on checkout.
        </p>

        <?php if (!empty($conversions)): ?>
        <div class="table-responsive" style="margin-block-end:16px;">
            <table class="table">
                <thead>
                    <tr>
                        <th>Selling Unit</th>
                        <th>Conversion</th>
                        <th style="text-align:end;">Unit Price</th>
                        <th>Pack Barcode</th>
                        <th></th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($conversions as $c): ?>
                    <tr>
                        <td class="cell-primary"><?= e($c['unit_name']) ?> (<?= e($c['short_name']) ?>)</td>
                        <td class="mono">1 <?= e($c['short_name']) ?> = <?= format_qty($c['conversion_factor']) ?> <?= e($baseUnitShort) ?></td>
                        <td class="cell-num cell-primary"><?= format_money($c['selling_price']) ?></td>
                        <td class="mono"><?= $c['barcode'] ? e($c['barcode']) : '—' ?></td>
                        <td style="text-align:end;">
                            <?= post_action_btn('edit.php?id=' . $id, ['form_action' => 'del_unit', 'item_id' => (int)$c['id']], 'Remove', 'btn btn-sm btn-danger', 'Remove this unit conversion?') ?>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php endif; ?>

        <form method="post" class="form-grid" style="padding-block-start:12px;border-block-start:1px solid var(--border);">
            <input type="hidden" name="form_action" value="add_unit">
            <div>
                <label class="form-label" for="convUnit">Additional Unit</label>
                <select id="convUnit" name="conv_unit_id" class="form-select" required>
                    <option value="">— Select Unit —</option>
                    <?php foreach ($units as $u):
                        if ((int)$u['id'] === (int)($row['unit_id'] ?? 0)) continue;
                    ?>
                    <option value="<?= (int)$u['id'] ?>"><?= e($u['name']) ?> (<?= e($u['short_name']) ?>)</option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div>
                <label class="form-label" for="convFactor">Base Units per Pack (<?= e($baseUnitShort) ?>)</label>
                <input id="convFactor" type="number" name="conversion_factor" class="form-control mono" min="0.0001" step="0.0001" placeholder="e.g. 12" required>
            </div>
            <div>
                <label class="form-label" for="convPrice">Selling Price for This Unit (<?= CURRENCY ?>)</label>
                <input id="convPrice" type="number" name="unit_selling_price" class="form-control mono" min="0.01" step="0.01" required>
            </div>
            <div>
                <label class="form-label" for="convBarcode">Optional Pack Barcode</label>
                <input id="convBarcode" type="text" name="unit_barcode" class="form-control mono" placeholder="Scan pack barcode">
            </div>
            <div class="span-2">
                <button type="submit" class="btn btn-dark btn-sm">Add / Update Unit Conversion</button>
            </div>
        </form>
    </div>
</div>

<!-- Bulk Pricing & Volume Discounts Card -->
<section class="card form-card" style="margin-block-start:20px;" aria-labelledby="bulkTierTitle">
    <div class="card-header">
        <h2 class="card-header__title" id="bulkTierTitle">Bulk Pricing &amp; Volume Discounts</h2>
        <span class="toolbar-meta"><?= count($bulkTiers) ?> tier<?= count($bulkTiers) === 1 ? '' : 's' ?></span>
    </div>
    <div class="card-body">
        <?php if (!empty($bulkTiers)): ?>
        <div class="table-responsive" style="margin-block-end:14px;">
            <table class="table">
                <thead><tr><th>Label</th><th style="text-align:end;">Min Qty</th><th style="text-align:end;">Tier Price / Discount</th><th></th></tr></thead>
                <tbody>
                    <?php foreach ($bulkTiers as $bt): ?>
                    <tr>
                        <td class="cell-primary"><?= e($bt['label'] ?: 'Bulk Tier') ?></td>
                        <td class="cell-num"><?= format_qty($bt['min_qty']) ?>+</td>
                        <td class="cell-num cell-primary">
                            <?= $bt['unit_price'] !== null ? format_money($bt['unit_price']) . ' / unit' : format_qty($bt['discount_percent']) . '% off' ?>
                        </td>
                        <td style="text-align:end;"><?= post_action_btn('edit.php?id=' . $id, ['form_action' => 'del_bulk', 'item_id' => (int)$bt['id']], 'Remove', 'btn btn-sm btn-danger') ?></td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php endif; ?>

        <form method="post" enctype="multipart/form-data" class="form-grid">
            <input type="hidden" name="form_action" value="add_bulk">
            <div>
                <label class="form-label" for="bkMin">Minimum Qty *</label>
                <input id="bkMin" type="number" name="bulk_min_qty" class="form-control mono" min="2" step="1" placeholder="e.g. 25" required>
            </div>
            <div>
                <label class="form-label" for="bkLabel">Tier Label</label>
                <input id="bkLabel" type="text" name="bulk_label" class="form-control" placeholder="e.g. Pallet Rate, Contractor 50+">
            </div>
            <div>
                <label class="form-label" for="bkPrice">Fixed Unit Price (<?= CURRENCY ?>)</label>
                <input id="bkPrice" type="number" name="bulk_unit_price" class="form-control mono" min="0.01" step="0.01" placeholder="Optional">
            </div>
            <div>
                <label class="form-label" for="bkDisc">OR Percentage Discount (%)</label>
                <input id="bkDisc" type="number" name="bulk_discount_pct" class="form-control mono" min="0.1" max="90" step="0.1" placeholder="e.g. 10">
            </div>
            <div class="span-2">
                <button type="submit" class="btn btn-dark btn-sm">Add Bulk Pricing Tier</button>
            </div>
        </form>
    </div>
</section>

<!-- Product Variants Card -->
<section class="card form-card" style="margin-block-start:20px;" aria-labelledby="variantsTitle">
    <div class="card-header">
        <h2 class="card-header__title" id="variantsTitle">Product Variants (Size / Color / Grade)</h2>
        <span class="toolbar-meta"><?= count($variants) ?> variant<?= count($variants) === 1 ? '' : 's' ?></span>
    </div>
    <div class="card-body">
        <?php if (!empty($variants)): ?>
        <div class="table-responsive" style="margin-block-end:14px;">
            <table class="table">
                <thead><tr><th>Variant</th><th>SKU / Barcode</th><th style="text-align:end;">Retail</th><th style="text-align:end;">Wholesale</th><th style="text-align:end;">Stock</th><th></th></tr></thead>
                <tbody>
                    <?php foreach ($variants as $v): ?>
                    <tr>
                        <td class="cell-primary"><?= e($v['variant_name']) ?></td>
                        <td class="mono" style="font-size:0.78rem;"><?= e(trim(($v['sku'] ?? '') . ' ' . ($v['barcode'] ?? '')) ?: '—') ?></td>
                        <td class="cell-num cell-primary"><?= format_money($v['selling_price']) ?></td>
                        <td class="cell-num" style="color:var(--muted);"><?= $v['wholesale_price'] > 0 ? format_money($v['wholesale_price']) : '—' ?></td>
                        <td class="cell-num"><?= format_qty($v['stock_qty']) ?></td>
                        <td style="text-align:end;"><?= post_action_btn('edit.php?id=' . $id, ['form_action' => 'del_variant', 'item_id' => (int)$v['id']], 'Remove', 'btn btn-sm btn-danger') ?></td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php endif; ?>

        <form method="post" enctype="multipart/form-data" class="form-grid">
            <input type="hidden" name="form_action" value="add_variant">
            <div class="span-2">
                <label class="form-label" for="varName">Variant Name * (Size, Color, Finish, Grade)</label>
                <input id="varName" type="text" name="variant_name" class="form-control" placeholder="e.g. 20L · Brilliant White or 3/4 inch · Heavy Duty" required>
            </div>
            <div>
                <label class="form-label" for="varSku">Variant SKU</label>
                <input id="varSku" type="text" name="variant_sku" class="form-control mono">
            </div>
            <div>
                <label class="form-label" for="varBc">Variant Barcode</label>
                <input id="varBc" type="text" name="variant_barcode" class="form-control mono">
            </div>
            <div>
                <label class="form-label" for="varPrice">Retail Price (<?= CURRENCY ?>) *</label>
                <input id="varPrice" type="number" name="variant_price" class="form-control mono" min="0.01" step="0.01" value="<?= e($row['selling_price']) ?>" required>
            </div>
            <div>
                <label class="form-label" for="varWhol">Wholesale Price (<?= CURRENCY ?>)</label>
                <input id="varWhol" type="number" name="variant_wholesale" class="form-control mono" min="0" step="0.01" value="<?= e($row['wholesale_price'] ?? '0.00') ?>">
            </div>
            <div>
                <label class="form-label" for="varCost">Cost Price (<?= CURRENCY ?>)</label>
                <input id="varCost" type="number" name="variant_cost" class="form-control mono" min="0" step="0.01" value="<?= e($row['cost_price']) ?>">
            </div>
            <div>
                <label class="form-label" for="varStock">Variant Stock Qty</label>
                <input id="varStock" type="number" name="variant_stock" class="form-control mono" min="0" step="0.01" value="0">
            </div>
            <div class="span-2">
                <button type="submit" class="btn btn-dark btn-sm">Add Variant</button>
            </div>
        </form>
    </div>
</section>

<script>
function generateBarcode() {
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
