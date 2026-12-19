<?php
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/helpers.php';

use App\Core\Auth;
use App\Core\ErrorHandler;
use App\Core\Flash;
use App\Services\AuditService;

Auth::requirePermission($pdo, 'users.manage');

$roles = $pdo->query("SELECT * FROM roles ORDER BY id ASC")->fetchAll();
$perms = $pdo->query("SELECT * FROM permissions ORDER BY module, id")->fetchAll();

if (is_post()) {
    $formAction = $_POST['form_action'] ?? 'save_matrix';

    // Create a new custom role (optionally cloning an existing role's permissions)
    if ($formAction === 'create_role') {
        $roleName = trim((string)($_POST['role_name'] ?? ''));
        $roleDesc = trim((string)($_POST['role_description'] ?? ''));
        $maxDisc  = max(0.0, min(100.0, (float)($_POST['max_discount_pct'] ?? 10)));
        $cloneId  = (int)($_POST['clone_role_id'] ?? 0);

        if ($roleName === '') {
            Flash::set('danger', 'Role name is required.');
            redirect('roles.php');
        }

        $pdo->beginTransaction();
        try {
            $pdo->prepare("INSERT INTO roles (name, description, max_discount_pct) VALUES (?, ?, ?)")
                ->execute([$roleName, $roleDesc ?: null, $maxDisc]);
            $newRoleId = (int)$pdo->lastInsertId();

            if ($cloneId > 0) {
                $pdo->prepare("
                    INSERT IGNORE INTO role_permissions (role_id, permission_id)
                    SELECT ?, permission_id FROM role_permissions WHERE role_id = ?
                ")->execute([$newRoleId, $cloneId]);
            }

            AuditService::log($pdo, 'role.create', 'role', $newRoleId, [
                'name' => $roleName,
                'max_discount_pct' => $maxDisc,
                'cloned_from' => $cloneId ?: null,
            ]);
            $pdo->commit();
            Flash::set('success', "Custom role '{$roleName}' created.");
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            ErrorHandler::log('ROLE_CREATE_ERR', $e->getMessage());
            Flash::set('danger', 'Unable to create role (name may already exist).');
        }
        redirect('roles.php');
    }

    // Save matrix permissions + per-role max discount caps
    $selected = $_POST['rp'] ?? [];
    $discCaps = $_POST['max_disc'] ?? [];

    $pdo->beginTransaction();
    try {
        foreach ($roles as $role) {
            if ($role['name'] === 'Admin') continue; // Admin always retains full access & 100% cap
            $rid = (int)$role['id'];
            $cap = isset($discCaps[$rid]) ? max(0.0, min(100.0, (float)$discCaps[$rid])) : (float)$role['max_discount_pct'];

            $pdo->prepare("UPDATE roles SET max_discount_pct = ? WHERE id = ?")->execute([$cap, $rid]);
            $pdo->prepare("DELETE FROM role_permissions WHERE role_id = ?")->execute([$rid]);
            $ins = $pdo->prepare("INSERT INTO role_permissions (role_id, permission_id) VALUES (?, ?)");
            foreach (($selected[$rid] ?? []) as $pid) {
                $ins->execute([$rid, (int)$pid]);
            }
        }
        AuditService::log($pdo, 'role.permissions_update', 'role', null, ['roles_updated' => count($roles) - 1]);
        $pdo->commit();
        Flash::set('success', 'Role permissions and POS discount caps updated successfully.');
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        ErrorHandler::log('ROLE_PERM_ERR', $e->getMessage());
        Flash::set('danger', 'Failed to save permissions. Please try again.');
    }
    redirect('roles.php');
}

$currentMap = [];
foreach ($pdo->query("SELECT role_id, permission_id FROM role_permissions")->fetchAll() as $rp) {
    $currentMap[(int)$rp['role_id']][(int)$rp['permission_id']] = true;
}

$pageTitle = page_title('Advanced Roles & Permissions');
include __DIR__ . '/../../includes/header.php';
include __DIR__ . '/../../includes/navbar.php';
?>

<div class="page-head">
    <div>
        <h1 class="page-head__title">Advanced Roles &amp; Permissions</h1>
        <p class="page-head__sub">Create custom enterprise roles, configure granular module access, and enforce per-role POS discount limits</p>
    </div>
    <div class="page-head__actions">
        <a href="index.php" class="btn btn-outline-secondary btn-sm">← Back to Users</a>
    </div>
</div>

<!-- Create Custom Role -->
<section class="card" style="margin-block-end:18px;">
    <div class="card-header"><h2 class="card-header__title">Create Custom Role</h2></div>
    <div class="card-body">
        <form method="post" style="display:grid;grid-template-columns:1.2fr 1.4fr 130px 1fr auto;gap:10px;align-items:end;">
            <?= csrf_field() ?>
            <input type="hidden" name="form_action" value="create_role">
            <div>
                <label class="form-label" for="rnName">Role Name *</label>
                <input id="rnName" type="text" name="role_name" class="form-control" required placeholder="e.g. Branch Supervisor, Accountant">
            </div>
            <div>
                <label class="form-label" for="rnDesc">Description</label>
                <input id="rnDesc" type="text" name="role_description" class="form-control" placeholder="Short scope summary">
            </div>
            <div>
                <label class="form-label" for="rnDisc">Max Disc. %</label>
                <input id="rnDisc" type="number" name="max_discount_pct" class="form-control mono" min="0" max="100" step="0.5" value="10">
            </div>
            <div>
                <label class="form-label" for="rnClone">Clone Permissions From</label>
                <select id="rnClone" name="clone_role_id" class="form-select">
                    <option value="0">— Start Blank —</option>
                    <?php foreach ($roles as $r): ?>
                    <option value="<?= (int)$r['id'] ?>"><?= e($r['name']) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <button type="submit" class="btn btn-dark">+ Add Role</button>
        </form>
    </div>
</section>

<!-- Granular Permissions Matrix -->
<form method="post">
    <?= csrf_field() ?>
    <input type="hidden" name="form_action" value="save_matrix">
    <section class="card">
        <div class="card-header">
            <h2 class="card-header__title">Permissions &amp; Discount Caps Matrix</h2>
            <span class="toolbar-meta"><?= count($roles) ?> roles &middot; <?= count($perms) ?> permissions</span>
        </div>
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
                    <!-- Per-Role Max POS Discount Cap Row -->
                    <tr style="background:var(--surface-subtle);">
                        <td colspan="2">
                            <div class="cell-primary">Max POS Discount (%) Without Manager PIN</div>
                            <div class="cell-sub">Discounts exceeding this percentage require Manager PIN override at checkout</div>
                        </td>
                        <?php foreach ($roles as $role):
                            $isAdmin = ($role['name'] === 'Admin');
                        ?>
                        <td style="text-align:center;">
                            <input type="number"
                                   name="max_disc[<?= (int)$role['id'] ?>]"
                                   class="form-control mono"
                                   style="width:74px;margin:0 auto;text-align:center;height:30px;padding:2px 6px;"
                                   min="0" max="100" step="0.5"
                                   value="<?= $isAdmin ? '100' : format_qty($role['max_discount_pct'] ?? 10) ?>"
                                   <?= $isAdmin ? 'disabled' : '' ?>>
                        </td>
                        <?php endforeach; ?>
                    </tr>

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
            <button type="submit" class="btn btn-primary">Save Permissions &amp; Discount Caps</button>
        </div>
    </section>
</form>

<?php include __DIR__ . '/../../includes/footer.php'; ?>
