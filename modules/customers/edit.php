<?php
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/helpers.php';

use App\Core\Auth;
use App\Core\Flash;

Auth::requirePermission($pdo, 'customers.manage');

$id = (int)($_GET['id'] ?? 0);
$stmt = $pdo->prepare("SELECT * FROM customers WHERE id = ?");
$stmt->execute([$id]);
$row = $stmt->fetch();
if (!$row) { die('Record not found'); }

if (is_post()) {
    $pdo->prepare("
        UPDATE customers
        SET name = :name, phone = :phone, email = :email, address = :address,
            outstanding_balance = :outstanding_balance, credit_limit = :credit_limit, credit_days = :credit_days
        WHERE id = :id
    ")->execute([
        ':name'                => trim($_POST['name']),
        ':phone'               => trim($_POST['phone']),
        ':email'               => trim($_POST['email']),
        ':address'             => trim($_POST['address']),
        ':outstanding_balance' => (float)($_POST['outstanding_balance'] ?? 0),
        ':credit_limit'        => max(0.0, (float)($_POST['credit_limit'] ?? 0)),
        ':credit_days'         => max(0, (int)($_POST['credit_days'] ?? 30)),
        ':id'                  => $id,
    ]);
    Flash::set('success', 'Customer updated.');
    redirect('index.php');
}

$pageTitle = page_title('Edit Customer');
include __DIR__ . '/../../includes/header.php';
include __DIR__ . '/../../includes/navbar.php';
?>

<div class="page-head">
    <div>
        <h1 class="page-head__title">Edit Customer <span class="sku-chip">#<?= $id ?></span></h1>
        <p class="page-head__sub">Update contact details, balance, or credit limit</p>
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
                <input id="custName" type="text" name="name" class="form-control" value="<?= e($row['name'] ?? '') ?>" required autofocus>
            </div>
            <div>
                <label class="form-label" for="custPhone">Phone *</label>
                <input id="custPhone" type="tel" name="phone" class="form-control mono" value="<?= e($row['phone'] ?? '') ?>" required>
            </div>
            <div>
                <label class="form-label" for="custEmail">Email</label>
                <input id="custEmail" type="email" name="email" class="form-control" value="<?= e($row['email'] ?? '') ?>">
            </div>
            <div class="span-2">
                <label class="form-label" for="custAddress">Address</label>
                <input id="custAddress" type="text" name="address" class="form-control" value="<?= e($row['address'] ?? '') ?>">
            </div>
            <div>
                <label class="form-label" for="custBal">Outstanding Balance (<?= CURRENCY ?>)</label>
                <input id="custBal" type="number" step="0.01" min="0" name="outstanding_balance" class="form-control mono" value="<?= e($row['outstanding_balance'] ?? '0.00') ?>">
            </div>
            <div>
                <label class="form-label" for="custLimit">Credit Limit (<?= CURRENCY ?>)</label>
                <input id="custLimit" type="number" step="0.01" min="0" name="credit_limit" class="form-control mono" value="<?= e($row['credit_limit'] ?? '0.00') ?>">
                <small class="form-hint">0 = unlimited; enforced automatically on POS credit sales.</small>
            </div>
            <div>
                <label class="form-label" for="custDays">Credit Terms (Days)</label>
                <input id="custDays" type="number" min="0" name="credit_days" class="form-control mono" value="<?= e($row['credit_days'] ?? '30') ?>">
            </div>
            <div class="span-2 form-actions">
                <button type="submit" class="btn btn-primary">Update Customer</button>
                <a href="index.php" class="btn btn-secondary">Cancel</a>
            </div>
        </form>
    </div>
</div>

<?php include __DIR__ . '/../../includes/footer.php'; ?>
