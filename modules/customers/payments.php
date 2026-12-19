<?php
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/helpers.php';

use App\Core\Auth;
use App\Core\ErrorHandler;
use App\Core\Flash;
use App\Core\TenantScope;
use App\Services\CustomerPaymentService;

Auth::requirePermission($pdo, 'customers.manage');
$tenantId = TenantScope::id($pdo);

$selectedCustId = (int)($_GET['customer_id'] ?? 0);

if (is_post()) {
    $cid    = (int)($_POST['customer_id'] ?? 0);
    $amount = (float)($_POST['amount'] ?? 0);
    $method = trim($_POST['payment_method'] ?? 'Cash');
    $notes  = trim($_POST['notes'] ?? '');
    $allocs = [];
    if (!empty($_POST['alloc_sale_id'])) {
        $allocs[(int)$_POST['alloc_sale_id']] = $amount;
    }

    try {
        $res = CustomerPaymentService::recordPayment($pdo, $cid, $amount, $method, $notes, $allocs, Auth::id(), $tenantId);
        Flash::set('success', 'Customer payment of ' . format_money($amount) . ' recorded' . ($res['allocated_count'] > 0 ? " and allocated across {$res['allocated_count']} invoice(s)." : '.'));
        redirect('payments.php?customer_id=' . $cid);
    } catch (RuntimeException $e) {
        Flash::set('danger', $e->getMessage());
    } catch (Throwable $e) {
        ErrorHandler::log('CUST_PAY_ERR', $e->getMessage());
        Flash::set('danger', 'Unable to record payment. Please try again.');
    }
}

$cSt = $pdo->prepare("SELECT id, name, phone, outstanding_balance FROM customers WHERE is_active = 1 AND tenant_id = ? ORDER BY outstanding_balance DESC, name ASC");
$cSt->execute([$tenantId]);
$customers = $cSt->fetchAll();

$pSt = $pdo->prepare("
    SELECT cp.*, c.name AS customer_name, c.phone
    FROM customer_payments cp
    JOIN customers c ON c.id = cp.customer_id
    WHERE cp.tenant_id = ?
    ORDER BY cp.payment_date DESC, cp.id DESC
    LIMIT 100
");
$pSt->execute([$tenantId]);
$payments = $pSt->fetchAll();

$openInvoices = [];
if ($selectedCustId > 0) {
    $oiSt = $pdo->prepare("
        SELECT id, invoice_number, sale_date, net_amount, balance_due
        FROM sales
        WHERE tenant_id = ? AND customer_id = ? AND status = 'outstanding' AND balance_due > 0
        ORDER BY sale_date ASC, id ASC
    ");
    $oiSt->execute([$tenantId, $selectedCustId]);
    $openInvoices = $oiSt->fetchAll();
}

$pageTitle = page_title('Customer Payments');
include __DIR__ . '/../../includes/header.php';
include __DIR__ . '/../../includes/navbar.php';
?>

<div class="page-head">
    <div>
        <h1 class="page-head__title">Customer Payments</h1>
        <p class="page-head__sub">Collect credit account settlements and track payment receipts</p>
    </div>
    <div class="page-head__actions">
        <a href="outstanding.php" class="btn btn-outline-secondary btn-sm">Outstanding Accounts</a>
        <a href="index.php" class="btn btn-outline-secondary btn-sm">← Customers</a>
    </div>
</div>

<div style="display:grid;grid-template-columns:360px minmax(0,1fr);gap:18px;align-items:start;">
    <section class="card">
        <div class="card-header"><h2 class="card-header__title">Record Payment</h2></div>
        <div class="card-body">
            <form method="post">
                <div class="mb-3">
                    <label class="form-label" for="cpCust">Customer *</label>
                    <select id="cpCust" name="customer_id" class="form-select" required onchange="if(this.value) window.location='payments.php?customer_id='+this.value;">
                        <option value="">— Select Customer —</option>
                        <?php foreach ($customers as $c): ?>
                        <option value="<?= (int)$c['id'] ?>" <?= $selectedCustId === (int)$c['id'] ? 'selected' : '' ?>>
                            <?= e($c['name']) ?> (Due: <?= format_money($c['outstanding_balance']) ?>)
                        </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <?php if (!empty($openInvoices)): ?>
                <div class="mb-3">
                    <label class="form-label" for="cpAlloc">Allocate to Invoice</label>
                    <select id="cpAlloc" name="alloc_sale_id" class="form-select">
                        <option value="0">Auto-Allocate FIFO (Oldest Invoices First)</option>
                        <?php foreach ($openInvoices as $oi): ?>
                        <option value="<?= (int)$oi['id'] ?>">
                            <?= e($oi['invoice_number'] ?: ('#' . str_pad((string)$oi['id'], 5, '0', STR_PAD_LEFT))) ?> — Due: <?= format_money($oi['balance_due']) ?> (<?= date('d M', strtotime($oi['sale_date'])) ?>)
                        </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <?php endif; ?>
                <div class="mb-3">
                    <label class="form-label" for="cpAmt">Amount Received (<?= CURRENCY ?>) *</label>
                    <input id="cpAmt" type="number" name="amount" class="form-control mono" min="0.01" step="0.01" required>
                </div>
                <div class="mb-3">
                    <label class="form-label" for="cpMethod">Payment Method</label>
                    <select id="cpMethod" name="payment_method" class="form-select">
                        <option value="Cash">Cash</option>
                        <option value="Card">Card</option>
                        <option value="Bank Transfer">Bank Transfer</option>
                        <option value="Cheque">Cheque</option>
                    </select>
                </div>
                <div class="mb-3">
                    <label class="form-label" for="cpNotes">Notes / Reference</label>
                    <input id="cpNotes" type="text" name="notes" class="form-control" placeholder="Cheque #, bank slip ref…">
                </div>
                <button type="submit" class="btn btn-success" style="width:100%;">Save Payment</button>
            </form>
        </div>
    </section>

    <section class="card">
        <div class="card-header">
            <h2 class="card-header__title">Recent Payments Received</h2>
            <span class="toolbar-meta"><?= count($payments) ?> records</span>
        </div>
        <?php if (empty($payments)): ?>
        <div class="empty-state">
            <div class="empty-state__title">No customer payments yet</div>
            <div class="empty-state__desc">Payments recorded against credit balances appear here.</div>
        </div>
        <?php else: ?>
        <div class="table-responsive" tabindex="0" role="region" aria-label="Customer payments">
            <table class="table table-stack">
                <thead>
                    <tr>
                        <th>Date</th>
                        <th>Customer</th>
                        <th>Method</th>
                        <th>Notes</th>
                        <th style="text-align:end;">Amount</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($payments as $p): ?>
                    <tr>
                        <td data-label="Date" class="mono" style="color:var(--muted);font-size:0.8rem;"><?= date('d M Y, H:i', strtotime($p['payment_date'])) ?></td>
                        <td data-label="Customer" class="cell-primary"><?= e($p['customer_name']) ?></td>
                        <td data-label="Method"><span class="sku-chip"><?= e($p['payment_method']) ?></span></td>
                        <td data-label="Notes"><?= e($p['notes'] ?: '—') ?></td>
                        <td data-label="Amount" class="cell-num" style="color:var(--success);font-weight:700;"><?= format_money($p['amount']) ?></td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php endif; ?>
    </section>
</div>

<?php include __DIR__ . '/../../includes/footer.php'; ?>
