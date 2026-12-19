<?php
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/helpers.php';

use App\Core\Auth;
use App\Core\TenantScope;

Auth::requirePermission($pdo, 'products.manage');
$tenantId = TenantScope::id($pdo);

$pageTitle = page_title('Categories');
$stmt = $pdo->prepare("
    SELECT c.*,
           (SELECT COUNT(*) FROM products p WHERE p.category_id = c.id AND p.tenant_id = ?) AS product_count
    FROM categories c
    WHERE c.tenant_id = ?
    ORDER BY c.id DESC
");
$stmt->execute([$tenantId, $tenantId]);
$rows = $stmt->fetchAll();

$totalCount = count($rows);

include __DIR__ . '/../../includes/header.php';
include __DIR__ . '/../../includes/navbar.php';
?>

<div class="page-head">
    <div>
        <h1 class="page-head__title">Categories</h1>
        <p class="page-head__sub">Organize products into top-level departments</p>
    </div>
    <div class="page-head__actions">
        <a href="add.php" class="btn btn-primary">
            <svg viewBox="0 0 20 20" fill="currentColor" aria-hidden="true"><path fill-rule="evenodd" d="M10 3a1 1 0 011 1v5h5a1 1 0 110 2h-5v5a1 1 0 11-2 0v-5H4a1 1 0 110-2h5V4a1 1 0 011-1z" clip-rule="evenodd"/></svg>
            Add Category
        </a>
    </div>
</div>

<section class="card" aria-label="Categories list">
    <div class="table-toolbar">
        <div class="search-field">
            <svg class="search-field__icon" viewBox="0 0 20 20" fill="currentColor" aria-hidden="true"><path fill-rule="evenodd" d="M8 4a4 4 0 100 8 4 4 0 000-8zM2 8a6 6 0 1110.89 3.476l4.817 4.817a1 1 0 01-1.414 1.414l-4.816-4.816A6 6 0 012 8z" clip-rule="evenodd"/></svg>
            <input type="search" class="form-control" placeholder="Search categories…" data-table-search="categoriesTable" data-count-target="categoriesCount" aria-label="Search categories">
        </div>
        <span class="toolbar-meta" id="categoriesCount"><?= $totalCount ?> of <?= $totalCount ?></span>
    </div>

    <?php if (empty($rows)): ?>
    <div class="empty-state">
        <div class="empty-state__title">No categories yet</div>
        <div class="empty-state__desc">Create categories such as Plumbing, Electrical, Fasteners, or Paint.</div>
        <a href="add.php" class="btn btn-primary btn-sm">Add Category</a>
    </div>
    <?php else: ?>
    <div class="table-responsive" tabindex="0" role="region" aria-label="Categories table">
        <table class="table table-stack" id="categoriesTable">
            <thead>
                <tr>
                    <th>ID</th>
                    <th>Category Name</th>
                    <th style="text-align:center;">Products</th>
                    <th>Status</th>
                    <th>Actions</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($rows as $row): ?>
                <tr data-search-row>
                    <td data-label="ID" class="mono" style="color:var(--muted);">#<?= (int)$row['id'] ?></td>
                    <td data-label="Category" class="cell-primary"><?= e($row['name'] ?? '') ?></td>
                    <td data-label="Products" style="text-align:center;"><span class="sku-chip"><?= (int)$row['product_count'] ?></span></td>
                    <td data-label="Status"><?= active_badge($row['is_active'] ?? 1) ?></td>
                    <td data-label="Actions">
                        <div class="module-actions">
                            <a class="btn btn-sm btn-warning" href="edit.php?id=<?= (int)$row['id'] ?>">Edit</a>
                            <?= post_action_btn('deactivate.php', ['id' => (int)$row['id']], 'Toggle', 'btn btn-sm btn-secondary') ?>
                        </div>
                    </td>
                </tr>
                <?php endforeach; ?>
                <tr data-empty-filter hidden>
                    <td colspan="5" style="text-align:center;padding:32px;color:var(--muted);">No categories match your search.</td>
                </tr>
            </tbody>
        </table>
    </div>
    <?php endif; ?>
</section>

<?php include __DIR__ . '/../../includes/footer.php'; ?>
