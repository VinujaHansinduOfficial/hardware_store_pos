<?php
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/helpers.php';

use App\Core\Auth;
use App\Core\Flash;
use App\Core\TenantScope;
use App\Services\AuditService;

Auth::requirePermission($pdo, 'expenses.manage');
$tenantId = TenantScope::id($pdo);
$canApproveExpense = Auth::can($pdo, 'expenses.approve');

if (is_post() && ($_POST['form_action'] ?? '') === 'approve_expense') {
    Auth::requirePermission($pdo, 'expenses.approve');
    $eid = (int)($_POST['id'] ?? 0);
    $decision = ($_POST['decision'] ?? '') === 'rejected' ? 'rejected' : 'approved';
    $st = $pdo->prepare("UPDATE expenses SET approval_status = ?, approved_by = ?, approved_at = NOW() WHERE id = ? AND tenant_id = ? AND approval_status = 'pending'");
    $st->execute([$decision, Auth::id(), $eid, $tenantId]);
    if ($st->rowCount() > 0) {
        AuditService::log($pdo, 'expense.' . $decision, 'expense', $eid);
        Flash::set('success', "Expense #{$eid} marked {$decision}.");
    }
    redirect('index.php');
}

if (is_post() && ($_POST['form_action'] ?? '') === 'delete_expense') {
    $delId = (int)($_POST['id'] ?? 0);
    $chk = $pdo->prepare("SELECT approval_status FROM expenses WHERE id = ? AND tenant_id = ?");
    $chk->execute([$delId, $tenantId]);
    $statusRow = $chk->fetchColumn();
    if ($statusRow === 'approved') {
        Flash::set('danger', 'Approved expenses are immutable and cannot be deleted. Record a reversing entry instead.');
    } else {
        $st = $pdo->prepare("DELETE FROM expenses WHERE id = ? AND tenant_id = ? AND approval_status <> 'approved'");
        $st->execute([$delId, $tenantId]);
        if ($st->rowCount() > 0) {
            AuditService::log($pdo, 'expense.delete', 'expense', $delId);
            Flash::set('info', 'Pending/rejected expense entry removed.');
        }
    }
    redirect('index.php');
}

if (is_post()) {
    if (($_POST['form_action'] ?? '') === 'add_category') {
        $catName = trim($_POST['new_category'] ?? '');
        if ($catName !== '') {
            $pdo->prepare("INSERT IGNORE INTO expense_categories (tenant_id, name, is_active) VALUES (?, ?, 1)")->execute([$tenantId, $catName]);
            Flash::set('success', "Expense category '{$catName}' added.");
        }
        redirect('index.php');
    }

    $catId  = (int)($_POST['category_id'] ?? 0);
    $date   = $_POST['expense_date'] ?? date('Y-m-d');
    $amount = (float)($_POST['amount'] ?? 0);
    $method = trim($_POST['payment_method'] ?? 'Cash');
    $ref    = trim($_POST['reference_no'] ?? '');
    $desc   = trim($_POST['description'] ?? '');

    if ($catId <= 0 || $amount <= 0 || $desc === '') {
        Flash::set('danger', 'Category, description, and a positive amount are required.');
    } else {
        $initApproval = $canApproveExpense ? 'approved' : 'pending';
        $pdo->prepare("
            INSERT INTO expenses (tenant_id, category_id, expense_date, amount, payment_method, reference_no, description, user_id, approval_status, approved_by, approved_at)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
        ")->execute([
            $tenantId, $catId, $date, $amount, $method, $ref ?: null, $desc, Auth::id(),
            $initApproval, $canApproveExpense ? Auth::id() : null, $canApproveExpense ? date('Y-m-d H:i:s') : null,
        ]);
        Flash::set('success', 'Expense of ' . format_money($amount) . ($initApproval === 'pending' ? ' submitted for approval.' : ' recorded and approved.'));
    }
    redirect('index.php');
}

$month = $_GET['month'] ?? date('Y-m');
if (!preg_match('/^\d{4}-\d{2}$/', $month)) $month = date('Y-m');

$catStmt = $pdo->prepare("SELECT * FROM expense_categories WHERE is_active = 1 AND tenant_id = ? ORDER BY name ASC");
$catStmt->execute([$tenantId]);
$categories = $catStmt->fetchAll();

