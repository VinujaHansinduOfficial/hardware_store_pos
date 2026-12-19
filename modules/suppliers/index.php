<?php
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/helpers.php';

use App\Core\Auth;
use App\Core\TenantScope;

Auth::requirePermission($pdo, 'suppliers.manage');
$tenantId = TenantScope::id($pdo);

$pageTitle = page_title('Suppliers');
$stmt = $pdo->prepare("SELECT * FROM suppliers WHERE tenant_id = ? ORDER BY id DESC");
$stmt->execute([$tenantId]);
$rows = $stmt->fetchAll();
$totalCount = count($rows);

include __DIR__ . '/../../includes/header.php';
include __DIR__ . '/../../includes/navbar.php';
?>

<div class="page-head">
    <div>
        <h1 class="page-head__title">Suppliers</h1>
        <p class="page-head__sub">Manage wholesale vendors, contact details, and balances</p>
    </div>
    <div class="page-head__actions">
        <a href="<?= BASE_URL ?>/modules/customers/index.php" class="btn btn-outline-secondary btn-sm">Customers</a>
        <a href="outstanding.php" class="btn btn-outline-secondary btn-sm">Payables &amp; Aging</a>
        <a href="payments.php" class="btn btn-outline-secondary btn-sm">Payments</a>
        <a href="add.php" class="btn btn-primary">
            <svg viewBox="0 0 20 20" fill="currentColor" aria-hidden="true"><path fill-rule="evenodd" d="M10 3a1 1 0 011 1v5h5a1 1 0 110 2h-5v5a1 1 0 11-2 0v-5H4a1 1 0 110-2h5V4a1 1 0 011-1z" clip-rule="evenodd"/></svg>
            Add Supplier
        </a>
    </div>
</div>

<section class="card" aria-label="Suppliers list">
    <div class="table-toolbar">
        <div class="search-field">
            <svg class="search-field__icon" viewBox="0 0 20 20" fill="currentColor" aria-hidden="true"><path fill-rule="evenodd" d="M8 4a4 4 0 100 8 4 4 0 000-8zM2 8a6 6 0 1110.89 3.476l4.817 4.817a1 1 0 01-1.414 1.414l-4.816-4.816A6 6 0 012 8z" clip-rule="evenodd"/></svg>
            <input type="search" class="form-control" placeholder="Search suppliers by name, phone, or email…" data-table-search="suppliersTable" data-count-target="suppliersCount" aria-label="Search suppliers">
        </div>
        <span class="toolbar-meta" id="suppliersCount"><?= $totalCount ?> of <?= $totalCount ?></span>
    </div>

    <?php if (empty($rows)): ?>
    <div class="empty-state">
        <div class="empty-state__title">No suppliers yet</div>
        <div class="empty-state__desc">Register your hardware distributors and vendors here.</div>
        <a href="add.php" class="btn btn-primary btn-sm">Add Supplier</a>
    </div>
    <?php else: ?>
    <div class="table-responsive" tabindex="0" role="region" aria-label="Suppliers table">
        <table class="table table-stack" id="suppliersTable">
            <thead>
                <tr>
                    <th>ID</th>
                    <th>Supplier</th>
                    <th>Contact</th>
                    <th>Address</th>
                    <th style="text-align:end;">Outstanding</th>
                    <th>Status</th>
                    <th>Actions</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($rows as $row):
                    $bal = (float)($row['outstanding_balance'] ?? 0);
                    $balCls = $bal > 0 ? 'balance-high' : 'balance-low';
                ?>
                <tr data-search-row>
                    <td data-label="ID" class="mono" style="color:var(--muted);">#<?= (int)$row['id'] ?></td>
                    <td data-label="Supplier" class="cell-primary"><?= e($row['name'] ?? '') ?></td>
                    <td data-label="Contact">
                        <?php if (!empty($row['phone'])): ?><div class="mono" style="font-size:0.84rem;"><?= e($row['phone']) ?></div><?php endif; ?>
                        <?php if (!empty($row['email'])): ?><div class="cell-sub"><?= e($row['email']) ?></div><?php endif; ?>
                    </td>
                    <td data-label="Address" style="color:var(--ink-secondary);max-inline-size:240px;"><?= e($row['address'] ?? '—') ?></td>
                    <td data-label="Outstanding" class="cell-num <?= $balCls ?>"><?= format_money($bal) ?></td>
                    <td data-label="Status"><?= active_badge($row['is_active'] ?? 1) ?></td>
                    <td data-label="Actions">
                        <div class="module-actions">
                            <a class="btn btn-sm btn-outline-secondary" href="history.php?id=<?= (int)$row['id'] ?>">Ledger</a>
                            <a class="btn btn-sm btn-warning" href="edit.php?id=<?= (int)$row['id'] ?>">Edit</a>
                            <?= post_action_btn('deactivate.php', ['id' => (int)$row['id']], 'Toggle', 'btn btn-sm btn-secondary') ?>
                        </div>
                    </td>
                </tr>
                <?php endforeach; ?>
                <tr data-empty-filter hidden>
                    <td colspan="7" style="text-align:center;padding:32px;color:var(--muted);">No suppliers match your search.</td>
                </tr>
            </tbody>
        </table>
    </div>
    <?php endif; ?>
</section>

<?php include __DIR__ . '/../../includes/footer.php'; ?>
