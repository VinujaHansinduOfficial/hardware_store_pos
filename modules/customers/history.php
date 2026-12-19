<?php
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/helpers.php';

use App\Core\Auth;

Auth::requirePermission($pdo, 'customers.manage');

$id = (int)($_GET['id'] ?? 0);
$cust = null;
$sales = [];
$payments = [];

if ($id > 0) {
    $st = $pdo->prepare("SELECT * FROM customers WHERE id = ?");
    $st->execute([$id]);
    $cust = $st->fetch();

    if ($cust) {
        $s = $pdo->prepare("SELECT * FROM sales WHERE customer_id = ? ORDER BY sale_date DESC LIMIT 100");
        $s->execute([$id]);
        $sales = $s->fetchAll();

        $p = $pdo->prepare("SELECT * FROM customer_payments WHERE customer_id = ? ORDER BY payment_date DESC LIMIT 100");
        $p->execute([$id]);
        $payments = $p->fetchAll();
    }
}

$allCustomers = $pdo->query("SELECT id, name, phone FROM customers ORDER BY name ASC")->fetchAll();
$pageTitle = page_title('Customer History');
include __DIR__ . '/../../includes/header.php';
include __DIR__ . '/../../includes/navbar.php';
?>

<div class="page-head">
    <div>
        <h1 class="page-head__title"><?= $cust ? e($cust['name']) . ' — Ledger' : 'Customer History' ?></h1>
        <p class="page-head__sub">View invoice history and payment settlements for a customer account</p>
    </div>
    <div class="page-head__actions">
        <?php if ($cust): ?>
        <a href="payments.php?customer_id=<?= (int)$cust['id'] ?>" class="btn btn-success btn-sm">Collect Payment</a>
        <?php endif; ?>
        <a href="index.php" class="btn btn-outline-secondary btn-sm">← Customers</a>
    </div>
</div>

<section class="card" style="margin-block-end:18px;">
    <div class="card-body">
        <form method="get" style="display:flex;gap:10px;align-items:end;flex-wrap:wrap;">
            <div style="flex:1;max-inline-size:360px;">
                <label class="form-label" for="chSelect">Select Customer</label>
                <select id="chSelect" name="id" class="form-select" onchange="this.form.submit()">
                    <option value="0">— Choose Customer —</option>
                    <?php foreach ($allCustomers as $c): ?>
                    <option value="<?= (int)$c['id'] ?>" <?= $id === (int)$c['id'] ? 'selected' : '' ?>>
                        <?= e($c['name']) ?><?= $c['phone'] ? ' (' . e($c['phone']) . ')' : '' ?>
                    </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <button type="submit" class="btn btn-primary">View Ledger</button>
        </form>
    </div>
</section>

<?php if ($cust): ?>
<section class="kpi-grid">
    <div class="kpi-card kpi-card--danger">
        <div>
            <div class="kpi-card__label">Current Outstanding</div>
            <div class="kpi-card__value" style="color:<?= $cust['outstanding_balance'] > 0 ? 'var(--danger)' : 'var(--success)' ?>;"><?= format_money($cust['outstanding_balance']) ?></div>
            <div class="kpi-card__meta"><?= e($cust['phone'] ?: 'No phone') ?></div>
        </div>
    </div>
    <div class="kpi-card kpi-card--primary">
        <div>
            <div class="kpi-card__label">Total Billed (<?= count($sales) ?>)</div>
            <div class="kpi-card__value"><?= format_money(array_sum(array_column($sales, 'net_amount'))) ?></div>
            <div class="kpi-card__meta">Recorded invoices</div>
        </div>
    </div>
    <div class="kpi-card kpi-card--success">
        <div>
            <div class="kpi-card__label">Payments Logged (<?= count($payments) ?>)</div>
            <div class="kpi-card__value" style="color:var(--success);"><?= format_money(array_sum(array_column($payments, 'amount'))) ?></div>
            <div class="kpi-card__meta">Credit settlements</div>
        </div>
    </div>
</section>

<div style="display:grid;grid-template-columns:1.2fr 1fr;gap:18px;align-items:start;">
    <section class="card">
        <div class="card-header"><h2 class="card-header__title">Invoices</h2></div>
        <div class="table-responsive">
            <table class="table">
                <thead><tr><th>Sale #</th><th>Date</th><th>Status</th><th style="text-align:end;">Total</th><th></th></tr></thead>
                <tbody>
                    <?php if (empty($sales)): ?>
                    <tr><td colspan="5" style="text-align:center;color:var(--muted);padding:24px;">No invoices yet.</td></tr>
                    <?php else: foreach ($sales as $s): ?>
                    <tr>
                        <td class="mono cell-primary">#<?= str_pad((string)$s['id'], 5, '0', STR_PAD_LEFT) ?></td>
                        <td class="mono" style="color:var(--muted);font-size:0.8rem;"><?= date('d M Y', strtotime($s['sale_date'])) ?></td>
                        <td><span class="sku-chip"><?= ucfirst(e($s['status'])) ?></span></td>
                        <td class="cell-num cell-primary"><?= format_money($s['net_amount']) ?></td>
                        <td style="text-align:end;"><a href="<?= BASE_URL ?>/modules/sales/receipt.php?sale_id=<?= (int)$s['id'] ?>" class="btn btn-sm btn-outline-secondary">Receipt</a></td>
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
                        <td class="cell-num" style="color:var(--success);font-weight:700;"><?= format_money($p['amount']) ?></td>
                    </tr>
                    <?php endforeach; endif; ?>
                </tbody>
            </table>
        </div>
    </section>
</div>
<?php endif; ?>

<?php include __DIR__ . '/../../includes/footer.php'; ?>
