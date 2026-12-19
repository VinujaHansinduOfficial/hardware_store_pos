<?php
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/helpers.php';

use App\Core\Auth;
use App\Core\ErrorHandler;
use App\Core\Flash;
use App\Core\TenantScope;
use App\Services\ShiftService;

Auth::requirePermission($pdo, 'pos.access');
$tenantId = TenantScope::id($pdo);
$userId   = (int)Auth::id();

if (is_post()) {
    $action = $_POST['action'] ?? '';
    try {
        if ($action === 'open_shift') {
            $float = (float)($_POST['opening_float'] ?? 0);
            $notes = trim((string)($_POST['notes'] ?? ''));
            $sid = ShiftService::openShift($pdo, $userId, $tenantId, Auth::activeBranchId($pdo), $float, $notes);
            Flash::set('success', "Shift #{$sid} opened with cash float of " . format_money($float) . '.');
        } elseif ($action === 'cash_movement') {
            $sid    = (int)($_POST['shift_id'] ?? 0);
            $dir    = (string)($_POST['direction'] ?? 'out');
            $amt    = (float)($_POST['amount'] ?? 0);
            $reason = trim((string)($_POST['reason'] ?? ''));
            ShiftService::recordCashMovement($pdo, $sid, $dir, $amt, $reason, $userId, $tenantId);
            Flash::set('success', ($dir === 'in' ? 'Cash addition' : 'Drawer expense') . ' of ' . format_money($amt) . ' recorded.');
        } elseif ($action === 'close_shift') {
            $sid    = (int)($_POST['shift_id'] ?? 0);
            $actual = (float)($_POST['actual_cash'] ?? 0);
            $notes  = trim((string)($_POST['closing_notes'] ?? ''));
            $res = ShiftService::closeShift($pdo, $sid, $userId, $tenantId, $actual, $notes);
            $varTxt = $res['variance'] == 0 ? 'Exact match!' : (($res['variance'] > 0 ? '+' : '') . format_money($res['variance']));
            Flash::set('success', "Shift #{$sid} closed. Expected: " . format_money($res['expected_cash']) . ", Counted: " . format_money($res['actual_cash']) . " ({$varTxt}).");
        }
    } catch (RuntimeException $e) {
        Flash::set('danger', $e->getMessage());
    } catch (Throwable $e) {
        ErrorHandler::log('SHIFT_ERR', $e->getMessage());
        Flash::set('danger', 'Unable to update shift. Please try again.');
    }
    redirect('shifts.php');
}

$openShift = ShiftService::getOpenShift($pdo, $userId, $tenantId);
$liveSummary = $openShift ? ShiftService::summarizeShift($pdo, $openShift) : null;
$shiftMovements = $openShift ? ShiftService::getCashMovements($pdo, (int)$openShift['id'], $tenantId) : [];

