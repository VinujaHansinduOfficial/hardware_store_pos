<?php
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/helpers.php';

use App\Core\Auth;
use App\Core\Flash;

Auth::requirePermission($pdo, 'users.manage');

if (isset($_GET['toggle'])) {
    $tid = (int)$_GET['toggle'];
    if ($tid === Auth::id()) {
        Flash::set('warning', 'You cannot deactivate your own account.');
    } else {
        $pdo->prepare("UPDATE users SET is_active = IF(is_active = 1, 0, 1) WHERE id = ?")->execute([$tid]);
        Flash::set('success', 'User status updated.');
    }
    redirect('index.php');
}

$users = $pdo->query("
    SELECT u.*, r.name AS role_name
    FROM users u
    JOIN roles r ON r.id = u.role_id
    ORDER BY u.id ASC
")->fetchAll();

$pageTitle = page_title('Users & Roles');
include __DIR__ . '/../../includes/header.php';
include __DIR__ . '/../../includes/navbar.php';
?>

<div class="page-head">
    <div>
        <h1 class="page-head__title">Staff Accounts</h1>
        <p class="page-head__sub">Manage store users, roles, and access control</p>
    </div>
    <div class="page-head__actions">
        <a href="roles.php" class="btn btn-outline-secondary">Role Permissions</a>
        <a href="add.php" class="btn btn-primary">Add Staff User</a>
    </div>
</div>

<section class="card" aria-label="Staff users">
    <div class="table-responsive" tabindex="0" role="region" aria-label="Staff users table">
        <table class="table table-stack">
            <thead>
                <tr>
                    <th>ID</th>
                    <th>Full Name</th>
                    <th>Username</th>
                    <th>Role</th>
                    <th>Last Login</th>
                    <th>Status</th>
                    <th>Actions</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($users as $u): ?>
                <tr>
                    <td data-label="ID" class="mono" style="color:var(--muted);">#<?= (int)$u['id'] ?></td>
                    <td data-label="Full Name">
                        <div class="cell-primary"><?= e($u['full_name']) ?></div>
                        <?php if (!empty($u['email'])): ?>
                        <div class="cell-sub"><?= e($u['email']) ?></div>
                        <?php endif; ?>
                    </td>
                    <td data-label="Username" class="mono"><?= e($u['username']) ?></td>
                    <td data-label="Role"><span class="sku-chip"><?= e($u['role_name']) ?></span></td>
                    <td data-label="Last Login" class="mono" style="color:var(--muted);font-size:0.8rem;">
                        <?= $u['last_login'] ? date('d M Y, H:i', strtotime($u['last_login'])) : 'Never' ?>
                    </td>
                    <td data-label="Status"><?= active_badge($u['is_active']) ?></td>
                    <td data-label="Actions">
                        <div class="module-actions">
                            <a href="edit.php?id=<?= (int)$u['id'] ?>" class="btn btn-sm btn-warning">Edit</a>
                            <?php if ((int)$u['id'] !== Auth::id()): ?>
                            <a href="?toggle=<?= (int)$u['id'] ?>" class="btn btn-sm btn-secondary">Toggle</a>
                            <?php endif; ?>
                        </div>
                    </td>
                </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</section>

<?php include __DIR__ . '/../../includes/footer.php'; ?>
