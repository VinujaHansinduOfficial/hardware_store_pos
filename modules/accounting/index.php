<?php
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/helpers.php';

use App\Core\Auth;
use App\Core\Flash;
use App\Core\Money;
use App\Core\TenantScope;
use App\Services\AccountingService;

Auth::requirePermission($pdo, 'accounting.manage');
$tenantId = TenantScope::id($pdo);
AccountingService::ensureTenantChart($pdo, $tenantId);

$from = $_GET['from'] ?? date('Y-m-01');
$to   = $_GET['to'] ?? date('Y-m-d');

// Export Trial Balance CSV
if (isset($_GET['export']) && $_GET['export'] === 'trial_balance_csv') {
    $tb = AccountingService::getTrialBalance($pdo, $tenantId, $from, $to);
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="trial_balance_' . $from . '_to_' . $to . '.csv"');
    $out = fopen('php://output', 'w');
    fputcsv($out, ['Account Code', 'Account Name', 'Type', 'Debit', 'Credit', 'Net Balance']);
    foreach ($tb['accounts'] as $a) {
        fputcsv($out, [
            $a['code'],
            $a['name'],
            ucfirst($a['account_type']),
            Money::formatDecimal($a['debit_cents']),
            Money::formatDecimal($a['credit_cents']),
            Money::formatDecimal($a['net_cents']),
        ]);
    }
    fputcsv($out, ['TOTAL', '', '', Money::formatDecimal($tb['total_debit_cents']), Money::formatDecimal($tb['total_credit_cents']), '']);
    fclose($out);
    exit;
}

if (is_post()) {
    $act = (string)($_POST['form_action'] ?? '');
    try {
        if ($act === 'add_account') {
            AccountingService::createAccount(
                $pdo,
                $tenantId,
                (string)($_POST['code'] ?? ''),
                (string)($_POST['name'] ?? ''),
                (string)($_POST['account_type'] ?? '')
            );
            Flash::set('success', 'New Chart of Accounts entry added.');
        } elseif ($act === 'post_journal') {
            $lines = [];
            foreach (($_POST['account_id'] ?? []) as $i => $aid) {
                $lines[] = [
                    'account_id' => (int)$aid,
                    'debit'      => (float)($_POST['debit'][$i] ?? 0),
                    'credit'     => (float)($_POST['credit'][$i] ?? 0),
                    'memo'       => trim((string)($_POST['memo'][$i] ?? '')),
                ];
            }
            $res = AccountingService::postJournal(
                $pdo,
                $tenantId,
                (string)($_POST['entry_date'] ?? date('Y-m-d')),
                (string)($_POST['description'] ?? ''),
                $lines,
                Auth::id(),
                'manual',
                null,
                Auth::activeBranchId($pdo)
            );
            Flash::set('success', "Journal {$res['entry_number']} posted (" . Money::formatDecimal($res['debit_cents']) . " Dr / Cr).");
        } elseif ($act === 'reverse_journal') {
            $rev = AccountingService::reverseJournal(
                $pdo,
                $tenantId,
                (int)($_POST['entry_id'] ?? 0),
                (string)($_POST['reason'] ?? 'Manual correction'),
                Auth::id()
            );
            Flash::set('info', "Reversing entry {$rev['entry_number']} posted (original entry preserved).");
        }
    } catch (Throwable $e) {
        Flash::set('danger', $e->getMessage());
    }
    redirect('index.php?from=' . urlencode($from) . '&to=' . urlencode($to));
}

$tb = AccountingService::getTrialBalance($pdo, $tenantId, $from, $to);

$acctSt = $pdo->prepare("SELECT * FROM chart_of_accounts WHERE tenant_id = ? AND is_active = 1 ORDER BY code ASC");
$acctSt->execute([$tenantId]);
$accounts = $acctSt->fetchAll();

