<?php
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/helpers.php';

$categories = $pdo->query("SELECT id, name FROM categories WHERE is_active = 1 ORDER BY name")->fetchAll();

if (is_post()) {
    $stmt = $pdo->prepare("INSERT INTO subcategories (category_id, name, is_active) VALUES (:category_id, :name, 1)");
    $stmt->execute([
        ':category_id' => (int)$_POST['category_id'],
        ':name'        => trim($_POST['name']),
    ]);
    redirect('index.php');
}

$pageTitle = page_title('Add Subcategory');
include __DIR__ . '/../../includes/header.php';
include __DIR__ . '/../../includes/navbar.php';
?>

<div class="page-head">
    <div>
        <h1 class="page-head__title">Add Subcategory</h1>
        <p class="page-head__sub">Assign a subcategory under a parent category</p>
    </div>
    <div class="page-head__actions">
        <a href="index.php" class="btn btn-outline-secondary btn-sm">← Back to Subcategories</a>
    </div>
</div>

<div class="card form-card">
    <div class="card-body">
        <form method="post" class="form-grid">
            <div>
                <label class="form-label" for="subCatParent">Parent Category <span style="color:var(--danger)">*</span></label>
                <select id="subCatParent" name="category_id" class="form-select" required>
                    <option value="">— Select Category —</option>
                    <?php foreach ($categories as $cat): ?>
                    <option value="<?= (int)$cat['id'] ?>" <?= (old('category_id') == $cat['id']) ? 'selected' : '' ?>>
                        <?= e($cat['name']) ?>
                    </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div>
                <label class="form-label" for="subCatName">Subcategory Name <span style="color:var(--danger)">*</span></label>
                <input id="subCatName" type="text" name="name" class="form-control" value="<?= e(old('name')) ?>" required placeholder="e.g. PVC Fittings, Switches">
            </div>
            <div class="span-2 form-actions">
                <button type="submit" class="btn btn-primary">Save Subcategory</button>
                <a href="index.php" class="btn btn-secondary">Cancel</a>
            </div>
        </form>
    </div>
</div>

<?php include __DIR__ . '/../../includes/footer.php'; ?>
