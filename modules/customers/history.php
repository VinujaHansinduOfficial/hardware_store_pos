<?php
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/helpers.php';

use App\Core\Auth;
use App\Core\TenantScope;

Auth::requirePermission($pdo, 'customers.manage');
$tenantId = TenantScope::id($pdo);

$id   = (int)($_GET['id'] ?? 0);
$from = $_GET['from'] ?? date('Y-m-01', strtotime('-2 months'));
$to   = $_GET['to']   ?? date('Y-m-d');
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $from)) $from = date('Y-m-01', strtotime('-2 months'));
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $to))   $to   = date('Y-m-d');

$cust = $id > 0 ? TenantScope::find($pdo, 'customers', $id, $tenantId) : null;
$ledgerRows = [];
$openingBalance = 0.0;
$periodDebits   = 0.0;
$periodCredits  = 0.0;
$closingBalance = 0.0;
$totalBilled    = 0.0;
$totalPaid      = 0.0;

if ($cust) {
    // Compute opening balance prior to $from (credit charges - payments)
    $opChgStmt = $pdo->prepare("
        SELECT COALESCE(SUM(CASE WHEN balance_due > 0 THEN balance_due WHEN status = 'outstanding' THEN net_amount ELSE 0 END), 0)
        FROM sales
        WHERE tenant_id = ? AND customer_id = ? AND status NOT IN ('voided', 'refunded') AND DATE(sale_date) < ?
    ");
    $opChgStmt->execute([$tenantId, $id, $from]);
    $opCharges = (float)$opChgStmt->fetchColumn();

    $opPayStmt = $pdo->prepare("
        SELECT COALESCE(SUM(amount), 0)
        FROM customer_payments
        WHERE tenant_id = ? AND customer_id = ? AND DATE(payment_date) < ?
    ");
    $opPayStmt->execute([$tenantId, $id, $from]);
    $opPayments = (float)$opPayStmt->fetchColumn();

    $openingBalance = max(0.0, round($opCharges - $opPayments, 2));

    // Fetch invoices in date window
    $sStmt = $pdo->prepare("
        SELECT id, sale_date, payment_method, net_amount, paid_amount, balance_due, status
        FROM sales
        WHERE tenant_id = ? AND customer_id = ? AND status != 'voided' AND DATE(sale_date) BETWEEN ? AND ?
        ORDER BY sale_date ASC, id ASC
    ");
    $sStmt->execute([$tenantId, $id, $from, $to]);
    $salesInRange = $sStmt->fetchAll();

    // Fetch payments in date window
    $pStmt = $pdo->prepare("
        SELECT id, payment_date, payment_method, amount, notes
        FROM customer_payments
        WHERE tenant_id = ? AND customer_id = ? AND DATE(payment_date) BETWEEN ? AND ?
        ORDER BY payment_date ASC, id ASC
    ");
    $pStmt->execute([$tenantId, $id, $from, $to]);
    $paysInRange = $pStmt->fetchAll();

    $events = [];
    foreach ($salesInRange as $s) {
        $totalBilled += (float)$s['net_amount'];
        $creditCharge = (float)$s['balance_due'] > 0
            ? (float)$s['balance_due']
            : ($s['status'] === 'outstanding' ? (float)$s['net_amount'] : 0.0);
        $events[] = [
            'ts'      => strtotime($s['sale_date']),
            'date'    => $s['sale_date'],
            'ref'     => 'INV #' . str_pad((string)$s['id'], 5, '0', STR_PAD_LEFT),
            'type'    => 'Invoice (' . $s['payment_method'] . ')',
            'notes'   => 'Bill: ' . format_money($s['net_amount']) . ((float)$s['paid_amount'] > 0 && $creditCharge > 0 ? ' · Paid: ' . format_money($s['paid_amount']) : ''),
            'debit'   => $creditCharge,
            'credit'  => 0.0,
            'sale_id' => (int)$s['id'],
        ];
    }
    foreach ($paysInRange as $p) {
        $totalPaid += (float)$p['amount'];
        $events[] = [
            'ts'      => strtotime($p['payment_date']),
            'date'    => $p['payment_date'],
            'ref'     => 'PAY #' . str_pad((string)$p['id'], 4, '0', STR_PAD_LEFT),
            'type'    => 'Payment (' . $p['payment_method'] . ')',
            'notes'   => $p['notes'] ?: 'Account settlement',
            'debit'   => 0.0,
            'credit'  => (float)$p['amount'],
            'sale_id' => 0,
        ];
    }

    usort($events, fn($a, $b) => $a['ts'] <=> $b['ts']);

    $running = $openingBalance;
    foreach ($events as $ev) {
        $periodDebits  += $ev['debit'];
        $periodCredits += $ev['credit'];
        $running = round($running + $ev['debit'] - $ev['credit'], 2);
        $ev['balance'] = $running;
        $ledgerRows[] = $ev;
    }
    $closingBalance = $running;

    // CSV Export
    if (($_GET['export'] ?? '') === 'csv') {
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="customer_statement_' . $id . '_' . $from . '_to_' . $to . '.csv"');
        $out = fopen('php://output', 'w');
        fputcsv($out, ['Statement For', $cust['name'], 'Period', "{$from} to {$to}", 'Current Account Balance', number_format((float)$cust['outstanding_balance'], 2, '.', '')]);
        fputcsv($out, []);
        fputcsv($out, ['Date', 'Reference', 'Type', 'Details', 'Credit Charge (Debit)', 'Payment (Credit)', 'Running Balance']);
        fputcsv($out, [$from, 'OPENING', 'Opening Balance', '', '', '', number_format($openingBalance, 2, '.', '')]);
        foreach ($ledgerRows as $lr) {
            fputcsv($out, [
                $lr['date'],
                $lr['ref'],
                $lr['type'],
                $lr['notes'],
                $lr['debit'] > 0 ? number_format($lr['debit'], 2, '.', '') : '',
                $lr['credit'] > 0 ? number_format($lr['credit'], 2, '.', '') : '',
                number_format($lr['balance'], 2, '.', ''),
            ]);
        }
        fclose($out);
        exit;
    }
}

$acStmt = $pdo->prepare("SELECT id, name, phone, outstanding_balance FROM customers WHERE tenant_id = ? ORDER BY name ASC");
$acStmt->execute([$tenantId]);
$allCustomers = $acStmt->fetchAll();

$waStatementUrl = '';
if ($cust && !empty($cust['phone'])) {
    $waNum = preg_replace('/\D+/', '', (string)$cust['phone']);
    if (strlen($waNum) === 10 && str_starts_with($waNum, '0')) $waNum = '94' . substr($waNum, 1);
    $waText = "*" . APP_NAME . " — Account Statement*\n"
        . "Customer: {$cust['name']}\n"
        . "Period: {$from} to {$to}\n"
        . "Opening Balance: " . format_money($openingBalance) . "\n"
        . "Credit Billed: " . format_money($periodDebits) . "\n"
        . "Payments Received: " . format_money($periodCredits) . "\n"
        . "*Current Outstanding Balance: " . format_money($cust['outstanding_balance']) . "*\n"
        . "Thank you for your business!";
    $waStatementUrl = 'https://wa.me/' . $waNum . '?text=' . rawurlencode($waText);
}

$pageTitle = page_title($cust ? ($cust['name'] . ' — Account Statement') : 'Customer Account Statement');
include __DIR__ . '/../../includes/header.php';
include __DIR__ . '/../../includes/navbar.php';
?>

<div class="page-head no-print">
    <div>
        <h1 class="page-head__title"><?= $cust ? e($cust['name']) . ' — Statement' : 'Customer Account Statement' ?></h1>
        <p class="page-head__sub">Printable credit statement with running balance, invoice ledger, and settlement history</p>
    </div>
    <div class="page-head__actions">
        <?php if ($cust): ?>
        <a href="?id=<?= $id ?>&from=<?= e($from) ?>&to=<?= e($to) ?>&export=csv" class="btn btn-outline-secondary btn-sm">Export CSV</a>
        <button type="button" class="btn btn-dark btn-sm" onclick="window.print()">Print / PDF</button>
        <?php if ($waStatementUrl): ?>
        <a href="<?= e($waStatementUrl) ?>" target="_blank" rel="noopener" class="btn btn-primary btn-sm">WhatsApp Statement</a>
        <?php endif; ?>
        <a href="payments.php?customer_id=<?= $id ?>" class="btn btn-success btn-sm">Collect Payment</a>
        <?php endif; ?>
        <a href="index.php" class="btn btn-outline-secondary btn-sm">← Customers</a>
    </div>
</div>

<section class="card no-print" style="margin-block-end:18px;">
    <div class="card-body">
        <form method="get" style="display:flex;gap:10px;align-items:end;flex-wrap:wrap;">
            <div style="flex:1;min-inline-size:240px;max-inline-size:340px;">
                <label class="form-label" for="chSelect">Customer Account</label>
                <select id="chSelect" name="id" class="form-select" onchange="this.form.submit()">
                    <option value="0">— Choose Customer —</option>
                    <?php foreach ($allCustomers as $c): ?>
                    <option value="<?= (int)$c['id'] ?>" <?= $id === (int)$c['id'] ? 'selected' : '' ?>>
                        <?= e($c['name']) ?><?= $c['phone'] ? ' (' . e($c['phone']) . ')' : '' ?>
                    </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div>
                <label class="form-label" for="stFrom">From</label>
                <input id="stFrom" type="date" name="from" class="form-control" value="<?= e($from) ?>">
            </div>
            <div>
                <label class="form-label" for="stTo">To</label>
                <input id="stTo" type="date" name="to" class="form-control" value="<?= e($to) ?>">
            </div>
            <button type="submit" class="btn btn-primary">Generate Statement</button>
        </form>
    </div>
</section>

<?php if ($cust):
    $limit = (float)($cust['credit_limit'] ?? 0);
    $avail = $limit > 0 ? max(0.0, $limit - (float)$cust['outstanding_balance']) : null;
?>
<section class="kpi-grid">
    <div class="kpi-card kpi-card--danger">
        <div>
            <div class="kpi-card__label">Current Balance Due</div>
            <div class="kpi-card__value" style="color:<?= $cust['outstanding_balance'] > 0 ? 'var(--danger)' : 'var(--success)' ?>;"><?= format_money($cust['outstanding_balance']) ?></div>
            <div class="kpi-card__meta"><?= $limit > 0 ? 'Limit: ' . format_money($limit) . ' · Avail: ' . format_money($avail) : 'No credit cap' ?></div>
        </div>
    </div>
    <div class="kpi-card kpi-card--info">
        <div>
            <div class="kpi-card__label">Opening Balance (<?= e($from) ?>)</div>
            <div class="kpi-card__value"><?= format_money($openingBalance) ?></div>
            <div class="kpi-card__meta">Carried forward into period</div>
        </div>
    </div>
    <div class="kpi-card kpi-card--primary">
        <div>
            <div class="kpi-card__label">Period Credit Billed</div>
            <div class="kpi-card__value"><?= format_money($periodDebits) ?></div>
            <div class="kpi-card__meta">Total invoiced: <?= format_money($totalBilled) ?></div>
        </div>
    </div>
    <div class="kpi-card kpi-card--success">
        <div>
            <div class="kpi-card__label">Period Settlements</div>
            <div class="kpi-card__value" style="color:var(--success);"><?= format_money($periodCredits) ?></div>
            <div class="kpi-card__meta">Period closing: <?= format_money($closingBalance) ?></div>
        </div>
    </div>
</section>

<section class="card">
    <div class="card-header">
        <div>
            <h2 class="card-header__title"><?= e(APP_NAME) ?> — Statement of Account</h2>
            <div style="font-size:0.78rem;color:var(--muted);">
                <?= e($cust['name']) ?><?= $cust['company_name'] ? ' (' . e($cust['company_name']) . ')' : '' ?>
                &middot; <?= e($cust['phone'] ?: 'No phone') ?>
                &middot; Period: <?= date('d M Y', strtotime($from)) ?> to <?= date('d M Y', strtotime($to)) ?>
            </div>
        </div>
        <span class="toolbar-meta"><?= count($ledgerRows) ?> entries</span>
    </div>

    <div class="table-responsive" tabindex="0" role="region" aria-label="Customer account statement">
        <table class="table table-stack">
            <thead>
                <tr>
                    <th>Date</th>
                    <th>Reference</th>
                    <th>Description</th>
                    <th style="text-align:end;">Debit (Credit Sale)</th>
                    <th style="text-align:end;">Credit (Payment)</th>
                    <th style="text-align:end;">Running Balance</th>
                </tr>
            </thead>
            <tbody>
                <tr style="background:var(--surface-subtle);font-weight:600;">
                    <td class="mono"><?= date('d M Y', strtotime($from)) ?></td>
                    <td class="mono">OPENING</td>
                    <td>Balance Brought Forward</td>
                    <td class="cell-num">—</td>
                    <td class="cell-num">—</td>
                    <td class="cell-num"><?= format_money($openingBalance) ?></td>
                </tr>
                <?php if (empty($ledgerRows)): ?>
                <tr><td colspan="6" style="text-align:center;color:var(--muted);padding:24px;">No account activity in this date range.</td></tr>
                <?php else: foreach ($ledgerRows as $lr): ?>
                <tr>
                    <td data-label="Date" class="mono" style="color:var(--muted);font-size:0.8rem;"><?= date('d M Y', strtotime($lr['date'])) ?></td>
                    <td data-label="Ref" class="mono cell-primary">
                        <?php if ($lr['sale_id'] > 0): ?>
                        <a href="<?= BASE_URL ?>/modules/sales/receipt.php?sale_id=<?= $lr['sale_id'] ?>"><?= e($lr['ref']) ?></a>
                        <?php else: ?>
                        <?= e($lr['ref']) ?>
                        <?php endif; ?>
                    </td>
                    <td data-label="Description">
                        <div class="cell-primary" style="font-weight:500;"><?= e($lr['type']) ?></div>
                        <div class="cell-sub"><?= e($lr['notes']) ?></div>
                    </td>
                    <td data-label="Debit" class="cell-num" style="color:var(--danger);"><?= $lr['debit'] > 0 ? format_money($lr['debit']) : '—' ?></td>
                    <td data-label="Credit" class="cell-num" style="color:var(--success);font-weight:600;"><?= $lr['credit'] > 0 ? format_money($lr['credit']) : '—' ?></td>
                    <td data-label="Balance" class="cell-num cell-primary"><?= format_money($lr['balance']) ?></td>
                </tr>
                <?php endforeach; endif; ?>
                <tr style="background:var(--surface-subtle);font-weight:800;border-top:2px solid var(--border);">
                    <td colspan="3">Period Totals &amp; Closing Statement Balance</td>
                    <td class="cell-num" style="color:var(--danger);"><?= format_money($periodDebits) ?></td>
                    <td class="cell-num" style="color:var(--success);"><?= format_money($periodCredits) ?></td>
                    <td class="cell-num" style="color:var(--primary);"><?= format_money($closingBalance) ?></td>
                </tr>
            </tbody>
        </table>
    </div>
</section>
<?php endif; ?>

<?php include __DIR__ . '/../../includes/footer.php'; ?>
