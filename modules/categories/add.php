<?php
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/helpers.php';

if (is_post()) {
    $stmt = $pdo->prepare("INSERT INTO categories (name, is_active) VALUES (:name, 1)");
    $stmt->execute([
        ':name' => trim($_POST['name']),
    ]);
    redirect('index.php');
}

$pageTitle = page_title('Add Category');
include __DIR__ . '/../../includes/header.php';
include __DIR__ . '/../../includes/navbar.php';
?>

<div class="page-head">
    <div>
        <h1 class="page-head__title">Add Category</h1>
        <p class="page-head__sub">Create a new product category</p>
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
                <input id="catName" type="text" name="name" class="form-control" value="<?= e(old('name')) ?>" required autofocus placeholder="e.g. Plumbing, Electrical, Power Tools">
            </div>
            <div class="form-actions">
                <button type="submit" class="btn btn-primary">Save Category</button>
                <a href="index.php" class="btn btn-secondary">Cancel</a>
            </div>
        </form>
    </div>
</div>

<?php include __DIR__ . '/../../includes/footer.php'; ?>
