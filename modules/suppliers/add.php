<?php
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/helpers.php';

if (is_post()) {
    $stmt = $pdo->prepare("INSERT INTO suppliers (name, phone, email, address, outstanding_balance, is_active) VALUES (:name, :phone, :email, :address, :outstanding_balance, 1)");
    $stmt->execute([
        ':name'                => trim($_POST['name']),
        ':phone'               => trim($_POST['phone']),
        ':email'               => trim($_POST['email']),
        ':address'             => trim($_POST['address']),
        ':outstanding_balance' => (float)($_POST['outstanding_balance'] ?? 0),
    ]);
    redirect('index.php');
}

$pageTitle = page_title('Add Supplier');
include __DIR__ . '/../../includes/header.php';
include __DIR__ . '/../../includes/navbar.php';
?>

<div class="page-head">
    <div>
        <h1 class="page-head__title">Add Supplier</h1>
        <p class="page-head__sub">Register a wholesale supplier or distributor</p>
    </div>
    <div class="page-head__actions">
        <a href="index.php" class="btn btn-outline-secondary btn-sm">← Back to Suppliers</a>
    </div>
</div>

<div class="card form-card">
    <div class="card-body">
        <form method="post" class="form-grid">
            <div class="span-2">
                <label class="form-label" for="supName">Supplier Name <span style="color:var(--danger)">*</span></label>
                <input id="supName" type="text" name="name" class="form-control" value="<?= e(old('name')) ?>" required autofocus>
            </div>
            <div>
                <label class="form-label" for="supPhone">Phone <span style="color:var(--danger)">*</span></label>
                <input id="supPhone" type="tel" name="phone" class="form-control mono" value="<?= e(old('phone')) ?>" required>
            </div>
            <div>
                <label class="form-label" for="supEmail">Email <span style="color:var(--danger)">*</span></label>
                <input id="supEmail" type="email" name="email" class="form-control" value="<?= e(old('email')) ?>" required>
            </div>
            <div class="span-2">
                <label class="form-label" for="supAddress">Address <span style="color:var(--danger)">*</span></label>
                <input id="supAddress" type="text" name="address" class="form-control" value="<?= e(old('address')) ?>" required>
            </div>
            <div>
                <label class="form-label" for="supBal">Opening Balance (<?= CURRENCY ?>) <span style="color:var(--danger)">*</span></label>
                <input id="supBal" type="number" step="0.01" min="0" name="outstanding_balance" class="form-control mono" value="<?= e(old('outstanding_balance', '0.00')) ?>" required>
            </div>
            <div class="span-2 form-actions">
                <button type="submit" class="btn btn-primary">Save Supplier</button>
                <a href="index.php" class="btn btn-secondary">Cancel</a>
            </div>
        </form>
    </div>
</div>

<?php include __DIR__ . '/../../includes/footer.php'; ?>
