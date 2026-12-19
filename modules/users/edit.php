<?php
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/helpers.php';

use App\Core\Auth;
use App\Core\Flash;
use App\Core\TenantScope;
use App\Services\AuditService;

Auth::requirePermission($pdo, 'users.manage');
$tenantId = TenantScope::id($pdo);

$id = (int)($_GET['id'] ?? 0);
$row = TenantScope::find($pdo, 'users', $id, $tenantId);
if (!$row) {
    http_response_code(404);
    exit('User not found.');
}

$roles = $pdo->query("SELECT * FROM roles ORDER BY id ASC")->fetchAll();
$brSt = $pdo->prepare("SELECT id, name FROM branches WHERE tenant_id = ? AND is_active = 1 ORDER BY is_default DESC, name ASC");
$brSt->execute([$tenantId]);
$branchesList = $brSt->fetchAll();
$errors = [];

if (is_post()) {
    $fullName   = trim($_POST['full_name'] ?? '');
    $username   = trim($_POST['username'] ?? '');
    $email      = trim($_POST['email'] ?? '');
    $roleId     = (int)($_POST['role_id'] ?? 0);
    $assignedBr = (int)($_POST['assigned_branch_id'] ?? 0) ?: null;
    $password   = (string)($_POST['password'] ?? '');
    $managerPin = trim((string)($_POST['manager_pin'] ?? ''));

    if ($fullName === '') $errors[] = 'Full name is required.';
    if ($username === '') $errors[] = 'Username is required.';
    if ($roleId <= 0) $errors[] = 'Role is required.';
    if ($password !== '' && strlen($password) < 8) $errors[] = 'New password must be at least 8 characters.';
    if ($managerPin !== '' && !preg_match('/^\d{4,6}$/', $managerPin)) $errors[] = 'Manager PIN must be 4 to 6 digits.';

    if (empty($errors)) {
        $chk = $pdo->prepare("SELECT id FROM users WHERE username = ? AND id != ?");
        $chk->execute([$username, $id]);
        if ($chk->fetch()) {
            $errors[] = 'Username already exists.';
        } else {
            $fields = ['role_id=?', 'assigned_branch_id=?', 'full_name=?', 'username=?', 'email=?'];
            $params = [$roleId, $assignedBr, $fullName, $username, $email ?: null];
            if ($password !== '') {
                $fields[] = 'password_hash=?';
                $params[] = password_hash($password, PASSWORD_DEFAULT);
            }
            if ($managerPin !== '') {
                $fields[] = 'manager_pin_hash=?';
                $params[] = password_hash($managerPin, PASSWORD_DEFAULT);
            }
            $params[] = $id;
            $params[] = $tenantId;
            $pdo->prepare("UPDATE users SET " . implode(', ', $fields) . " WHERE id=? AND tenant_id=?")
                ->execute($params);
            AuditService::log($pdo, 'user.update', 'user', $id, [
                'role_id' => $roleId,
                'assigned_branch_id' => $assignedBr,
                'pin_updated' => $managerPin !== '',
            ]);
            Flash::set('success', 'Staff account updated.');
            redirect('index.php');
        }
    }
    $row = array_merge($row, $_POST);
}

$pageTitle = page_title('Edit Staff User');
include __DIR__ . '/../../includes/header.php';
include __DIR__ . '/../../includes/navbar.php';
?>

<div class="page-head">
    <div>
        <h1 class="page-head__title">Edit User <span class="sku-chip">#<?= $id ?></span></h1>
        <p class="page-head__sub">Update role, profile, or reset password</p>
    </div>
    <div class="page-head__actions">
        <a href="index.php" class="btn btn-outline-secondary btn-sm">← Back to Users</a>
    </div>
</div>

<?php if ($errors): ?>
<div class="alert alert-danger" role="alert"><div><?php foreach ($errors as $er) echo '<div>' . e($er) . '</div>'; ?></div></div>
<?php endif; ?>

<div class="card form-card">
    <div class="card-body">
        <form method="post" class="form-grid">
            <div>
                <label class="form-label" for="uFull">Full Name *</label>
                <input id="uFull" type="text" name="full_name" class="form-control" value="<?= e($row['full_name']) ?>" required>
            </div>
            <div>
                <label class="form-label" for="uName">Username *</label>
                <input id="uName" type="text" name="username" class="form-control mono" value="<?= e($row['username']) ?>" required>
            </div>
            <div>
                <label class="form-label" for="uEmail">Email</label>
                <input id="uEmail" type="email" name="email" class="form-control" value="<?= e($row['email'] ?? '') ?>">
            </div>
            <div>
                <label class="form-label" for="uRole">Role *</label>
                <select id="uRole" name="role_id" class="form-select" required>
                    <?php foreach ($roles as $r): ?>
                    <option value="<?= (int)$r['id'] ?>" <?= ((int)$row['role_id'] === (int)$r['id']) ? 'selected' : '' ?>><?= e($r['name']) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="span-2">
                <label class="form-label" for="uBranch">Branch Access Scope</label>
                <select id="uBranch" name="assigned_branch_id" class="form-select">
                    <option value="0">All Branches (HQ / Multi-Branch Access)</option>
                    <?php foreach ($branchesList as $bl): ?>
                    <option value="<?= (int)$bl['id'] ?>" <?= ((int)($row['assigned_branch_id'] ?? 0) === (int)$bl['id']) ? 'selected' : '' ?>>
                        Pinned to Branch: <?= e($bl['name']) ?>
                    </option>
                    <?php endforeach; ?>
                </select>
                <small class="form-hint">Non-Admin staff pinned to a branch can only sell and operate within that branch.</small>
            </div>
            <div>
                <label class="form-label" for="uPass">New Password (leave blank to keep)</label>
                <input id="uPass" type="password" name="password" class="form-control" minlength="8" placeholder="••••••••">
            </div>
            <div>
                <label class="form-label" for="uPin">Manager Override PIN (4-6 digits)</label>
                <input id="uPin" type="password" name="manager_pin" class="form-control mono" inputmode="numeric" pattern="\d{4,6}" maxlength="6" placeholder="<?= !empty($row['manager_pin_hash']) ? '•••• (Configured)' : 'Optional for Admin/Manager' ?>">
                <small class="form-hint">Authorizes POS voids, refunds &amp; discount overrides.</small>
            </div>
            <div class="span-2 form-actions">
                <button type="submit" class="btn btn-primary">Update User</button>
                <a href="index.php" class="btn btn-secondary">Cancel</a>
            </div>
        </form>
    </div>
</div>

<?php include __DIR__ . '/../../includes/footer.php'; ?>
