<?php
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/helpers.php';

use App\Core\Auth;
use App\Core\TenantScope;

Auth::requirePermission($pdo, 'products.manage');
$tenantId = TenantScope::id($pdo);

$pageTitle = page_title('Subcategories');
$stmt = $pdo->prepare("
    SELECT sc.*, c.name AS category_name
    FROM subcategories sc
    LEFT JOIN categories c ON c.id = sc.category_id
    WHERE sc.tenant_id = ?
    ORDER BY sc.id DESC
");
$stmt->execute([$tenantId]);
$rows = $stmt->fetchAll();

$totalCount = count($rows);

include __DIR__ . '/../../includes/header.php';
include __DIR__ . '/../../includes/navbar.php';
?>

<div class="page-head">
    <div>
        <h1 class="page-head__title">Subcategories</h1>
        <p class="page-head__sub">Group hardware items within parent categories</p>
    </div>
    <div class="page-head__actions">
        <a href="add.php" class="btn btn-primary">
            <svg viewBox="0 0 20 20" fill="currentColor" aria-hidden="true"><path fill-rule="evenodd" d="M10 3a1 1 0 011 1v5h5a1 1 0 110 2h-5v5a1 1 0 11-2 0v-5H4a1 1 0 110-2h5V4a1 1 0 011-1z" clip-rule="evenodd"/></svg>
            Add Subcategory
        </a>
    </div>
</div>

<section class="card" aria-label="Subcategories list">
    <div class="table-toolbar">
        <div class="search-field">
            <svg class="search-field__icon" viewBox="0 0 20 20" fill="currentColor" aria-hidden="true"><path fill-rule="evenodd" d="M8 4a4 4 0 100 8 4 4 0 000-8zM2 8a6 6 0 1110.89 3.476l4.817 4.817a1 1 0 01-1.414 1.414l-4.816-4.816A6 6 0 012 8z" clip-rule="evenodd"/></svg>
            <input type="search" class="form-control" placeholder="Search subcategories or parent category…" data-table-search="subcategoriesTable" data-count-target="subcategoriesCount" aria-label="Search subcategories">
        </div>
        <span class="toolbar-meta" id="subcategoriesCount"><?= $totalCount ?> of <?= $totalCount ?></span>
    </div>

    <?php if (empty($rows)): ?>
    <div class="empty-state">
        <div class="empty-state__title">No subcategories yet</div>
        <div class="empty-state__desc">Add subcategories to keep large hardware departments tidy.</div>
        <a href="add.php" class="btn btn-primary btn-sm">Add Subcategory</a>
    </div>
    <?php else: ?>
    <div class="table-responsive" tabindex="0" role="region" aria-label="Subcategories table">
        <table class="table table-stack" id="subcategoriesTable">
            <thead>
                <tr>
                    <th>ID</th>
                    <th>Subcategory Name</th>
                    <th>Parent Category</th>
                    <th>Status</th>
                    <th>Actions</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($rows as $row): ?>
                <tr data-search-row>
                    <td data-label="ID" class="mono" style="color:var(--muted);">#<?= (int)$row['id'] ?></td>
                    <td data-label="Subcategory" class="cell-primary"><?= e($row['name'] ?? '') ?></td>
                    <td data-label="Parent Category">
                        <span class="sku-chip"><?= e($row['category_name'] ?? ('#' . (int)$row['category_id'])) ?></span>
                    </td>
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
                    <td colspan="5" style="text-align:center;padding:32px;color:var(--muted);">No subcategories match your search.</td>
                </tr>
            </tbody>
        </table>
    </div>
    <?php endif; ?>
</section>

<?php include __DIR__ . '/../../includes/footer.php'; ?>
