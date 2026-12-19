<?php
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/helpers.php';

use App\Core\Auth;
use App\Core\Flash;

Auth::requirePermission($pdo, 'expenses.manage');

if (is_post()) {
    $dir   = ($_POST['direction'] ?? 'in') === 'out' ? 'out' : 'in';
    $amt   = (float)($_POST['amount'] ?? 0);
    $cat   = trim($_POST['category'] ?? 'Petty Cash');
    $notes = trim($_POST['notes'] ?? '');

    if ($amt <= 0) {
        Flash::set('danger', 'Enter a positive cash amount.');
    } else {
        $pdo->prepare("
            INSERT INTO cash_movements (movement_date, direction, amount, category, notes, user_id)
            VALUES (NOW(), ?, ?, ?, ?, ?)
        ")->execute([$dir, $amt, $cat, $notes ?: null, Auth::id()]);
        Flash::set('success', 'Cash drawer ' . ($dir === 'in' ? 'deposit' : 'payout') . ' recorded.');
    }
    redirect('cashbook.php');
}

$date = $_GET['date'] ?? date('Y-m-d');
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) $date = date('Y-m-d');

// Unified cash ledger for the selected date (Sales Cash + Customer Cash + Manual Cash Movements - Expenses Cash - Supplier Cash)
$entries = [];

$s = $pdo->prepare("SELECT id, sale_date AS dt, net_amount AS amt, payment_method FROM sales WHERE DATE(sale_date) = ? AND LOWER(payment_method) = 'cash'");
$s->execute([$date]);
foreach ($s->fetchAll() as $r) {
    $entries[] = ['dt' => $r['dt'], 'type' => 'POS Cash Sale', 'ref' => '#' . str_pad((string)$r['id'], 5, '0', STR_PAD_LEFT), 'in' => (float)$r['amt'], 'out' => 0.0];
}

$cp = $pdo->prepare("SELECT cp.payment_date AS dt, cp.amount AS amt, c.name FROM customer_payments cp JOIN customers c ON c.id = cp.customer_id WHERE DATE(cp.payment_date) = ? AND LOWER(cp.payment_method) = 'cash'");
$cp->execute([$date]);
foreach ($cp->fetchAll() as $r) {
    $entries[] = ['dt' => $r['dt'], 'type' => 'Customer Cash Collection', 'ref' => $r['name'], 'in' => (float)$r['amt'], 'out' => 0.0];
}

$cm = $pdo->prepare("SELECT movement_date AS dt, direction, amount AS amt, category, notes FROM cash_movements WHERE DATE(movement_date) = ?");
$cm->execute([$date]);
foreach ($cm->fetchAll() as $r) {
    $entries[] = [
        'dt'   => $r['dt'],
        'type' => 'Cashbook: ' . $r['category'],
        'ref'  => $r['notes'] ?: '—',
        'in'   => $r['direction'] === 'in' ? (float)$r['amt'] : 0.0,
        'out'  => $r['direction'] === 'out' ? (float)$r['amt'] : 0.0,
    ];
}

$ex = $pdo->prepare("SELECT e.created_at AS dt, e.amount AS amt, ec.name AS cat, e.description FROM expenses e JOIN expense_categories ec ON ec.id = e.category_id WHERE e.expense_date = ? AND LOWER(e.payment_method) = 'cash'");
$ex->execute([$date]);
foreach ($ex->fetchAll() as $r) {
    $entries[] = ['dt' => $r['dt'], 'type' => 'Expense: ' . $r['cat'], 'ref' => $r['description'], 'in' => 0.0, 'out' => (float)$r['amt']];
}

$sp = $pdo->prepare("SELECT sp.payment_date AS dt, sp.amount AS amt, s.name FROM supplier_payments sp JOIN suppliers s ON s.id = sp.supplier_id WHERE DATE(sp.payment_date) = ? AND LOWER(sp.payment_method) = 'cash'");
$sp->execute([$date]);
foreach ($sp->fetchAll() as $r) {
    $entries[] = ['dt' => $r['dt'], 'type' => 'Supplier Cash Payout', 'ref' => $r['name'], 'in' => 0.0, 'out' => (float)$r['amt']];
}

usort($entries, fn($a, $b) => strcmp($a['dt'], $b['dt']));

$totalIn  = array_sum(array_column($entries, 'in'));
$totalOut = array_sum(array_column($entries, 'out'));
$netCash  = $totalIn - $totalOut;

$pageTitle = page_title('Cashbook & Petty Cash');
include __DIR__ . '/../../includes/header.php';
include __DIR__ . '/../../includes/navbar.php';
?>

