<?php
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/helpers.php';

$id = (int)($_GET['id'] ?? 0);
$stmt = $pdo->prepare("SELECT * FROM products WHERE id = ?");
$stmt->execute([$id]);
$row = $stmt->fetch();

if (!$row) { die('Product not found.'); }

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
        $chk = $pdo->prepare("SELECT id FROM products WHERE sku = ? AND id != ?");
        $chk->execute([$sku, $id]);
        if ($chk->fetch()) $errors[] = 'SKU "' . e($sku) . '" is already in use by another product.';
    }

    if (empty($errors)) {
        if ((float)$row['selling_price'] !== $selling_price) {
            $pdo->prepare(
                "INSERT INTO product_price_history (product_id, old_price, new_price) VALUES (?, ?, ?)"
            )->execute([$id, $row['selling_price'], $selling_price]);
        }

        $update = $pdo->prepare(
            "UPDATE products SET name=:name, sku=:sku, category_id=:category_id,
             subcategory_id=:subcategory_id, supplier_id=:supplier_id,
             cost_price=:cost_price, selling_price=:selling_price, stock_qty=:stock_qty
             WHERE id=:id"
        );
        $update->execute([
            ':name'           => $name,
            ':sku'            => $sku ?: null,
            ':category_id'    => $category_id,
            ':subcategory_id' => $subcategory_id,
            ':supplier_id'    => $supplier_id,
            ':cost_price'     => $cost_price,
            ':selling_price'  => $selling_price,
            ':stock_qty'      => $stock_qty,
            ':id'             => $id,
        ]);
        redirect('index.php');
    }
    $row = array_merge($row, $_POST);
}

$pageTitle = page_title('Edit Product');
include __DIR__ . '/../../includes/header.php';
include __DIR__ . '/../../includes/navbar.php';
?>

<div class="page-head">
    <div>
        <h1 class="page-head__title">Edit Product <span class="sku-chip">#<?= $id ?></span></h1>
        <p class="page-head__sub">Update pricing, inventory quantity, or supplier details</p>
    </div>
    <div class="page-head__actions">
        <a href="price_history.php?id=<?= $id ?>" class="btn btn-outline-secondary btn-sm">Price History</a>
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
                       value="<?= e($row['name'] ?? '') ?>" required autofocus>
            </div>

            <div>
                <label class="form-label" for="prodSku">SKU / Barcode</label>
                <input id="prodSku" type="text" name="sku" class="form-control mono"
                       value="<?= e($row['sku'] ?? '') ?>">
            </div>

            <div>
                <label class="form-label" for="categorySelect">Category</label>
                <select name="category_id" class="form-select" id="categorySelect" onchange="filterSubcategories()">
                    <option value="">— None —</option>
                    <?php foreach ($categories as $cat): ?>
                    <option value="<?= (int)$cat['id'] ?>"
                            <?= ((int)($row['category_id'] ?? 0) === (int)$cat['id']) ? 'selected' : '' ?>>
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
                <label class="form-label" for="prodSupplier">Supplier</label>
                <select id="prodSupplier" name="supplier_id" class="form-select">
                    <option value="">— None —</option>
                    <?php foreach ($suppliers as $sup): ?>
                    <option value="<?= (int)$sup['id'] ?>"
                            <?= ((int)($row['supplier_id'] ?? 0) === (int)$sup['id']) ? 'selected' : '' ?>>
                        <?= e($sup['name']) ?>
                    </option>
                    <?php endforeach; ?>
                </select>
            </div>

            <div>
                <label class="form-label" for="prodStock">Stock Qty</label>
                <input id="prodStock" type="number" name="stock_qty" class="form-control mono"
                       value="<?= e($row['stock_qty'] ?? '0') ?>" min="0" step="0.01">
            </div>

            <div>
                <label class="form-label" for="prodCost">Cost Price (<?= CURRENCY ?>)</label>
                <input id="prodCost" type="number" name="cost_price" class="form-control mono"
                       value="<?= e($row['cost_price'] ?? '0.00') ?>" min="0" step="0.01">
            </div>

            <div>
                <label class="form-label" for="prodSell">Selling Price (<?= CURRENCY ?>) <span style="color:var(--danger)">*</span></label>
                <input id="prodSell" type="number" name="selling_price" class="form-control mono"
                       value="<?= e($row['selling_price'] ?? '0.00') ?>" min="0.01" step="0.01" required>
                <small class="form-hint">Price changes are logged automatically.</small>
            </div>

            <div class="span-2 form-actions">
                <button type="submit" class="btn btn-primary">Update Product</button>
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