$histStmt = $pdo->prepare("
    SELECT s.*, u.full_name AS cashier_name, b.name AS branch_name
    FROM shifts s
    JOIN users u ON u.id = s.user_id
    LEFT JOIN branches b ON b.id = s.branch_id
    WHERE s.tenant_id = ?
    ORDER BY s.id DESC
    LIMIT 50
");
$histStmt->execute([$tenantId]);
$history = $histStmt->fetchAll();

$pageTitle = page_title('Cashier Shifts & Drawer Reconciliation');
include __DIR__ . '/../../includes/header.php';
include __DIR__ . '/../../includes/navbar.php';
?>

<div class="page-head">
    <div>
        <h1 class="page-head__title">Cashier Shifts &amp; Cash Drawer</h1>
        <p class="page-head__sub">Open shifts with starting cash float, track live drawer totals, and reconcile physical cash on close</p>
    </div>
    <div class="page-head__actions">
        <a href="closing_report.php" class="btn btn-outline-secondary btn-sm">Daily Cash Closing</a>
        <a href="pos.php" class="btn btn-primary btn-sm">← Back to POS</a>
    </div>
</div>

<?php if ($openShift && $liveSummary): ?>
<section class="kpi-grid">
    <div class="kpi-card kpi-card--info">
        <div>
            <div class="kpi-card__label">Opening Float</div>
            <div class="kpi-card__value"><?= format_money($liveSummary['opening_float']) ?></div>
            <div class="kpi-card__meta">Opened <?= date('d M, H:i', strtotime($openShift['opened_at'])) ?></div>
        </div>
    </div>
    <div class="kpi-card kpi-card--success">
        <div>
            <div class="kpi-card__label">Cash Sales (Net of Refunds)</div>
            <div class="kpi-card__value" style="color:var(--success);"><?= format_money($liveSummary['cash_sales'] - $liveSummary['cash_refunds']) ?></div>
            <div class="kpi-card__meta"><?= $liveSummary['sale_count'] ?> bill<?= $liveSummary['sale_count'] === 1 ? '' : 's' ?><?= $liveSummary['void_count'] ? " · {$liveSummary['void_count']} voided" : '' ?></div>
        </div>
    </div>
    <div class="kpi-card kpi-card--primary">
        <div>
            <div class="kpi-card__label">Expected Cash in Drawer</div>
            <div class="kpi-card__value" style="color:var(--primary);"><?= format_money($liveSummary['expected_cash']) ?></div>
            <div class="kpi-card__meta">In: +<?= format_money($liveSummary['cash_additions']) ?> · Out: −<?= format_money($liveSummary['cash_expenses']) ?> · Non-cash: <?= format_money($liveSummary['non_cash_sales']) ?></div>
        </div>
    </div>
</section>

<!-- Mid-Shift Cash Additions / Drawer Expenses -->
<section class="card form-card" style="margin-block-end:18px;">
    <div class="card-header"><h2 class="card-header__title">Record Cash Addition / Drawer Expense</h2></div>
    <div class="card-body">
        <form method="post" style="display:grid;grid-template-columns:160px 150px 1fr auto;gap:10px;align-items:end;">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="cash_movement">
            <input type="hidden" name="shift_id" value="<?= (int)$openShift['id'] ?>">
            <div>
                <label class="form-label" for="cmDir">Type</label>
                <select id="cmDir" name="direction" class="form-select">
                    <option value="out">Cash Out (Expense)</option>
                    <option value="in">Cash In (Addition)</option>
                </select>
            </div>
            <div>
                <label class="form-label" for="cmAmt">Amount (<?= CURRENCY ?>)</label>
                <input id="cmAmt" type="number" name="amount" class="form-control mono" min="0.01" step="0.01" required>
            </div>
            <div>
                <label class="form-label" for="cmReason">Reason *</label>
                <input id="cmReason" type="text" name="reason" class="form-control" required placeholder="e.g. Paid loader transport, added small change">
            </div>
            <button type="submit" class="btn btn-dark">Record</button>
        </form>
        <?php if (!empty($shiftMovements)): ?>
        <div class="table-responsive" style="margin-top:12px;">
            <table class="table">
                <thead><tr><th>Time</th><th>Type</th><th>Reason</th><th style="text-align:end;">Amount</th></tr></thead>
                <tbody>
                    <?php foreach ($shiftMovements as $mv): ?>
                    <tr>
                        <td class="mono" style="color:var(--muted);font-size:0.78rem;"><?= date('H:i', strtotime($mv['created_at'])) ?></td>
                        <td><span class="status-badge <?= $mv['direction'] === 'in' ? 'status-badge--success' : 'status-badge--danger' ?>"><?= $mv['direction'] === 'in' ? 'Cash In' : 'Cash Out' ?></span></td>
                        <td><?= e($mv['reason']) ?></td>
                        <td class="cell-num" style="font-weight:700;color:<?= $mv['direction'] === 'in' ? 'var(--success)' : 'var(--danger)' ?>;"><?= ($mv['direction'] === 'in' ? '+' : '−') . format_money($mv['amount']) ?></td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php endif; ?>
    </div>
</section>

<section class="card form-card" style="margin-block-end:22px;">
    <div class="card-header">
        <h2 class="card-header__title">Close Active Shift <span class="sku-chip">#<?= (int)$openShift['id'] ?></span></h2>
        <span class="status-badge status-badge--success">OPEN</span>
    </div>
    <div class="card-body">
        <form method="post" class="form-grid">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="close_shift">
            <input type="hidden" name="shift_id" value="<?= (int)$openShift['id'] ?>">
            <div>
                <label class="form-label" for="actualCash">Physical Cash Counted (<?= CURRENCY ?>) *</label>
                <input id="actualCash" type="number" name="actual_cash" class="form-control mono" min="0" step="0.01" value="<?= number_format($liveSummary['expected_cash'], 2, '.', '') ?>" required>
                <small class="form-hint">Expected in drawer: <?= format_money($liveSummary['expected_cash']) ?></small>
            </div>
            <div>
                <label class="form-label" for="closeNotes">Reconciliation Notes</label>
                <input id="closeNotes" type="text" name="closing_notes" class="form-control" placeholder="e.g. Verified with supervisor, petty cash voucher attached">
            </div>
            <div class="span-2">
                <button type="submit" class="btn btn-danger" onclick="return confirm('Close this shift and finalize cash drawer reconciliation?')">Close Shift &amp; Reconcile Drawer</button>
            </div>
        </form>
    </div>
</section>
<?php else: ?>
<section class="card form-card" style="margin-block-end:22px;">
    <div class="card-header">
        <h2 class="card-header__title">Open New Cashier Shift</h2>
        <span class="status-badge status-badge--muted">NO ACTIVE SHIFT</span>
    </div>
    <div class="card-body">
        <form method="post" class="form-grid">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="open_shift">
            <div>
                <label class="form-label" for="openFloat">Opening Cash Float (<?= CURRENCY ?>) *</label>
                <input id="openFloat" type="number" name="opening_float" class="form-control mono" min="0" step="0.01" value="5000.00" required>
                <small class="form-hint">Starting change placed in the cash drawer</small>
            </div>
            <div>
                <label class="form-label" for="openNotes">Shift Note (Optional)</label>
                <input id="openNotes" type="text" name="notes" class="form-control" placeholder="e.g. Morning Counter #1">
            </div>
            <div class="span-2">
                <button type="submit" class="btn btn-primary">Open Shift &amp; Start Selling</button>
            </div>
        </form>
    </div>
</section>
<?php endif; ?>

<section class="card">
    <div class="card-header">
        <h2 class="card-header__title">Shift Reconciliation History</h2>
        <span class="toolbar-meta"><?= count($history) ?> shifts</span>
    </div>
    <?php if (empty($history)): ?>
    <div class="empty-state">
        <div class="empty-state__title">No shifts logged yet</div>
        <div class="empty-state__desc">Open a shift above to track per-cashier drawer floats and variances.</div>
    </div>
    <?php else: ?>
    <div class="table-responsive" tabindex="0" role="region" aria-label="Shift history">
        <table class="table table-stack">
            <thead>
                <tr>
                    <th>Shift</th>
                    <th>Cashier</th>
                    <th>Opened / Closed</th>
                    <th style="text-align:end;">Float</th>
                    <th style="text-align:end;">Expected</th>
                    <th style="text-align:end;">Counted</th>
                    <th style="text-align:end;">Variance</th>
                    <th>Status</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($history as $sh):
                    $var = (float)$sh['variance'];
                    $varColor = abs($var) < 0.01 ? 'var(--success)' : ($var < 0 ? 'var(--danger)' : 'var(--info)');
                ?>
                <tr>
                    <td data-label="Shift" class="mono cell-primary">#<?= (int)$sh['id'] ?></td>
                    <td data-label="Cashier">
                        <div class="cell-primary"><?= e($sh['cashier_name']) ?></div>
                        <?php if ($sh['branch_name']): ?><div class="cell-sub"><?= e($sh['branch_name']) ?></div><?php endif; ?>
                    </td>
                    <td data-label="Times" class="mono" style="font-size:0.78rem;color:var(--muted);">
                        In: <?= date('d M, H:i', strtotime($sh['opened_at'])) ?><br>
                        Out: <?= $sh['closed_at'] ? date('d M, H:i', strtotime($sh['closed_at'])) : '—' ?>
                    </td>
                    <td data-label="Float" class="cell-num"><?= format_money($sh['opening_float']) ?></td>
                    <td data-label="Expected" class="cell-num"><?= $sh['status'] === 'closed' ? format_money($sh['expected_cash']) : '—' ?></td>
                    <td data-label="Counted" class="cell-num"><?= $sh['actual_cash'] !== null ? format_money($sh['actual_cash']) : '—' ?></td>
                    <td data-label="Variance" class="cell-num" style="font-weight:700;color:<?= $varColor ?>;">
                        <?= $sh['status'] === 'closed' ? (($var > 0 ? '+' : '') . format_money($var)) : '—' ?>
                    </td>
                    <td data-label="Status">
                        <?= $sh['status'] === 'open'
                            ? '<span class="status-badge status-badge--success">Open</span>'
                            : '<span class="status-badge status-badge--muted">Closed</span>' ?>
                    </td>
                </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <?php endif; ?>
</section>

<?php include __DIR__ . '/../../includes/footer.php'; ?>