$stmt = $pdo->prepare("
    SELECT e.*, ec.name AS category_name, u.full_name AS staff_name
    FROM expenses e
    JOIN expense_categories ec ON ec.id = e.category_id
    LEFT JOIN users u ON u.id = e.user_id
    WHERE e.tenant_id = ? AND DATE_FORMAT(e.expense_date, '%Y-%m') = ?
    ORDER BY e.expense_date DESC, e.id DESC
");
$stmt->execute([$tenantId, $month]);
$expenses = $stmt->fetchAll();

$monthTotal = array_sum(array_column($expenses, 'amount'));
$cashTotal  = array_sum(array_map(fn($e) => strtolower($e['payment_method']) === 'cash' ? (float)$e['amount'] : 0, $expenses));

$byCat = [];
foreach ($expenses as $ex) {
    $c = $ex['category_name'];
    $byCat[$c] = ($byCat[$c] ?? 0) + (float)$ex['amount'];
}
arsort($byCat);

$pageTitle = page_title('Expenses & Cash Management');
include __DIR__ . '/../../includes/header.php';
include __DIR__ . '/../../includes/navbar.php';
?>
<script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.4/dist/chart.umd.min.js"></script>

<div class="page-head">
    <div>
        <h1 class="page-head__title">Operating Expenses</h1>
        <p class="page-head__sub">Track store rent, utilities, wages, delivery fuel, and daily cash outflows</p>
    </div>
    <div class="page-head__actions">
        <a href="cashbook.php" class="btn btn-outline-secondary btn-sm">Cashbook &amp; Petty Cash</a>
        <a href="<?= BASE_URL ?>/modules/sales/closing_report.php" class="btn btn-outline-secondary btn-sm">Daily Cash Closing</a>
        <a href="<?= BASE_URL ?>/modules/reports/profit_loss.php" class="btn btn-dark btn-sm">Profit &amp; Loss</a>
    </div>
</div>

<section class="kpi-grid">
    <div class="kpi-card kpi-card--danger">
        <div>
            <div class="kpi-card__label">Expenses (<?= date('M Y', strtotime($month . '-01')) ?>)</div>
            <div class="kpi-card__value" style="color:var(--danger);"><?= format_money($monthTotal) ?></div>
            <div class="kpi-card__meta"><?= count($expenses) ?> voucher<?= count($expenses) === 1 ? '' : 's' ?></div>
        </div>
    </div>
    <div class="kpi-card kpi-card--warning">
        <div>
            <div class="kpi-card__label">Paid from Cash Drawer</div>
            <div class="kpi-card__value"><?= format_money($cashTotal) ?></div>
            <div class="kpi-card__meta">Auto-deducted in Daily Cash Closing</div>
        </div>
    </div>
    <div class="kpi-card kpi-card--info">
        <div>
            <div class="kpi-card__label">Bank / Card Paid</div>
            <div class="kpi-card__value"><?= format_money(max(0, $monthTotal - $cashTotal)) ?></div>
            <div class="kpi-card__meta">Non-drawer operating payments</div>
        </div>
    </div>
</section>

<div style="display:grid;grid-template-columns:360px minmax(0,1fr);gap:18px;align-items:start;">
    <!-- Record Expense Form -->
    <div style="display:flex;flex-direction:column;gap:16px;">
        <section class="card">
            <div class="card-header"><h2 class="card-header__title">Record Expense</h2></div>
            <div class="card-body">
                <form method="post">
                    <?= csrf_field() ?>
                    <div class="mb-3">
                        <label class="form-label" for="exCat">Category *</label>
                        <select id="exCat" name="category_id" class="form-select" required>
                            <option value="">— Select Category —</option>
                            <?php foreach ($categories as $c): ?>
                            <option value="<?= (int)$c['id'] ?>"><?= e($c['name']) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="mb-3">
                        <label class="form-label" for="exDate">Date *</label>
                        <input id="exDate" type="date" name="expense_date" class="form-control" value="<?= date('Y-m-d') ?>" required>
                    </div>
                    <div class="mb-3">
                        <label class="form-label" for="exAmt">Amount (<?= CURRENCY ?>) *</label>
                        <input id="exAmt" type="number" name="amount" class="form-control mono" min="0.01" step="0.01" required>
                    </div>
                    <div class="mb-3">
                        <label class="form-label" for="exPay">Payment Source</label>
                        <select id="exPay" name="payment_method" class="form-select">
                            <option value="Cash">Cash (Cash Drawer)</option>
                            <option value="Bank Transfer">Bank Transfer</option>
                            <option value="Card">Card</option>
                            <option value="Cheque">Cheque</option>
                        </select>
                    </div>
                    <div class="mb-3">
                        <label class="form-label" for="exRef">Receipt / Voucher #</label>
                        <input id="exRef" type="text" name="reference_no" class="form-control mono" placeholder="Optional bill ref">
                    </div>
                    <div class="mb-3">
                        <label class="form-label" for="exDesc">Description *</label>
                        <input id="exDesc" type="text" name="description" class="form-control" required placeholder="e.g. Monthly electricity bill">
                    </div>
                    <button type="submit" class="btn btn-primary" style="width:100%;">Save Expense</button>
                </form>
            </div>
        </section>

        <!-- Quick Category Add -->
        <section class="card">
            <div class="card-header"><h2 class="card-header__title">Add Expense Category</h2></div>
            <div class="card-body">
                <form method="post" style="display:flex;gap:8px;">
                    <?= csrf_field() ?>
                    <input type="hidden" name="form_action" value="add_category">
                    <input type="text" name="new_category" class="form-control" placeholder="e.g. Security, Fuel" required>
                    <button type="submit" class="btn btn-secondary">Add</button>
                </form>
            </div>
        </section>
    </div>

    <!-- Expense Breakdown Chart + Table -->
    <div style="display:flex;flex-direction:column;gap:16px;">
        <?php if (!empty($byCat)): ?>
        <section class="card">
            <div class="card-header">
                <h2 class="card-header__title">Expenses by Category</h2>
                <form method="get" style="display:flex;gap:6px;align-items:center;">
                    <input type="month" name="month" value="<?= e($month) ?>" class="form-control" style="height:32px;width:auto;" onchange="this.form.submit()">
                </form>
            </div>
            <div class="card-body" style="height:220px;">
                <canvas id="expCatChart"></canvas>
            </div>
        </section>
        <?php endif; ?>

        <section class="card">
            <div class="card-header">
                <h2 class="card-header__title">Expense Ledger — <?= date('F Y', strtotime($month . '-01')) ?></h2>
                <form method="get" style="display:flex;gap:6px;align-items:center;">
                    <input type="month" name="month" value="<?= e($month) ?>" class="form-control" style="height:32px;width:auto;" onchange="this.form.submit()">
                </form>
            </div>
            <?php if (empty($expenses)): ?>
            <div class="empty-state">
                <div class="empty-state__title">No expenses recorded for <?= date('F Y', strtotime($month . '-01')) ?></div>
                <div class="empty-state__desc">Use the form on the left to log operating expenses.</div>
            </div>
            <?php else: ?>
            <div class="table-responsive" tabindex="0" role="region" aria-label="Expenses table">
                <table class="table table-stack">
                    <thead>
                        <tr>
                            <th>Date</th>
                            <th>Category</th>
                            <th>Description</th>
                            <th>Source</th>
                            <th>Approval</th>
                            <th style="text-align:end;">Amount</th>
                            <th></th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($expenses as $e):
                            $apSt = $e['approval_status'] ?? 'approved';
                            $apCls = $apSt === 'approved' ? 'status-badge--success' : ($apSt === 'rejected' ? 'status-badge--danger' : 'status-badge--warning');
                        ?>
                        <tr>
                            <td data-label="Date" class="mono" style="color:var(--muted);"><?= date('d M Y', strtotime($e['expense_date'])) ?></td>
                            <td data-label="Category"><span class="sku-chip"><?= e($e['category_name']) ?></span></td>
                            <td data-label="Description">
                                <div class="cell-primary"><?= e($e['description']) ?></div>
                                <?php if ($e['reference_no']): ?><div class="cell-sub mono">Ref: <?= e($e['reference_no']) ?></div><?php endif; ?>
                            </td>
                            <td data-label="Source"><?= e($e['payment_method']) ?></td>
                            <td data-label="Approval"><span class="status-badge <?= $apCls ?>"><?= ucfirst(e($apSt)) ?></span></td>
                            <td data-label="Amount" class="cell-num" style="color:var(--danger);font-weight:700;"><?= format_money($e['amount']) ?></td>
                            <td style="text-align:end;">
                                <div class="module-actions">
                                    <?php if ($apSt === 'pending' && $canApproveExpense): ?>
                                    <?= post_action_btn('index.php', ['form_action' => 'approve_expense', 'id' => (int)$e['id'], 'decision' => 'approved'], 'Approve', 'btn btn-sm btn-success') ?>
                                    <?= post_action_btn('index.php', ['form_action' => 'approve_expense', 'id' => (int)$e['id'], 'decision' => 'rejected'], 'Reject', 'btn btn-sm btn-outline-secondary') ?>
                                    <?php endif; ?>
                                    <?php if ($apSt !== 'approved'): ?>
                                    <?= post_action_btn('index.php', ['form_action' => 'delete_expense', 'id' => (int)$e['id']], '✕', 'btn btn-sm btn-danger', 'Delete this non-approved expense?') ?>
                                    <?php endif; ?>
                                </div>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <?php endif; ?>
        </section>
    </div>
</div>

<?php if (!empty($byCat)): ?>
<script>
new Chart(document.getElementById('expCatChart'), {
    type: 'bar',
    data: {
        labels: <?= json_encode(array_keys($byCat)) ?>,
        datasets: [{
            label: '<?= CURRENCY ?>',
            data: <?= json_encode(array_values($byCat)) ?>,
            backgroundColor: '#d96b06',
            borderRadius: 6
        }]
    },
    options: {
        responsive: true,
        maintainAspectRatio: false,
        plugins: { legend: { display: false } },
        scales: { y: { beginAtZero: true } }
    }
});
</script>
<?php endif; ?>

<?php include __DIR__ . '/../../includes/footer.php'; ?>
