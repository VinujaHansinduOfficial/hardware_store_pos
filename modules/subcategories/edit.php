<?php
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/helpers.php';

$id = (int)($_GET['id'] ?? 0);
$stmt = $pdo->prepare("SELECT * FROM subcategories WHERE id = ?");
$stmt->execute([$id]);
$row = $stmt->fetch();

if (!$row) {
    die('Record not found');
}

$categories = $pdo->query("SELECT id, name FROM categories WHERE is_active = 1 ORDER BY name")->fetchAll();

if (is_post()) {
    $update = $pdo->prepare("UPDATE subcategories SET category_id = :category_id, name = :name WHERE id = :id");
    $update->execute([
        ':category_id' => (int)$_POST['category_id'],
        ':name'        => trim($_POST['name']),
        ':id'          => $id
    ]);
    redirect('index.php');
}

$pageTitle = page_title('Edit Subcategory');
include __DIR__ . '/../../includes/header.php';
include __DIR__ . '/../../includes/navbar.php';
?>

<div class="page-head">
    <div>
        <h1 class="page-head__title">Edit Subcategory <span class="sku-chip">#<?= $id ?></span></h1>
        <p class="page-head__sub">Update subcategory name or parent category</p>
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
                    <option value="<?= (int)$cat['id'] ?>" <?= ((int)($row['category_id'] ?? 0) === (int)$cat['id']) ? 'selected' : '' ?>>
                        <?= e($cat['name']) ?>
                    </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div>
                <label class="form-label" for="subCatName">Subcategory Name <span style="color:var(--danger)">*</span></label>
                <input id="subCatName" type="text" name="name" class="form-control" value="<?= e($row['name'] ?? '') ?>" required>
            </div>
            <div class="span-2 form-actions">
                <button type="submit" class="btn btn-primary">Update Subcategory</button>
                <a href="index.php" class="btn btn-secondary">Cancel</a>
            </div>
        </form>
    </div>
</div>

<?php include __DIR__ . '/../../includes/footer.php'; ?>
