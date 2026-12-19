<?php
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/helpers.php';

$id = (int)($_GET['id'] ?? 0);
$stmt = $pdo->prepare("SELECT * FROM categories WHERE id = ?");
$stmt->execute([$id]);
$row = $stmt->fetch();

if (!$row) {
    die('Record not found');
}

if (is_post()) {
    $update = $pdo->prepare("UPDATE categories SET name = :name WHERE id = :id");
    $update->execute([
        ':name' => trim($_POST['name']),
        ':id'   => $id
    ]);
    redirect('index.php');
}

$pageTitle = page_title('Edit Category');
include __DIR__ . '/../../includes/header.php';
include __DIR__ . '/../../includes/navbar.php';
?>

<div class="page-head">
    <div>
        <h1 class="page-head__title">Edit Category <span class="sku-chip">#<?= $id ?></span></h1>
        <p class="page-head__sub">Rename or update category details</p>
    </div>
    <div class="page-head__actions">
        <a href="index.php" class="btn btn-outline-secondary btn-sm">← Back to Categories</a>
    </div>
</div>

<div class="card form-card">
    <div class="card-body">
        <form method="post">
            <div class="mb-3">
                <label class="form-label" for="catName">Category Name <span style="color:var(--danger)">*</span></label>
                <input id="catName" type="text" name="name" class="form-control" value="<?= e($row['name'] ?? '') ?>" required autofocus>
            </div>
            <div class="form-actions">
                <button type="submit" class="btn btn-primary">Update Category</button>
                <a href="index.php" class="btn btn-secondary">Cancel</a>
            </div>
        </form>
    </div>
</div>

<?php include __DIR__ . '/../../includes/footer.php'; ?>