$jeSt = $pdo->prepare("
    SELECT je.*, u.full_name AS staff_name,
           (SELECT r.entry_number FROM journal_entries r WHERE r.reversed_entry_id = je.id LIMIT 1) AS reversed_by_no
    FROM journal_entries je
    LEFT JOIN users u ON u.id = je.posted_by
    WHERE je.tenant_id = ? AND je.entry_date BETWEEN ? AND ?
    ORDER BY je.entry_date DESC, je.id DESC
    LIMIT 60
");
$jeSt->execute([$tenantId, $from, $to]);
$entries = $jeSt->fetchAll();

$pageTitle = page_title('General Ledger & Trial Balance');
include __DIR__ . '/../../includes/header.php';
include __DIR__ . '/../../includes/navbar.php';
?>

<div class="page-head">
    <div>
        <h1 class="page-head__title">General Ledger &amp; Double-Entry Accounting</h1>
        <p class="page-head__sub">Chart of Accounts, immutable balanced journal entries, controlled reversals, and exportable Trial Balance</p>
    </div>
    <div class="page-head__actions">
        <a href="currencies.php" class="btn btn-outline-secondary btn-sm">Multi-Currency Rates</a>
        <a href="?from=<?= urlencode($from) ?>&to=<?= urlencode($to) ?>&export=trial_balance_csv" class="btn btn-dark btn-sm">Export Trial Balance CSV</a>
    </div>
</div>

<section class="kpi-grid">
    <div class="kpi-card kpi-card--primary">
        <div>
            <div class="kpi-card__label">Total Debits</div>
            <div class="kpi-card__value mono"><?= format_money(Money::fromCents($tb['total_debit_cents'])) ?></div>
            <div class="kpi-card__meta"><?= e($from) ?> to <?= e($to) ?></div>
        </div>
    </div>
    <div class="kpi-card kpi-card--info">
        <div>
            <div class="kpi-card__label">Total Credits</div>
            <div class="kpi-card__value mono"><?= format_money(Money::fromCents($tb['total_credit_cents'])) ?></div>
            <div class="kpi-card__meta"><?= count($entries) ?> journal entry(ies)</div>
        </div>
    </div>
    <div class="kpi-card <?= $tb['is_balanced'] ? 'kpi-card--success' : 'kpi-card--danger' ?>">
        <div>
            <div class="kpi-card__label">Ledger Integrity</div>
            <div class="kpi-card__value"><?= $tb['is_balanced'] ? 'BALANCED' : 'UNBALANCED' ?></div>
            <div class="kpi-card__meta">Double-entry integer-cent invariant</div>
        </div>
    </div>
</section>

<div style="display:grid;grid-template-columns:420px minmax(0,1fr);gap:18px;align-items:start;margin-block-end:20px;">
    <!-- Post Balanced Manual Journal -->
    <div style="display:flex;flex-direction:column;gap:16px;">
        <section class="card">
            <div class="card-header"><h2 class="card-header__title">Post Double-Entry Journal</h2></div>
            <div class="card-body">
                <form method="post">
                    <?= csrf_field() ?>
                    <input type="hidden" name="form_action" value="post_journal">
                    <div style="display:grid;grid-template-columns:140px 1fr;gap:10px;" class="mb-3">
                        <div>
                            <label class="form-label">Entry Date *</label>
                            <input type="date" name="entry_date" class="form-control" value="<?= date('Y-m-d') ?>" required>
                        </div>
                        <div>
                            <label class="form-label">Description *</label>
                            <input type="text" name="description" class="form-control" required placeholder="e.g. Owner capital injection">
                        </div>
                    </div>
                    <?php for ($r = 0; $r < 2; $r++): ?>
                    <div style="display:grid;grid-template-columns:1fr 90px 90px;gap:6px;margin-bottom:8px;">
                        <select name="account_id[]" class="form-select" required>
                            <option value="">&mdash; Line <?= $r + 1 ?> Account &mdash;</option>
                            <?php foreach ($accounts as $a): ?>
                            <option value="<?= (int)$a['id'] ?>"><?= e($a['code']) ?> &middot; <?= e($a['name']) ?></option>
                            <?php endforeach; ?>
                        </select>
                        <input type="number" name="debit[]" step="0.01" min="0" class="form-control mono" placeholder="Debit">
                        <input type="number" name="credit[]" step="0.01" min="0" class="form-control mono" placeholder="Credit">
                    </div>
                    <?php endfor; ?>
                    <button type="submit" class="btn btn-primary" style="width:100%;margin-top:6px;">Post Balanced Journal</button>
                </form>
            </div>
        </section>

        <section class="card">
            <div class="card-header"><h2 class="card-header__title">Add Account to Chart of Accounts</h2></div>
            <div class="card-body">
                <form method="post">
                    <?= csrf_field() ?>
                    <input type="hidden" name="form_action" value="add_account">
                    <div style="display:grid;grid-template-columns:95px 1fr;gap:8px;" class="mb-2">
                        <input type="text" name="code" class="form-control mono" placeholder="e.g. 6100" required>
                        <input type="text" name="name" class="form-control" placeholder="Delivery Fuel Expense" required>
                    </div>
                    <div style="display:flex;gap:8px;">
                        <select name="account_type" class="form-select">
                            <option value="asset">Asset</option>
                            <option value="liability">Liability</option>
                            <option value="equity">Equity</option>
                            <option value="revenue">Revenue</option>
                            <option value="expense">Expense</option>
                        </select>
                        <button type="submit" class="btn btn-secondary">Add</button>
                    </div>
                </form>
            </div>
        </section>
    </div>

    <!-- Trial Balance Table -->
    <section class="card">
        <div class="card-header">
            <h2 class="card-header__title">Trial Balance</h2>
            <form method="get" style="display:flex;gap:6px;align-items:center;">
                <input type="date" name="from" value="<?= e($from) ?>" class="form-control" style="height:30px;width:auto;">
                <input type="date" name="to" value="<?= e($to) ?>" class="form-control" style="height:30px;width:auto;">
                <button type="submit" class="btn btn-sm btn-dark">Filter</button>
            </form>
        </div>
        <div class="table-responsive">
            <table class="table table-stack">
                <thead><tr><th>Code &amp; Account</th><th>Type</th><th style="text-align:end;">Debit</th><th style="text-align:end;">Credit</th><th style="text-align:end;">Net</th></tr></thead>
                <tbody>
                    <?php foreach ($tb['accounts'] as $a): ?>
                    <tr>
                        <td data-label="Account"><span class="mono" style="color:var(--primary);font-weight:700;"><?= e($a['code']) ?></span> &middot; <?= e($a['name']) ?></td>
                        <td data-label="Type"><span class="sku-chip"><?= ucfirst(e($a['account_type'])) ?></span></td>
                        <td data-label="Debit" class="cell-num mono"><?= format_money(Money::fromCents($a['debit_cents'])) ?></td>
                        <td data-label="Credit" class="cell-num mono"><?= format_money(Money::fromCents($a['credit_cents'])) ?></td>
                        <td data-label="Net" class="cell-num mono" style="font-weight:600;"><?= format_money(Money::fromCents($a['net_cents'])) ?></td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </section>
</div>

<section class="card">
    <div class="card-header"><h2 class="card-header__title">Posted Journal Register (Immutable)</h2></div>
    <?php if (empty($entries)): ?>
    <div class="empty-state"><div class="empty-state__title">No journal entries in selected date range</div></div>
    <?php else: ?>
    <div class="table-responsive">
        <table class="table table-stack">
            <thead><tr><th>Entry #</th><th>Date</th><th>Description</th><th style="text-align:end;">Debit / Credit</th><th>Action</th></tr></thead>
            <tbody>
                <?php foreach ($entries as $je): ?>
                <tr>
                    <td class="mono cell-primary" style="color:var(--primary);"><?= e($je['entry_number']) ?></td>
                    <td class="mono cell-sub"><?= e($je['entry_date']) ?></td>
                    <td>
                        <div><?= e($je['description']) ?></div>
                        <div class="cell-sub"><?= e($je['staff_name'] ?: 'System') ?><?= $je['reversed_by_no'] ? ' &middot; Reversed by ' . e($je['reversed_by_no']) : '' ?></div>
                    </td>
                    <td class="cell-num mono"><?= format_money($je['total_debit']) ?></td>
                    <td>
                        <?php if (empty($je['reversed_by_no']) && empty($je['reversed_entry_id'])): ?>
                        <?= post_action_btn('index.php?from=' . urlencode($from) . '&to=' . urlencode($to), ['form_action' => 'reverse_journal', 'entry_id' => (int)$je['id'], 'reason' => 'Ledger correction'], 'Reverse', 'btn btn-sm btn-outline-secondary', 'Post an immutable reversing journal entry?') ?>
                        <?php else: ?>
                        <span class="cell-sub">Closed</span>
                        <?php endif; ?>
                    </td>
                </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <?php endif; ?>
</section>

<?php include __DIR__ . '/../../includes/footer.php'; ?>
