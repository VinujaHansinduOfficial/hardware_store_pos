<?php
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/helpers.php';

use App\Core\Auth;
use App\Core\Flash;
use App\Core\TenantScope;
use App\Services\SubscriptionService;

Auth::requirePermission($pdo, 'users.manage');
$tenantId = TenantScope::id($pdo);
$roles = $pdo->query("SELECT * FROM roles ORDER BY id ASC")->fetchAll();
$errors = [];

if (is_post()) {
    $fullName = trim($_POST['full_name'] ?? '');
    $username = trim($_POST['username'] ?? '');
    $email    = trim($_POST['email'] ?? '');
    $roleId   = (int)($_POST['role_id'] ?? 0);
    $password = (string)($_POST['password'] ?? '');

    if ($fullName === '') $errors[] = 'Full name is required.';
    if ($username === '') $errors[] = 'Username is required.';
    if ($roleId <= 0) $errors[] = 'Please select a role.';
    if (strlen($password) < 6) $errors[] = 'Password must be at least 6 characters.';

    if (empty($errors)) {
        try {
            SubscriptionService::assertWithinQuota($pdo, $tenantId, 'users');
        } catch (RuntimeException $e) {
            $errors[] = $e->getMessage();
        }
    }

    if (empty($errors)) {
        $chk = $pdo->prepare("SELECT id FROM users WHERE username = ?");
        $chk->execute([$username]);
        if ($chk->fetch()) {
            $errors[] = 'Username "' . $username . '" is already taken.';
        } else {
            $pdo->prepare("
                INSERT INTO users (tenant_id, role_id, full_name, username, email, password_hash, is_active)
                VALUES (?, ?, ?, ?, ?, ?, 1)
            ")->execute([$tenantId, $roleId, $fullName, $username, $email ?: null, password_hash($password, PASSWORD_DEFAULT)]);
            Flash::set('success', "Staff account '{$username}' created.");
            redirect('index.php');
        }
    }
}

$pageTitle = page_title('Add Staff User');
include __DIR__ . '/../../includes/header.php';
include __DIR__ . '/../../includes/navbar.php';
?>

<div class="page-head">
    <div>
        <h1 class="page-head__title">Add Staff User</h1>
        <p class="page-head__sub">Create a cashier, manager, or inventory clerk login</p>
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
                <input id="uFull" type="text" name="full_name" class="form-control" value="<?= e(old('full_name')) ?>" required autofocus>
            </div>
            <div>
                <label class="form-label" for="uName">Username *</label>
                <input id="uName" type="text" name="username" class="form-control mono" value="<?= e(old('username')) ?>" required>
            </div>
            <div>
                <label class="form-label" for="uEmail">Email</label>
                <input id="uEmail" type="email" name="email" class="form-control" value="<?= e(old('email')) ?>">
            </div>
            <div>
                <label class="form-label" for="uRole">Role *</label>
                <select id="uRole" name="role_id" class="form-select" required>
                    <option value="">— Select Role —</option>
                    <?php foreach ($roles as $r): ?>
                    <option value="<?= (int)$r['id'] ?>" <?= (old('role_id') == $r['id']) ? 'selected' : '' ?>><?= e($r['name']) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="span-2">
                <label class="form-label" for="uPass">Password * (min 6 characters)</label>
                <input id="uPass" type="password" name="password" class="form-control" minlength="6" required>
            </div>
            <div class="span-2 form-actions">
                <button type="submit" class="btn btn-primary">Create User</button>
                <a href="index.php" class="btn btn-secondary">Cancel</a>
            </div>
        </form>
    </div>
</div>

<?php include __DIR__ . '/../../includes/footer.php'; ?>
