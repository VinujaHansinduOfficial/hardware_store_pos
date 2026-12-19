<?php
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/helpers.php';

use App\Core\Auth;

Auth::requirePermission($pdo, 'suppliers.manage');

$id = (int)($_GET['id'] ?? 0);
$sup = null;
$orders = [];
$payments = [];

if ($id > 0) {
    $st = $pdo->prepare("SELECT * FROM suppliers WHERE id = ?");
    $st->execute([$id]);
    $sup = $st->fetch();

    if ($sup) {
        $po = $pdo->prepare("SELECT * FROM purchases WHERE supplier_id = ? ORDER BY purchase_date DESC LIMIT 100");
        $po->execute([$id]);
        $orders = $po->fetchAll();

        $sp = $pdo->prepare("SELECT * FROM supplier_payments WHERE supplier_id = ? ORDER BY payment_date DESC LIMIT 100");
        $sp->execute([$id]);
        $payments = $sp->fetchAll();
    }
}

$allSuppliers = $pdo->query("SELECT id, name, phone FROM suppliers ORDER BY name ASC")->fetchAll();
$pageTitle = page_title('Supplier History');
include __DIR__ . '/../../includes/header.php';
include __DIR__ . '/../../includes/navbar.php';
?>

<div class="page-head">
    <div>
        <h1 class="page-head__title"><?= $sup ? e($sup['name']) . ' — Ledger' : 'Supplier History' ?></h1>
        <p class="page-head__sub">View purchase orders, deliveries, and payments for a supplier</p>
    </div>
    <div class="page-head__actions">
        <?php if ($sup): ?>
        <a href="payments.php?supplier_id=<?= (int)$sup['id'] ?>" class="btn btn-primary btn-sm">Pay Supplier</a>
        <?php endif; ?>
        <a href="index.php" class="btn btn-outline-secondary btn-sm">← Suppliers</a>
    </div>
</div>

<section class="card" style="margin-block-end:18px;">
    <div class="card-body">
        <form method="get" style="display:flex;gap:10px;align-items:end;flex-wrap:wrap;">
            <div style="flex:1;max-inline-size:360px;">
                <label class="form-label" for="shSelect">Select Supplier</label>
                <select id="shSelect" name="id" class="form-select" onchange="this.form.submit()">
                    <option value="0">— Choose Supplier —</option>
                    <?php foreach ($allSuppliers as $s): ?>
                    <option value="<?= (int)$s['id'] ?>" <?= $id === (int)$s['id'] ? 'selected' : '' ?>>
                        <?= e($s['name']) ?><?= $s['phone'] ? ' (' . e($s['phone']) . ')' : '' ?>
                    </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <button type="submit" class="btn btn-primary">View Ledger</button>
        </form>
    </div>
</section>

<?php if ($sup): ?>
<section class="kpi-grid">
    <div class="kpi-card kpi-card--danger">
        <div>
            <div class="kpi-card__label">Current Payable</div>
            <div class="kpi-card__value" style="color:<?= $sup['outstanding_balance'] > 0 ? 'var(--danger)' : 'var(--success)' ?>;"><?= format_money($sup['outstanding_balance']) ?></div>
            <div class="kpi-card__meta"><?= e($sup['phone'] ?: 'No phone') ?></div>
        </div>
    </div>
    <div class="kpi-card kpi-card--primary">
        <div>
            <div class="kpi-card__label">Purchase Orders (<?= count($orders) ?>)</div>
            <div class="kpi-card__value"><?= format_money(array_sum(array_column($orders, 'total_amount'))) ?></div>
            <div class="kpi-card__meta">Total ordered value</div>
        </div>
    </div>
    <div class="kpi-card kpi-card--success">
        <div>
            <div class="kpi-card__label">Payments Made (<?= count($payments) ?>)</div>
            <div class="kpi-card__value" style="color:var(--success);"><?= format_money(array_sum(array_column($payments, 'amount'))) ?></div>
            <div class="kpi-card__meta">Logged disbursements</div>
        </div>
    </div>
</section>

<div style="display:grid;grid-template-columns:1.2fr 1fr;gap:18px;align-items:start;">
    <section class="card">
        <div class="card-header"><h2 class="card-header__title">Purchase Orders</h2></div>
        <div class="table-responsive">
            <table class="table">
                <thead><tr><th>PO #</th><th>Date</th><th>Status</th><th style="text-align:end;">Total</th><th></th></tr></thead>
                <tbody>
                    <?php if (empty($orders)): ?>
                    <tr><td colspan="5" style="text-align:center;color:var(--muted);padding:24px;">No purchase orders yet.</td></tr>
                    <?php else: foreach ($orders as $po): ?>
                    <tr>
                        <td class="mono cell-primary"><?= e($po['po_number']) ?></td>
                        <td class="mono" style="color:var(--muted);font-size:0.8rem;"><?= date('d M Y', strtotime($po['purchase_date'])) ?></td>
                        <td><span class="sku-chip"><?= ucfirst(e($po['status'])) ?></span></td>
                        <td class="cell-num cell-primary"><?= format_money($po['total_amount']) ?></td>
                        <td style="text-align:end;"><a href="<?= BASE_URL ?>/modules/purchases/grn.php?po_id=<?= (int)$po['id'] ?>" class="btn btn-sm btn-outline-secondary">GRN</a></td>
                    </tr>
                    <?php endforeach; endif; ?>
                </tbody>
            </table>
        </div>
    </section>

    <section class="card">
        <div class="card-header"><h2 class="card-header__title">Payments</h2></div>
        <div class="table-responsive">
            <table class="table">
                <thead><tr><th>Date</th><th>Method</th><th style="text-align:end;">Amount</th></tr></thead>
                <tbody>
                    <?php if (empty($payments)): ?>
                    <tr><td colspan="3" style="text-align:center;color:var(--muted);padding:24px;">No payments logged.</td></tr>
                    <?php else: foreach ($payments as $p): ?>
                    <tr>
                        <td class="mono" style="color:var(--muted);font-size:0.8rem;"><?= date('d M Y', strtotime($p['payment_date'])) ?></td>
                        <td><span class="sku-chip"><?= e($p['payment_method']) ?></span></td>
                        <td class="cell-num cell-primary"><?= format_money($p['amount']) ?></td>
                    </tr>
                    <?php endforeach; endif; ?>
                </tbody>
            </table>
        </div>
    </section>
</div>
<?php endif; ?>

<?php include __DIR__ . '/../../includes/footer.php'; ?>