<div class="page-head">
    <div>
        <h1 class="page-head__title">Cashbook &amp; Petty Cash</h1>
        <p class="page-head__sub">Live drawer cash-in / cash-out register for <?= date('d F Y', strtotime($date)) ?></p>
    </div>
    <div class="page-head__actions">
        <form method="get" style="display:flex;gap:6px;align-items:center;">
            <input type="date" name="date" value="<?= e($date) ?>" class="form-control" style="height:36px;width:auto;" onchange="this.form.submit()">
        </form>
        <a href="index.php" class="btn btn-outline-secondary btn-sm">Expenses</a>
        <a href="<?= BASE_URL ?>/modules/sales/closing_report.php?date=<?= e($date) ?>" class="btn btn-primary btn-sm">Daily Cash Closing</a>
    </div>
</div>

<section class="kpi-grid">
    <div class="kpi-card kpi-card--success">
        <div>
            <div class="kpi-card__label">Cash Inflows</div>
            <div class="kpi-card__value" style="color:var(--success);"><?= format_money($totalIn) ?></div>
            <div class="kpi-card__meta">Sales, collections &amp; deposits</div>
        </div>
    </div>
    <div class="kpi-card kpi-card--danger">
        <div>
            <div class="kpi-card__label">Cash Outflows</div>
            <div class="kpi-card__value" style="color:var(--danger);"><?= format_money($totalOut) ?></div>
            <div class="kpi-card__meta">Expenses, payouts &amp; drops</div>
        </div>
    </div>
    <div class="kpi-card kpi-card--primary">
        <div>
            <div class="kpi-card__label">Net Cash Movement</div>
            <div class="kpi-card__value" style="color:var(--primary);"><?= format_money($netCash) ?></div>
            <div class="kpi-card__meta">Excludes opening float</div>
        </div>
    </div>
</section>

<div style="display:grid;grid-template-columns:340px minmax(0,1fr);gap:18px;align-items:start;">
    <section class="card">
        <div class="card-header"><h2 class="card-header__title">Log Cash Movement</h2></div>
        <div class="card-body">
            <form method="post">
                <div class="mb-3">
                    <label class="form-label" for="cmDir">Direction *</label>
                    <select id="cmDir" name="direction" class="form-select">
                        <option value="in">Cash In (Float Top-up / Owner Deposit)</option>
                        <option value="out">Cash Out (Bank Deposit / Owner Draw / Petty Cash)</option>
                    </select>
                </div>
                <div class="mb-3">
                    <label class="form-label" for="cmCat">Category</label>
                    <select id="cmCat" name="category" class="form-select">
                        <option value="Bank Deposit">Bank Deposit</option>
                        <option value="Float Top-up">Float Top-up</option>
                        <option value="Petty Cash">Petty Cash</option>
                        <option value="Owner Draw">Owner Draw</option>
                        <option value="Other">Other</option>
                    </select>
                </div>
                <div class="mb-3">
                    <label class="form-label" for="cmAmt">Amount (<?= CURRENCY ?>) *</label>
                    <input id="cmAmt" type="number" name="amount" class="form-control mono" min="0.01" step="0.01" required>
                </div>
                <div class="mb-3">
                    <label class="form-label" for="cmNotes">Notes</label>
                    <input id="cmNotes" type="text" name="notes" class="form-control" placeholder="e.g. Safe drop at 2pm">
                </div>
                <button type="submit" class="btn btn-primary" style="width:100%;">Record Cash Movement</button>
            </form>
        </div>
    </section>

    <section class="card">
        <div class="card-header">
            <h2 class="card-header__title">Cash Register Entries</h2>
            <span class="toolbar-meta"><?= count($entries) ?> entries</span>
        </div>
        <?php if (empty($entries)): ?>
        <div class="empty-state">
            <div class="empty-state__title">No cash activity on <?= date('d M Y', strtotime($date)) ?></div>
            <div class="empty-state__desc">Cash sales, cash expenses, and drawer transfers appear here automatically.</div>
        </div>
        <?php else: ?>
        <div class="table-responsive">
            <table class="table">
                <thead>
                    <tr>
                        <th>Time</th>
                        <th>Type</th>
                        <th>Reference / Notes</th>
                        <th style="text-align:end;">Cash In</th>
                        <th style="text-align:end;">Cash Out</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($entries as $en): ?>
                    <tr>
                        <td class="mono" style="color:var(--muted);"><?= date('H:i', strtotime($en['dt'])) ?></td>
                        <td class="cell-primary"><?= e($en['type']) ?></td>
                        <td><?= e($en['ref']) ?></td>
                        <td class="cell-num" style="color:var(--success);"><?= $en['in'] > 0 ? '+' . format_money($en['in']) : '—' ?></td>
                        <td class="cell-num" style="color:var(--danger);"><?= $en['out'] > 0 ? '−' . format_money($en['out']) : '—' ?></td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php endif; ?>
    </section>
</div>

<?php include __DIR__ . '/../../includes/footer.php'; ?>
