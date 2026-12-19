<?php
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/helpers.php';

use App\Core\Auth;
use App\Core\Flash;

Auth::requirePermission($pdo, 'users.manage');

$roles = $pdo->query("SELECT * FROM roles ORDER BY id ASC")->fetchAll();
$perms = $pdo->query("SELECT * FROM permissions ORDER BY module, id")->fetchAll();

if (is_post()) {
    $selected = $_POST['rp'] ?? [];
    $pdo->beginTransaction();
    try {
        foreach ($roles as $role) {
            if ($role['name'] === 'Admin') continue; // Admin always retains full access
            $rid = (int)$role['id'];
            $pdo->prepare("DELETE FROM role_permissions WHERE role_id = ?")->execute([$rid]);
            $ins = $pdo->prepare("INSERT INTO role_permissions (role_id, permission_id) VALUES (?, ?)");
            foreach (($selected[$rid] ?? []) as $pid) {
                $ins->execute([$rid, (int)$pid]);
            }
        }
        $pdo->commit();
        Flash::set('success', 'Role permissions updated successfully.');
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        \App\Core\ErrorHandler::log('ROLE_PERM_ERR', $e->getMessage());
        Flash::set('danger', 'Failed to save permissions. Please try again.');
    }
    redirect('roles.php');
}

$currentMap = [];
foreach ($pdo->query("SELECT role_id, permission_id FROM role_permissions")->fetchAll() as $rp) {
    $currentMap[(int)$rp['role_id']][(int)$rp['permission_id']] = true;
}

$pageTitle = page_title('Role Permissions');
include __DIR__ . '/../../includes/header.php';
include __DIR__ . '/../../includes/navbar.php';
?>

<div class="page-head">
    <div>
        <h1 class="page-head__title">Role Permissions Matrix</h1>
        <p class="page-head__sub">Configure which modules each staff role can access</p>
    </div>
    <div class="page-head__actions">
        <a href="index.php" class="btn btn-outline-secondary btn-sm">← Back to Users</a>
    </div>
</div>

<form method="post">
    <section class="card">
        <div class="table-responsive" tabindex="0" role="region" aria-label="Role permissions matrix">
            <table class="table">
                <thead>
                    <tr>
                        <th>Permission</th>
                        <th>Module</th>
                        <?php foreach ($roles as $role): ?>
                        <th style="text-align:center;"><?= e($role['name']) ?></th>
                        <?php endforeach; ?>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($perms as $p): ?>
                    <tr>
                        <td>
                            <div class="cell-primary"><?= e($p['label']) ?></div>
                            <div class="cell-sub mono"><?= e($p['code']) ?></div>
                        </td>
                        <td><span class="sku-chip"><?= e($p['module']) ?></span></td>
                        <?php foreach ($roles as $role):
                            $isAdmin = ($role['name'] === 'Admin');
                            $checked = $isAdmin || !empty($currentMap[(int)$role['id']][(int)$p['id']]);
                        ?>
                        <td style="text-align:center;">
                            <input type="checkbox"
                                   name="rp[<?= (int)$role['id'] ?>][]"
                                   value="<?= (int)$p['id'] ?>"
                                   <?= $checked ? 'checked' : '' ?>
                                   <?= $isAdmin ? 'disabled' : '' ?>
                                   style="width:17px;height:17px;accent-color:var(--primary);cursor:<?= $isAdmin ? 'not-allowed' : 'pointer' ?>;"
                                   aria-label="<?= e($role['name'] . ' — ' . $p['label']) ?>">
                        </td>
                        <?php endforeach; ?>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <div class="card-body" style="border-block-start:1px solid var(--border);display:flex;justify-content:flex-end;">
            <button type="submit" class="btn btn-primary">Save Permissions</button>
        </div>
    </section>
</form>

<?php include __DIR__ . '/../../includes/footer.php'; ?>
