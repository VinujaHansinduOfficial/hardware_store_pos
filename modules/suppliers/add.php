<?php
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/helpers.php';

use App\Core\Auth;
use App\Core\Flash;

Auth::requirePermission($pdo, 'suppliers.manage');

if (is_post()) {
    $pdo->prepare("
        INSERT INTO suppliers (name, phone, email, address, outstanding_balance, credit_limit, payment_terms_days, is_active)
        VALUES (:name, :phone, :email, :address, :outstanding_balance, :credit_limit, :payment_terms_days, 1)
    ")->execute([
        ':name'                => trim($_POST['name']),
        ':phone'               => trim($_POST['phone']),
        ':email'               => trim($_POST['email']),
        ':address'             => trim($_POST['address']),
        ':outstanding_balance' => (float)($_POST['outstanding_balance'] ?? 0),
        ':credit_limit'        => max(0.0, (float)($_POST['credit_limit'] ?? 0)),
        ':payment_terms_days'  => max(0, (int)($_POST['payment_terms_days'] ?? 30)),
    ]);
    Flash::set('success', 'Supplier created.');
    redirect('index.php');
}

$pageTitle = page_title('Add Supplier');
include __DIR__ . '/../../includes/header.php';
include __DIR__ . '/../../includes/navbar.php';
?>

<div class="page-head">
    <div>
        <h1 class="page-head__title">Add Supplier</h1>
        <p class="page-head__sub">Register a wholesale supplier with credit terms and opening payables</p>
    </div>
    <div class="page-head__actions">
        <a href="index.php" class="btn btn-outline-secondary btn-sm">← Back to Suppliers</a>
    </div>
</div>

<div class="card form-card">
    <div class="card-body">
        <form method="post" class="form-grid">
            <div class="span-2">
                <label class="form-label" for="supName">Supplier Name *</label>
                <input id="supName" type="text" name="name" class="form-control" value="<?= e(old('name')) ?>" required autofocus>
            </div>
            <div>
                <label class="form-label" for="supPhone">Phone *</label>
                <input id="supPhone" type="tel" name="phone" class="form-control mono" value="<?= e(old('phone')) ?>" required>
            </div>
            <div>
                <label class="form-label" for="supEmail">Email</label>
                <input id="supEmail" type="email" name="email" class="form-control" value="<?= e(old('email')) ?>">
            </div>
            <div class="span-2">
                <label class="form-label" for="supAddress">Address</label>
                <input id="supAddress" type="text" name="address" class="form-control" value="<?= e(old('address')) ?>">
            </div>
            <div>
                <label class="form-label" for="supBal">Opening Payable (<?= CURRENCY ?>)</label>
                <input id="supBal" type="number" step="0.01" min="0" name="outstanding_balance" class="form-control mono" value="<?= e(old('outstanding_balance', '0.00')) ?>">
            </div>
            <div>
                <label class="form-label" for="supLim">Supplier Credit Limit (<?= CURRENCY ?>)</label>
                <input id="supLim" type="number" step="0.01" min="0" name="credit_limit" class="form-control mono" value="<?= e(old('credit_limit', '0.00')) ?>">
            </div>
            <div>
                <label class="form-label" for="supTerms">Payment Terms (Days)</label>
                <input id="supTerms" type="number" min="0" name="payment_terms_days" class="form-control mono" value="<?= e(old('payment_terms_days', '30')) ?>">
            </div>
            <div class="span-2 form-actions">
                <button type="submit" class="btn btn-primary">Save Supplier</button>
                <a href="index.php" class="btn btn-secondary">Cancel</a>
            </div>
        </form>
    </div>
</div>

<?php include __DIR__ . '/../../includes/footer.php'; ?>
