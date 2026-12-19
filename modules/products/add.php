<?php
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/helpers.php';

$categories    = $pdo->query("SELECT id, name FROM categories WHERE is_active = 1 ORDER BY name")->fetchAll();
$subcategories = $pdo->query("SELECT id, category_id, name FROM subcategories WHERE is_active = 1 ORDER BY name")->fetchAll();
$suppliers     = $pdo->query("SELECT id, name FROM suppliers WHERE is_active = 1 ORDER BY name")->fetchAll();

$errors = [];

if (is_post()) {
    $name           = trim($_POST['name'] ?? '');
    $sku            = trim($_POST['sku'] ?? '');
    $category_id    = (int)($_POST['category_id'] ?? 0) ?: null;
    $subcategory_id = (int)($_POST['subcategory_id'] ?? 0) ?: null;
    $supplier_id    = (int)($_POST['supplier_id'] ?? 0) ?: null;
    $cost_price     = (float)($_POST['cost_price'] ?? 0);
    $selling_price  = (float)($_POST['selling_price'] ?? 0);
    $stock_qty      = (float)($_POST['stock_qty'] ?? 0);

    if ($name === '') $errors[] = 'Product name is required.';
    if ($selling_price <= 0) $errors[] = 'Selling price must be greater than 0.';

    if ($sku !== '') {
        $chk = $pdo->prepare("SELECT id FROM products WHERE sku = ?");
        $chk->execute([$sku]);
        if ($chk->fetch()) $errors[] = 'SKU "' . e($sku) . '" is already in use.';
    }

    if (empty($errors)) {
        $stmt = $pdo->prepare(
            "INSERT INTO products (name, sku, category_id, subcategory_id, supplier_id, cost_price, selling_price, stock_qty, is_active)
             VALUES (:name, :sku, :category_id, :subcategory_id, :supplier_id, :cost_price, :selling_price, :stock_qty, 1)"
        );
        $stmt->execute([
            ':name'           => $name,
            ':sku'            => $sku ?: null,
            ':category_id'    => $category_id,
            ':subcategory_id' => $subcategory_id,
            ':supplier_id'    => $supplier_id,
            ':cost_price'     => $cost_price,
            ':selling_price'  => $selling_price,
            ':stock_qty'      => $stock_qty,
        ]);
        redirect('index.php');
    }
}

$pageTitle = page_title('Add Product');
include __DIR__ . '/../../includes/header.php';
include __DIR__ . '/../../includes/navbar.php';
?>

<div class="page-head">
    <div>
        <h1 class="page-head__title">Add Product</h1>
        <p class="page-head__sub">Register a new hardware item with pricing and opening stock</p>
    </div>
    <div class="page-head__actions">
        <a href="index.php" class="btn btn-outline-secondary btn-sm">← Back to Products</a>
    </div>
</div>

<?php if (!empty($errors)): ?>
<div class="alert alert-danger" role="alert">
    <div>
        <?php foreach ($errors as $err): ?>
        <div><?= e($err) ?></div>
        <?php endforeach; ?>
    </div>
</div>
<?php endif; ?>

<div class="card form-card">
    <div class="card-body">
        <form method="post" class="form-grid">
            <div class="span-2">
                <label class="form-label" for="prodName">Product Name <span style="color:var(--danger)">*</span></label>
                <input id="prodName" type="text" name="name" class="form-control"
                       value="<?= e(old('name')) ?>" required autofocus placeholder="e.g. PVC Pipe 1/2 inch">
            </div>

            <div>
                <label class="form-label" for="prodSku">SKU / Barcode</label>
                <input id="prodSku" type="text" name="sku" class="form-control mono"
                       value="<?= e(old('sku')) ?>" placeholder="Optional unique code">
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
                <label class="form-label" for="prodSupplier">Supplier</label>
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
                <label class="form-label" for="prodStock">Opening Stock Qty</label>
                <input id="prodStock" type="number" name="stock_qty" class="form-control mono"
                       value="<?= e(old('stock_qty', '0')) ?>" min="0" step="0.01">
            </div>

            <div>
                <label class="form-label" for="prodCost">Cost Price (<?= CURRENCY ?>)</label>
                <input id="prodCost" type="number" name="cost_price" class="form-control mono"
                       value="<?= e(old('cost_price', '0.00')) ?>" min="0" step="0.01">
            </div>

            <div>
                <label class="form-label" for="prodSell">Selling Price (<?= CURRENCY ?>) <span style="color:var(--danger)">*</span></label>
                <input id="prodSell" type="number" name="selling_price" class="form-control mono"
                       value="<?= e(old('selling_price', '0.00')) ?>" min="0.01" step="0.01" required>
            </div>

            <div class="span-2 form-actions">
                <button type="submit" class="btn btn-primary">Save Product</button>
                <a href="index.php" class="btn btn-secondary">Cancel</a>
            </div>
        </form>
    </div>
</div>

<script>
function filterSubcategories() {
    const catId = document.getElementById('categorySelect').value;
    const opts  = document.querySelectorAll('#subcategorySelect option');
    opts.forEach(opt => {
        if (!opt.value) return;
        opt.hidden = Boolean(catId && opt.dataset.cat !== catId);
    });
    const sel = document.getElementById('subcategorySelect');
    if (sel.selectedOptions[0] && sel.selectedOptions[0].hidden) {
        sel.value = '';
    }
}
filterSubcategories();
</script>

<?php include __DIR__ . '/../../includes/footer.php'; ?>
