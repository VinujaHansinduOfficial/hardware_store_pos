<?php
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/helpers.php';

use App\Core\Auth;
use App\Core\Flash;

Auth::requirePermission($pdo, 'customers.manage');

if (is_post()) {
    $stmt = $pdo->prepare("
        INSERT INTO customers (name, phone, email, address, outstanding_balance, credit_limit, credit_days, is_active)
        VALUES (:name, :phone, :email, :address, :outstanding_balance, :credit_limit, :credit_days, 1)
    ");
    $stmt->execute([
        ':name'                => trim($_POST['name']),
        ':phone'               => trim($_POST['phone']),
        ':email'               => trim($_POST['email']),
        ':address'             => trim($_POST['address']),
        ':outstanding_balance' => (float)($_POST['outstanding_balance'] ?? 0),
        ':credit_limit'        => max(0.0, (float)($_POST['credit_limit'] ?? 0)),
        ':credit_days'         => max(0, (int)($_POST['credit_days'] ?? 30)),
    ]);
    Flash::set('success', 'Customer created successfully.');
    redirect('index.php');
}

$pageTitle = page_title('Add Customer');
include __DIR__ . '/../../includes/header.php';
include __DIR__ . '/../../includes/navbar.php';
?>

<div class="page-head">
    <div>
        <h1 class="page-head__title">Add Customer</h1>
        <p class="page-head__sub">Create a customer or contractor account with credit limit controls</p>
    </div>
    <div class="page-head__actions">
        <a href="index.php" class="btn btn-outline-secondary btn-sm">← Back to Customers</a>
    </div>
</div>

<div class="card form-card">
    <div class="card-body">
        <form method="post" class="form-grid">
            <div class="span-2">
                <label class="form-label" for="custName">Customer Name *</label>
                <input id="custName" type="text" name="name" class="form-control" value="<?= e(old('name')) ?>" required autofocus>
            </div>
            <div>
                <label class="form-label" for="custPhone">Phone *</label>
                <input id="custPhone" type="tel" name="phone" class="form-control mono" value="<?= e(old('phone')) ?>" required>
            </div>
            <div>
                <label class="form-label" for="custEmail">Email</label>
                <input id="custEmail" type="email" name="email" class="form-control" value="<?= e(old('email')) ?>">
            </div>
            <div class="span-2">
                <label class="form-label" for="custAddress">Address</label>
                <input id="custAddress" type="text" name="address" class="form-control" value="<?= e(old('address')) ?>">
            </div>
            <div>
                <label class="form-label" for="custBal">Opening Balance (<?= CURRENCY ?>)</label>
                <input id="custBal" type="number" step="0.01" min="0" name="outstanding_balance" class="form-control mono" value="<?= e(old('outstanding_balance', '0.00')) ?>">
            </div>
            <div>
                <label class="form-label" for="custLimit">Credit Limit (<?= CURRENCY ?>)</label>
                <input id="custLimit" type="number" step="0.01" min="0" name="credit_limit" class="form-control mono" value="<?= e(old('credit_limit', '0.00')) ?>">
                <small class="form-hint">Set 0 for no cap; POS blocks credit sales exceeding this limit.</small>
            </div>
            <div>
                <label class="form-label" for="custDays">Credit Payment Terms (Days)</label>
                <input id="custDays" type="number" min="0" name="credit_days" class="form-control mono" value="<?= e(old('credit_days', '30')) ?>">
            </div>
            <div class="span-2 form-actions">
                <button type="submit" class="btn btn-primary">Save Customer</button>
                <a href="index.php" class="btn btn-secondary">Cancel</a>
            </div>
        </form>
    </div>
</div>

<?php include __DIR__ . '/../../includes/footer.php'; ?>
