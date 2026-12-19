<?php
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/helpers.php';

use App\Core\Auth;
use App\Core\Flash;
use App\Services\AuditService;

Auth::requireLogin();
$u = Auth::user();
$errors = [];

if (is_post()) {
    $newPass = (string)($_POST['new_password'] ?? '');
    $confirm = (string)($_POST['confirm_password'] ?? '');
    $pin     = trim((string)($_POST['manager_pin'] ?? ''));

    if (strlen($newPass) < 8) {
        $errors[] = 'New password must be at least 8 characters.';
    }
    if ($newPass !== $confirm) {
        $errors[] = 'Password confirmation does not match.';
    }
    if ($pin !== '' && !preg_match('/^\d{4,6}$/', $pin)) {
        $errors[] = 'Manager approval PIN must be 4 to 6 digits.';
    }

    if (empty($errors)) {
        $hash = password_hash($newPass, PASSWORD_DEFAULT);
        if ($pin !== '' && in_array($u['role_name'], ['Admin', 'Manager'], true)) {
            $pdo->prepare("UPDATE users SET password_hash = ?, must_change_password = 0, manager_pin_hash = ? WHERE id = ?")
                ->execute([$hash, password_hash($pin, PASSWORD_DEFAULT), Auth::id()]);
        } else {
            $pdo->prepare("UPDATE users SET password_hash = ?, must_change_password = 0 WHERE id = ?")
                ->execute([$hash, Auth::id()]);
        }
        $_SESSION['auth_user']['must_change_password'] = 0;
        AuditService::log($pdo, 'password.changed', 'user', Auth::id());
        Flash::set('success', 'Password updated successfully.');
        redirect(BASE_URL . '/modules/dashboard/index.php');
    }
}

$pageTitle = page_title('Change Password & PIN');
include __DIR__ . '/../../includes/header.php';
include __DIR__ . '/../../includes/navbar.php';
?>

<div class="page-head">
    <div>
        <h1 class="page-head__title">Security &amp; Password</h1>
        <p class="page-head__sub">Update your account password<?= in_array($u['role_name'], ['Admin', 'Manager'], true) ? ' and Manager Override PIN' : '' ?></p>
    </div>
</div>

<?php if ($errors): ?>
<div class="alert alert-danger"><div><?php foreach ($errors as $er) echo '<div>' . e($er) . '</div>'; ?></div></div>
<?php endif; ?>

<div class="card form-card">
    <div class="card-body">
        <form method="post" class="form-grid">
            <?= csrf_field() ?>
            <div>
                <label class="form-label" for="np">New Password * (8+ characters)</label>
                <input id="np" type="password" name="new_password" class="form-control" minlength="8" required autofocus>
            </div>
            <div>
                <label class="form-label" for="cp">Confirm New Password *</label>
                <input id="cp" type="password" name="confirm_password" class="form-control" minlength="8" required>
            </div>
            <?php if (in_array($u['role_name'], ['Admin', 'Manager'], true)): ?>
            <div class="span-2">
                <label class="form-label" for="mpin">Manager Override PIN (4–6 digits, optional)</label>
                <input id="mpin" type="password" name="manager_pin" class="form-control mono" inputmode="numeric" pattern="\d{4,6}" placeholder="e.g. 4829">
                <small class="form-hint">Used to approve sale voids, refunds, and discount cap overrides at the POS counter.</small>
            </div>
            <?php endif; ?>
            <div class="span-2 form-actions">
                <button type="submit" class="btn btn-primary">Save Security Settings</button>
            </div>
        </form>
    </div>
</div>

<?php include __DIR__ . '/../../includes/footer.php'; ?>
