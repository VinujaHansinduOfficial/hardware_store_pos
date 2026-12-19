<?php
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/helpers.php';

use App\Core\Auth;
use App\Core\TenantScope;

Auth::requirePermission($pdo, 'suppliers.manage');
$tenantId = TenantScope::id($pdo);

$id   = (int)($_GET['id'] ?? 0);
$from = $_GET['from'] ?? date('Y-m-01', strtotime('-2 months'));
$to   = $_GET['to']   ?? date('Y-m-d');
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $from)) $from = date('Y-m-01', strtotime('-2 months'));
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $to))   $to   = date('Y-m-d');

$sup = $id > 0 ? TenantScope::find($pdo, 'suppliers', $id, $tenantId) : null;
$ledgerRows     = [];
$openingPayable = 0.0;
$periodInvoices = 0.0;
$periodPayments = 0.0;
$closingPayable = 0.0;

if ($sup) {
    // Opening payable prior to $from (GRNs received - supplier payments)
    $opGrnStmt = $pdo->prepare("
        SELECT COALESCE(SUM(g.total_received_value), 0)
        FROM grns g
        JOIN purchases po ON po.id = g.purchase_id
        WHERE po.tenant_id = ? AND po.supplier_id = ? AND DATE(g.received_date) < ?
    ");
    $opGrnStmt->execute([$tenantId, $id, $from]);
    $opGrns = (float)$opGrnStmt->fetchColumn();

    $opPayStmt = $pdo->prepare("
        SELECT COALESCE(SUM(amount), 0)
        FROM supplier_payments
        WHERE tenant_id = ? AND supplier_id = ? AND DATE(payment_date) < ?
    ");
    $opPayStmt->execute([$tenantId, $id, $from]);
    $opPays = (float)$opPayStmt->fetchColumn();

    $openingPayable = max(0.0, round($opGrns - $opPays, 2));

    // GRNs / Supplier invoices in range
    $gStmt = $pdo->prepare("
        SELECT g.id, g.purchase_id, g.grn_number, g.supplier_invoice_no, g.received_date, g.total_received_value, po.po_number
        FROM grns g
        JOIN purchases po ON po.id = g.purchase_id
        WHERE po.tenant_id = ? AND po.supplier_id = ? AND DATE(g.received_date) BETWEEN ? AND ?
        ORDER BY g.received_date ASC, g.id ASC
    ");
    $gStmt->execute([$tenantId, $id, $from, $to]);
    $grnsInRange = $gStmt->fetchAll();

    // Supplier payments in range
    $pStmt = $pdo->prepare("
        SELECT id, payment_date, payment_method, amount, notes
        FROM supplier_payments
        WHERE tenant_id = ? AND supplier_id = ? AND DATE(payment_date) BETWEEN ? AND ?
        ORDER BY payment_date ASC, id ASC
    ");
    $pStmt->execute([$tenantId, $id, $from, $to]);
    $paysInRange = $pStmt->fetchAll();

    $events = [];
    foreach ($grnsInRange as $g) {
        $events[] = [
            'ts'    => strtotime($g['received_date']),
            'date'  => $g['received_date'],
            'ref'   => $g['grn_number'],
            'type'  => 'Goods Received (' . $g['po_number'] . ')',
            'notes' => !empty($g['supplier_invoice_no']) ? 'Supplier Inv: ' . $g['supplier_invoice_no'] : 'Purchase receipt',
            'bill'  => (float)$g['total_received_value'],
            'paid'  => 0.0,
            'po_id' => (int)$g['purchase_id'],
        ];
    }
    foreach ($paysInRange as $p) {
        $events[] = [
            'ts'    => strtotime($p['payment_date']),
            'date'  => $p['payment_date'],
            'ref'   => 'DISB #' . str_pad((string)$p['id'], 4, '0', STR_PAD_LEFT),
            'type'  => 'Payment (' . $p['payment_method'] . ')',
            'notes' => $p['notes'] ?: 'Supplier disbursement',
            'bill'  => 0.0,
            'paid'  => (float)$p['amount'],
            'po_id' => 0,
        ];
    }

    usort($events, fn($a, $b) => $a['ts'] <=> $b['ts']);

    $running = $openingPayable;
    foreach ($events as $ev) {
        $periodInvoices += $ev['bill'];
        $periodPayments += $ev['paid'];
        $running = round($running + $ev['bill'] - $ev['paid'], 2);
        $ev['balance'] = $running;
        $ledgerRows[] = $ev;
    }
    $closingPayable = $running;

    // CSV Export
    if (($_GET['export'] ?? '') === 'csv') {
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="supplier_statement_' . $id . '_' . $from . '_to_' . $to . '.csv"');
        $out = fopen('php://output', 'w');
        fputcsv($out, ['Supplier Statement', $sup['name'], 'Period', "{$from} to {$to}", 'Current Payable', number_format((float)$sup['outstanding_balance'], 2, '.', '')]);
        fputcsv($out, []);
        fputcsv($out, ['Date', 'Reference', 'Type', 'Details', 'Invoice / GRN', 'Payment Made', 'Running Payable']);
        fputcsv($out, [$from, 'OPENING', 'Opening Payable', '', '', '', number_format($openingPayable, 2, '.', '')]);
        foreach ($ledgerRows as $lr) {
            fputcsv($out, [
                $lr['date'],
                $lr['ref'],
                $lr['type'],
                $lr['notes'],
                $lr['bill'] > 0 ? number_format($lr['bill'], 2, '.', '') : '',
                $lr['paid'] > 0 ? number_format($lr['paid'], 2, '.', '') : '',
                number_format($lr['balance'], 2, '.', ''),
            ]);
        }
        fclose($out);
        exit;
    }
}

$asStmt = $pdo->prepare("SELECT id, name, phone FROM suppliers WHERE tenant_id = ? ORDER BY name ASC");
$asStmt->execute([$tenantId]);
$allSuppliers = $asStmt->fetchAll();

$pageTitle = page_title($sup ? ($sup['name'] . ' — Supplier Statement') : 'Supplier Account Statement');
include __DIR__ . '/../../includes/header.php';
include __DIR__ . '/../../includes/navbar.php';
?>

<div class="page-head no-print">
    <div>
        <h1 class="page-head__title"><?= $sup ? e($sup['name']) . ' — Statement' : 'Supplier Account Statement' ?></h1>
        <p class="page-head__sub">Printable payable ledger combining GRNs, supplier invoices, and disbursements</p>
    </div>
    <div class="page-head__actions">
        <?php if ($sup): ?>
        <a href="?id=<?= $id ?>&from=<?= e($from) ?>&to=<?= e($to) ?>&export=csv" class="btn btn-outline-secondary btn-sm">Export CSV</a>
        <button type="button" class="btn btn-dark btn-sm" onclick="window.print()">Print / PDF</button>
        <a href="payments.php?supplier_id=<?= $id ?>" class="btn btn-primary btn-sm">Pay Supplier</a>
        <?php endif; ?>
        <a href="index.php" class="btn btn-outline-secondary btn-sm">← Suppliers</a>
    </div>
</div>

<section class="card no-print" style="margin-block-end:18px;">
    <div class="card-body">
        <form method="get" style="display:flex;gap:10px;align-items:end;flex-wrap:wrap;">
            <div style="flex:1;min-inline-size:240px;max-inline-size:340px;">
                <label class="form-label" for="shSelect">Supplier Account</label>
                <select id="shSelect" name="id" class="form-select" onchange="this.form.submit()">
                    <option value="0">— Choose Supplier —</option>
                    <?php foreach ($allSuppliers as $s): ?>
                    <option value="<?= (int)$s['id'] ?>" <?= $id === (int)$s['id'] ? 'selected' : '' ?>>
                        <?= e($s['name']) ?><?= $s['phone'] ? ' (' . e($s['phone']) . ')' : '' ?>
                    </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div>
                <label class="form-label" for="supFrom">From</label>
                <input id="supFrom" type="date" name="from" class="form-control" value="<?= e($from) ?>">
            </div>
            <div>
                <label class="form-label" for="supTo">To</label>
                <input id="supTo" type="date" name="to" class="form-control" value="<?= e($to) ?>">
            </div>
            <button type="submit" class="btn btn-primary">Generate Statement</button>
        </form>
    </div>
</section>

<?php if ($sup): ?>
<section class="kpi-grid">
    <div class="kpi-card kpi-card--danger">
        <div>
            <div class="kpi-card__label">Current Payable Balance</div>
            <div class="kpi-card__value" style="color:<?= $sup['outstanding_balance'] > 0 ? 'var(--danger)' : 'var(--success)' ?>;"><?= format_money($sup['outstanding_balance']) ?></div>
            <div class="kpi-card__meta"><?= e($sup['phone'] ?: 'No phone') ?></div>
        </div>
    </div>
    <div class="kpi-card kpi-card--info">
        <div>
            <div class="kpi-card__label">Opening Payable (<?= e($from) ?>)</div>
            <div class="kpi-card__value"><?= format_money($openingPayable) ?></div>
            <div class="kpi-card__meta">Brought forward</div>
        </div>
    </div>
    <div class="kpi-card kpi-card--primary">
        <div>
            <div class="kpi-card__label">Goods Received / Billed</div>
            <div class="kpi-card__value"><?= format_money($periodInvoices) ?></div>
            <div class="kpi-card__meta">Posted via GRN</div>
        </div>
    </div>
    <div class="kpi-card kpi-card--success">
        <div>
            <div class="kpi-card__label">Payments Made</div>
            <div class="kpi-card__value" style="color:var(--success);"><?= format_money($periodPayments) ?></div>
            <div class="kpi-card__meta">Closing payable: <?= format_money($closingPayable) ?></div>
        </div>
    </div>
</section>

<section class="card">
    <div class="card-header">
        <div>
            <h2 class="card-header__title"><?= e(APP_NAME) ?> — Supplier Account Statement</h2>
            <div style="font-size:0.78rem;color:var(--muted);">
                <?= e($sup['name']) ?> &middot; Period: <?= date('d M Y', strtotime($from)) ?> to <?= date('d M Y', strtotime($to)) ?>
            </div>
        </div>
        <span class="toolbar-meta"><?= count($ledgerRows) ?> entries</span>
    </div>
    <div class="table-responsive" tabindex="0" role="region" aria-label="Supplier statement">
        <table class="table table-stack">
            <thead>
                <tr>
                    <th>Date</th>
                    <th>Reference</th>
                    <th>Description</th>
                    <th style="text-align:end;">GRN / Invoice</th>
                    <th style="text-align:end;">Payment Made</th>
                    <th style="text-align:end;">Running Payable</th>
                </tr>
            </thead>
            <tbody>
                <tr style="background:var(--surface-subtle);font-weight:600;">
                    <td class="mono"><?= date('d M Y', strtotime($from)) ?></td>
                    <td class="mono">OPENING</td>
                    <td>Payable Balance Brought Forward</td>
                    <td class="cell-num">—</td>
                    <td class="cell-num">—</td>
                    <td class="cell-num"><?= format_money($openingPayable) ?></td>
                </tr>
                <?php if (empty($ledgerRows)): ?>
                <tr><td colspan="6" style="text-align:center;color:var(--muted);padding:24px;">No supplier activity in this date range.</td></tr>
                <?php else: foreach ($ledgerRows as $lr): ?>
                <tr>
                    <td data-label="Date" class="mono" style="color:var(--muted);font-size:0.8rem;"><?= date('d M Y', strtotime($lr['date'])) ?></td>
                    <td data-label="Ref" class="mono cell-primary">
                        <?php if ($lr['po_id'] > 0): ?>
                        <a href="<?= BASE_URL ?>/modules/purchases/view.php?id=<?= $lr['po_id'] ?>"><?= e($lr['ref']) ?></a>
                        <?php else: ?>
                        <?= e($lr['ref']) ?>
                        <?php endif; ?>
                    </td>
                    <td data-label="Description">
                        <div class="cell-primary" style="font-weight:500;"><?= e($lr['type']) ?></div>
                        <div class="cell-sub"><?= e($lr['notes']) ?></div>
                    </td>
                    <td data-label="Billed" class="cell-num" style="color:var(--danger);"><?= $lr['bill'] > 0 ? format_money($lr['bill']) : '—' ?></td>
                    <td data-label="Paid" class="cell-num" style="color:var(--success);font-weight:600;"><?= $lr['paid'] > 0 ? format_money($lr['paid']) : '—' ?></td>
                    <td data-label="Payable" class="cell-num cell-primary"><?= format_money($lr['balance']) ?></td>
                </tr>
                <?php endforeach; endif; ?>
                <tr style="background:var(--surface-subtle);font-weight:800;border-top:2px solid var(--border);">
                    <td colspan="3">Period Totals &amp; Closing Payable</td>
                    <td class="cell-num" style="color:var(--danger);"><?= format_money($periodInvoices) ?></td>
                    <td class="cell-num" style="color:var(--success);"><?= format_money($periodPayments) ?></td>
                    <td class="cell-num" style="color:var(--primary);"><?= format_money($closingPayable) ?></td>
                </tr>
            </tbody>
        </table>
    </div>
</section>
<?php endif; ?>

<?php include __DIR__ . '/../../includes/footer.php'; ?>
