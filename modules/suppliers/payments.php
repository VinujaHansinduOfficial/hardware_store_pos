<?php
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/helpers.php';

use App\Core\Auth;
use App\Core\ErrorHandler;
use App\Core\Flash;
use App\Core\TenantScope;

Auth::requirePermission($pdo, 'suppliers.manage');
$tenantId = TenantScope::id($pdo);

$selectedSupId = (int)($_GET['supplier_id'] ?? 0);

if (is_post()) {
    $sid    = (int)($_POST['supplier_id'] ?? 0);
    $amount = (float)($_POST['amount'] ?? 0);
    $method = trim($_POST['payment_method'] ?? 'Bank Transfer');
    $notes  = trim($_POST['notes'] ?? '');

    if ($sid <= 0 || $amount <= 0) {
        Flash::set('danger', 'Select a supplier and enter a payment amount greater than 0.');
    } else {
        $pdo->beginTransaction();
        try {
            TenantScope::assertOwns($pdo, 'suppliers', $sid, $tenantId);
            $pdo->prepare("
                INSERT INTO supplier_payments (tenant_id, supplier_id, amount, payment_method, payment_date, notes)
                VALUES (?, ?, ?, ?, NOW(), ?)
            ")->execute([$tenantId, $sid, $amount, $method, $notes ?: null]);

            $pdo->prepare("
                UPDATE suppliers
                SET outstanding_balance = GREATEST(0, outstanding_balance - ?)
                WHERE id = ? AND tenant_id = ?
            ")->execute([$amount, $sid, $tenantId]);

            $pdo->commit();
            Flash::set('success', 'Supplier payment of ' . format_money($amount) . ' recorded.');
            redirect('payments.php?supplier_id=' . $sid);
        } catch (RuntimeException $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            Flash::set('danger', $e->getMessage());
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            ErrorHandler::log('SUP_PAY_ERR', $e->getMessage());
            Flash::set('danger', 'Unable to record supplier payment. Please try again.');
        }
    }
}

$sSt = $pdo->prepare("SELECT id, name, phone, outstanding_balance FROM suppliers WHERE is_active = 1 AND tenant_id = ? ORDER BY outstanding_balance DESC, name ASC");
$sSt->execute([$tenantId]);
$suppliers = $sSt->fetchAll();

$pSt = $pdo->prepare("
    SELECT sp.*, s.name AS supplier_name
    FROM supplier_payments sp
    JOIN suppliers s ON s.id = sp.supplier_id
    WHERE sp.tenant_id = ?
    ORDER BY sp.payment_date DESC, sp.id DESC
    LIMIT 100
");
$pSt->execute([$tenantId]);
$payments = $pSt->fetchAll();

$pageTitle = page_title('Supplier Payments');
include __DIR__ . '/../../includes/header.php';
include __DIR__ . '/../../includes/navbar.php';
?>

<div class="page-head">
    <div>
        <h1 class="page-head__title">Supplier Payments</h1>
        <p class="page-head__sub">Settle wholesale vendor payables and log payment references</p>
    </div>
    <div class="page-head__actions">
        <a href="outstanding.php" class="btn btn-outline-secondary btn-sm">Outstanding Payables</a>
        <a href="index.php" class="btn btn-outline-secondary btn-sm">← Suppliers</a>
    </div>
</div>

<div style="display:grid;grid-template-columns:360px minmax(0,1fr);gap:18px;align-items:start;">
    <section class="card">
        <div class="card-header"><h2 class="card-header__title">Record Payment</h2></div>
        <div class="card-body">
            <form method="post">
                <div class="mb-3">
                    <label class="form-label" for="spSup">Supplier *</label>
                    <select id="spSup" name="supplier_id" class="form-select" required>
                        <option value="">— Select Supplier —</option>
                        <?php foreach ($suppliers as $s): ?>
                        <option value="<?= (int)$s['id'] ?>" <?= $selectedSupId === (int)$s['id'] ? 'selected' : '' ?>>
                            <?= e($s['name']) ?> (Due: <?= format_money($s['outstanding_balance']) ?>)
                        </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="mb-3">
                    <label class="form-label" for="spAmt">Amount Paid (<?= CURRENCY ?>) *</label>
                    <input id="spAmt" type="number" name="amount" class="form-control mono" min="0.01" step="0.01" required>
                </div>
                <div class="mb-3">
                    <label class="form-label" for="spMethod">Payment Method</label>
                    <select id="spMethod" name="payment_method" class="form-select">
                        <option value="Bank Transfer">Bank Transfer</option>
                        <option value="Cash">Cash</option>
                        <option value="Cheque">Cheque</option>
                        <option value="Card">Card</option>
                    </select>
                </div>
                <div class="mb-3">
                    <label class="form-label" for="spNotes">Notes / Cheque Ref</label>
                    <input id="spNotes" type="text" name="notes" class="form-control" placeholder="Cheque #, bank transfer ref…">
                </div>
                <button type="submit" class="btn btn-primary" style="width:100%;">Record Supplier Payment</button>
            </form>
        </div>
    </section>

    <section class="card">
        <div class="card-header">
            <h2 class="card-header__title">Payment History</h2>
            <span class="toolbar-meta"><?= count($payments) ?> records</span>
        </div>
        <?php if (empty($payments)): ?>
        <div class="empty-state">
            <div class="empty-state__title">No supplier payments recorded yet</div>
            <div class="empty-state__desc">Payments made to suppliers will appear here.</div>
        </div>
        <?php else: ?>
        <div class="table-responsive" tabindex="0" role="region" aria-label="Supplier payments">
            <table class="table table-stack">
                <thead>
                    <tr>
                        <th>Date</th>
                        <th>Supplier</th>
                        <th>Method</th>
                        <th>Notes</th>
                        <th style="text-align:end;">Amount</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($payments as $p): ?>
                    <tr>
                        <td data-label="Date" class="mono" style="color:var(--muted);font-size:0.8rem;"><?= date('d M Y, H:i', strtotime($p['payment_date'])) ?></td>
                        <td data-label="Supplier" class="cell-primary"><?= e($p['supplier_name']) ?></td>
                        <td data-label="Method"><span class="sku-chip"><?= e($p['payment_method']) ?></span></td>
                        <td data-label="Notes"><?= e($p['notes'] ?: '—') ?></td>
                        <td data-label="Amount" class="cell-num cell-primary"><?= format_money($p['amount']) ?></td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php endif; ?>
    </section>
</div>

<?php include __DIR__ . '/../../includes/footer.php'; ?>
