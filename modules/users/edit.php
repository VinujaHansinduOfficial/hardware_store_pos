<?php
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/helpers.php';

use App\Core\Auth;
use App\Core\Flash;

Auth::requirePermission($pdo, 'users.manage');

$id = (int)($_GET['id'] ?? 0);
$stmt = $pdo->prepare("SELECT * FROM users WHERE id = ?");
$stmt->execute([$id]);
$row = $stmt->fetch();
if (!$row) { die('User not found.'); }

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
    if ($roleId <= 0) $errors[] = 'Role is required.';
    if ($password !== '' && strlen($password) < 6) $errors[] = 'New password must be at least 6 characters.';

    if (empty($errors)) {
        $chk = $pdo->prepare("SELECT id FROM users WHERE username = ? AND id != ?");
        $chk->execute([$username, $id]);
        if ($chk->fetch()) {
            $errors[] = 'Username already exists.';
        } else {
            if ($password !== '') {
                $pdo->prepare("UPDATE users SET role_id=?, full_name=?, username=?, email=?, password_hash=? WHERE id=?")
                    ->execute([$roleId, $fullName, $username, $email ?: null, password_hash($password, PASSWORD_DEFAULT), $id]);
            } else {
                $pdo->prepare("UPDATE users SET role_id=?, full_name=?, username=?, email=? WHERE id=?")
                    ->execute([$roleId, $fullName, $username, $email ?: null, $id]);
            }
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
                <label class="form-label" for="uPass">New Password (leave blank to keep current)</label>
                <input id="uPass" type="password" name="password" class="form-control" minlength="6" placeholder="••••••••">
            </div>
            <div class="span-2 form-actions">
                <button type="submit" class="btn btn-primary">Update User</button>
                <a href="index.php" class="btn btn-secondary">Cancel</a>
            </div>
        </form>
    </div>
</div>

<?php include __DIR__ . '/../../includes/footer.php'; ?>
