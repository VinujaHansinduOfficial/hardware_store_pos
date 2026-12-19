<?php
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/helpers.php';

use App\Core\Auth;
use App\Core\Flash;
use App\Services\CashClosingService;

Auth::requirePermission($pdo, 'cash.closing');

$date = $_GET['date'] ?? $_POST['closing_date'] ?? date('Y-m-d');
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) $date = date('Y-m-d');

// Load existing closing if already closed
$exStmt = $pdo->prepare("
    SELECT dc.*, u.full_name AS closed_by_name
    FROM daily_closings dc
    LEFT JOIN users u ON u.id = dc.closed_by
    WHERE dc.closing_date = ?
");
$exStmt->execute([$date]);
$existing = $exStmt->fetch();

$openingFloat = isset($_POST['opening_float'])
    ? max(0.0, (float)$_POST['opening_float'])
    : ($existing ? (float)$existing['opening_float'] : 0.0);

$summary = CashClosingService::calculateSummary($pdo, $date, $openingFloat);

if (is_post()) {
    $actualCounted = max(0.0, (float)($_POST['actual_counted_cash'] ?? 0));
    $notes         = trim($_POST['notes'] ?? '');

    CashClosingService::saveClosing($pdo, $summary, $actualCounted, $notes, Auth::id());
    Flash::set('success', "Daily cash closing for {$date} saved!");
    redirect('closing_report.php?date=' . $date);
}

$recentClosings = $pdo->query("
    SELECT dc.*, u.full_name AS staff_name
    FROM daily_closings dc
    LEFT JOIN users u ON u.id = dc.closed_by
    ORDER BY dc.closing_date DESC
    LIMIT 14
")->fetchAll();

$pageTitle = page_title('Daily Cash Closing (Z-Report)');
include __DIR__ . '/../../includes/header.php';
include __DIR__ . '/../../includes/navbar.php';
?>

<style>
.closing-grid {
    display: grid;
    grid-template-columns: 1.15fr 1fr;
    gap: 18px;
    align-items: start;
}
.z-row {
    display: flex;
    justify-content: space-between;
    padding: 8px 0;
    border-block-end: 1px dashed var(--border);
    font-size: 0.88rem;
}
.z-row.total {
    border-block-end: none;
    border-block-start: 2px solid var(--border);
    margin-block-start: 6px;
    padding-block-start: 12px;
    font-weight: 800;
    font-size: 1.05rem;
}
.variance-box {
    padding: 12px 14px;
    border-radius: var(--radius-sm);
    font-family: var(--font-mono);
    font-weight: 700;
    display: flex;
    justify-content: space-between;
    align-items: center;
    margin-block: 12px;
}
@media (max-width: 920px) { .closing-grid { grid-template-columns: 1fr; } }
</style>

<div class="page-head">
    <div>
        <h1 class="page-head__title">Daily Cash Closing &amp; Z-Report</h1>
        <p class="page-head__sub">Reconcile expected drawer cash against physical cash count for <?= date('l, d F Y', strtotime($date)) ?></p>
    </div>
    <div class="page-head__actions">
        <form method="get" style="display:flex;gap:6px;">
            <input type="date" name="date" value="<?= e($date) ?>" class="form-control" style="height:36px;width:auto;" onchange="this.form.submit()">
        </form>
        <button type="button" class="btn btn-dark btn-sm" onclick="window.print()">Print Z-Report</button>
    </div>
</div>

<?php if ($existing): ?>
<div class="alert alert-success">
    Shift closed on <strong><?= date('d M Y, H:i', strtotime($existing['closed_at'])) ?></strong>
    by <strong><?= e($existing['closed_by_name'] ?? 'Staff') ?></strong>.
    You may update the count below if recounting.
</div>
<?php endif; ?>

<div class="closing-grid" style="margin-block-end:20px;">
    <!-- System Calculated Breakdown -->
    <section class="card">
        <div class="card-header">
            <h2 class="card-header__title">System Cash &amp; Sales Breakdown</h2>
            <span class="toolbar-meta"><?= (int)$summary['tx_count'] ?> sales</span>
        </div>
        <div class="card-body">
            <div style="font-size:0.72rem;font-weight:700;text-transform:uppercase;letter-spacing:0.08em;color:var(--muted);margin-bottom:6px;">Sales by Tender</div>
            <div class="z-row"><span>Cash Sales</span><span class="mono" style="color:var(--success);font-weight:600;"><?= format_money($summary['cash_sales']) ?></span></div>
            <div class="z-row"><span>Card Sales</span><span class="mono"><?= format_money($summary['card_sales']) ?></span></div>
            <div class="z-row"><span>Bank Transfer / Cheque</span><span class="mono"><?= format_money($summary['bank_sales']) ?></span></div>
            <div class="z-row"><span>Credit / Outstanding Sales</span><span class="mono" style="color:var(--warning);"><?= format_money($summary['credit_sales']) ?></span></div>
            <div class="z-row" style="font-weight:700;"><span>Total Sales Revenue</span><span class="mono"><?= format_money($summary['total_sales']) ?></span></div>

            <div style="font-size:0.72rem;font-weight:700;text-transform:uppercase;letter-spacing:0.08em;color:var(--muted);margin:18px 0 6px;">Cash Drawer Flow</div>
            <div class="z-row"><span>+ Opening Float</span><span class="mono" id="zFloat"><?= format_money($openingFloat) ?></span></div>
            <div class="z-row"><span>+ Cash Sales</span><span class="mono"><?= format_money($summary['cash_sales']) ?></span></div>
            <div class="z-row"><span>+ Customer Cash Collections</span><span class="mono"><?= format_money($summary['customer_cash_in']) ?></span></div>
            <div class="z-row"><span>+ Other Cash In (Cashbook)</span><span class="mono"><?= format_money($summary['cash_in_other']) ?></span></div>
            <div class="z-row"><span>− Cash Refunds</span><span class="mono" style="color:var(--danger);">− <?= format_money($summary['cash_refunds']) ?></span></div>
            <div class="z-row"><span>− Cash Expenses</span><span class="mono" style="color:var(--danger);">− <?= format_money($summary['cash_expenses']) ?></span></div>
            <div class="z-row"><span>− Supplier Cash Payouts</span><span class="mono" style="color:var(--danger);">− <?= format_money($summary['supplier_cash_out']) ?></span></div>
            <div class="z-row"><span>− Other Cash Out (Deposits/Draws)</span><span class="mono" style="color:var(--danger);">− <?= format_money($summary['cash_out_other']) ?></span></div>
            <div class="z-row total">
                <span>Expected Cash in Drawer</span>
                <span class="mono" style="color:var(--primary);" id="zExpected"><?= format_money($summary['expected_cash']) ?></span>
            </div>
        </div>
    </section>

    <!-- Physical Count & Submit -->
    <section class="card">
        <div class="card-header"><h2 class="card-header__title">Physical Count &amp; Sign-Off</h2></div>
        <div class="card-body">
            <form method="post">
                <input type="hidden" name="closing_date" value="<?= e($date) ?>">
                <div class="mb-3">
                    <label class="form-label" for="clFloat">Opening Cash Float (<?= CURRENCY ?>)</label>
                    <input id="clFloat" type="number" name="opening_float" class="form-control mono" min="0" step="0.01"
                           value="<?= number_format($openingFloat, 2, '.', '') ?>" oninput="recalcClosing()">
                </div>
                <div class="mb-3">
                    <label class="form-label" for="clActual">Actual Physical Cash Counted (<?= CURRENCY ?>) *</label>
                    <input id="clActual" type="number" name="actual_counted_cash" class="form-control mono" min="0" step="0.01"
                           value="<?= $existing ? number_format((float)$existing['actual_counted_cash'], 2, '.', '') : number_format($summary['expected_cash'], 2, '.', '') ?>"
                           required oninput="recalcClosing()">
                </div>

                <div id="varianceBox" class="variance-box" style="background:var(--success-bg);border:1px solid var(--success-border);color:#106039;">
                    <span id="varianceLabel">Drawer Balanced</span>
                    <span id="varianceAmt"><?= CURRENCY ?> 0.00</span>
                </div>

                <div class="mb-3">
                    <label class="form-label" for="clNotes">Closing Notes / Variance Explanation</label>
                    <textarea id="clNotes" name="notes" rows="3" class="form-control" placeholder="Safe deposit slip #, short/over explanation…"><?= e($existing['notes'] ?? '') ?></textarea>
                </div>
                <button type="submit" class="btn btn-primary btn-lg" style="width:100%;">
                    <?= $existing ? 'Update Daily Closing' : 'Close Day & Save Z-Report' ?>
                </button>
            </form>
        </div>
    </section>
</div>

<!-- Closing History -->
<?php if (!empty($recentClosings)): ?>
<section class="card">
    <div class="card-header"><h2 class="card-header__title">Recent Daily Closings</h2></div>
    <div class="table-responsive">
        <table class="table table-stack">
            <thead>
                <tr>
                    <th>Date</th>
                    <th style="text-align:end;">Cash Sales</th>
                    <th style="text-align:end;">Expected Cash</th>
                    <th style="text-align:end;">Counted</th>
                    <th style="text-align:end;">Variance</th>
                    <th>Closed By</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($recentClosings as $rc):
                    $v = (float)$rc['variance'];
                    $vCls = abs($v) < 0.01 ? 'status-badge--success' : ($v > 0 ? 'status-badge--info' : 'status-badge--danger');
                ?>
                <tr>
                    <td data-label="Date" class="mono"><a href="?date=<?= e($rc['closing_date']) ?>"><?= date('d M Y', strtotime($rc['closing_date'])) ?></a></td>
                    <td data-label="Cash Sales" class="cell-num"><?= format_money($rc['cash_sales']) ?></td>
                    <td data-label="Expected" class="cell-num"><?= format_money($rc['expected_cash']) ?></td>
                    <td data-label="Counted" class="cell-num cell-primary"><?= format_money($rc['actual_counted_cash']) ?></td>
                    <td data-label="Variance" style="text-align:end;"><span class="status-badge <?= $vCls ?>"><?= ($v > 0 ? '+' : '') . format_money($v) ?></span></td>
                    <td data-label="Closed By"><?= e($rc['staff_name'] ?: 'Staff') ?></td>
                </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</section>
<?php endif; ?>

<script>
const CURR = <?= json_encode(CURRENCY) ?>;
const BASE_EXPECTED_WITHOUT_FLOAT = <?= json_encode($summary['expected_cash'] - $openingFloat) ?>;

function fmt(n) { return parseFloat(n).toFixed(2).replace(/\B(?=(\d{3})+(?!\d))/g, ','); }

function recalcClosing() {
    const flt = Math.max(0, parseFloat(document.getElementById('clFloat').value) || 0);
    const act = Math.max(0, parseFloat(document.getElementById('clActual').value) || 0);
    const exp = BASE_EXPECTED_WITHOUT_FLOAT + flt;
    const diff = act - exp;

    document.getElementById('zFloat').textContent = CURR + ' ' + fmt(flt);
    document.getElementById('zExpected').textContent = CURR + ' ' + fmt(exp);

    const box = document.getElementById('varianceBox');
    const lbl = document.getElementById('varianceLabel');
    const amt = document.getElementById('varianceAmt');

    if (Math.abs(diff) < 0.01) {
        box.style.background = 'var(--success-bg)'; box.style.borderColor = 'var(--success-border)'; box.style.color = '#106039';
        lbl.textContent = 'Drawer Balanced';
        amt.textContent = CURR + ' 0.00';
    } else if (diff > 0) {
        box.style.background = 'var(--info-bg)'; box.style.borderColor = 'var(--info-border)'; box.style.color = '#164799';
        lbl.textContent = 'Cash Over (+)';
        amt.textContent = '+' + CURR + ' ' + fmt(diff);
    } else {
        box.style.background = 'var(--danger-bg)'; box.style.borderColor = 'var(--danger-border)'; box.style.color = '#9e241b';
        lbl.textContent = 'Cash Short (−)';
        amt.textContent = '−' + CURR + ' ' + fmt(Math.abs(diff));
    }
}
recalcClosing();
</script>

<?php include __DIR__ . '/../../includes/footer.php'; ?>
