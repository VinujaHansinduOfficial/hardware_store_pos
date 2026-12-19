<?php
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/helpers.php';

use App\Core\Auth;
use App\Core\Flash;
use App\Core\TenantScope;
use App\Services\AuditService;

Auth::requirePermission($pdo, 'reports.view');
$tenantId = TenantScope::id($pdo);

// Update store Tax / VAT & Inventory Settings (Admin/Manager)
if (is_post() && ($_POST['action'] ?? '') === 'save_tax_settings') {
    Auth::requirePermission($pdo, 'users.manage');
    $taxLabel = trim((string)($_POST['tax_label'] ?? 'VAT')) ?: 'VAT';
    $taxRate  = max(0.0, min(50.0, (float)($_POST['tax_rate'] ?? 0)));
    $taxReg   = trim((string)($_POST['tax_reg_no'] ?? ''));
    $allowNeg = isset($_POST['allow_negative_stock']) ? 1 : 0;

    $up = $pdo->prepare("
        INSERT INTO store_settings (tenant_id, setting_key, setting_value)
        VALUES (?, ?, ?)
        ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)
    ");
    $up->execute([$tenantId, 'tax_label', $taxLabel]);
    $up->execute([$tenantId, 'tax_rate', number_format($taxRate, 2, '.', '')]);
    $up->execute([$tenantId, 'tax_reg_no', $taxReg]);
    $up->execute([$tenantId, 'allow_negative_stock', (string)$allowNeg]);
    $up->execute([$tenantId, 'receipt_header', trim((string)($_POST['receipt_header'] ?? 'Hardware & Building Supplies'))]);
    $up->execute([$tenantId, 'receipt_address', trim((string)($_POST['receipt_address'] ?? ''))]);
    $up->execute([$tenantId, 'receipt_phone', trim((string)($_POST['receipt_phone'] ?? ''))]);
    $up->execute([$tenantId, 'receipt_footer', trim((string)($_POST['receipt_footer'] ?? 'Thank you for your purchase!'))]);
    $up->execute([$tenantId, 'receipt_show_sku', isset($_POST['receipt_show_sku']) ? '1' : '0']);

    AuditService::log($pdo, 'settings.tax_update', 'store_settings', $tenantId, [
        'tax_label' => $taxLabel,
        'tax_rate'  => $taxRate,
        'allow_negative_stock' => (bool)$allowNeg,
    ]);
    Flash::set('success', "Store tax & stock policy updated ({$taxLabel} {$taxRate}%).");
    redirect('tax_ledger.php');
}

$from = $_GET['from'] ?? date('Y-m-01');
$to   = $_GET['to']   ?? date('Y-m-d');
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $from)) $from = date('Y-m-01');
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $to))   $to   = date('Y-m-d');

$setStmt = $pdo->prepare("SELECT setting_key, setting_value FROM store_settings WHERE tenant_id = ?");
$setStmt->execute([$tenantId]);
$kv = [];
foreach ($setStmt->fetchAll() as $sr) {
    $kv[$sr['setting_key']] = $sr['setting_value'];
}
$settings = [
    'tax_label'            => $kv['tax_label'] ?? 'VAT',
    'tax_rate'             => (float)($kv['tax_rate'] ?? 0.0),
    'tax_reg_no'           => $kv['tax_reg_no'] ?? '',
    'allow_negative_stock' => (int)($kv['allow_negative_stock'] ?? 0),
    'receipt_header'       => $kv['receipt_header'] ?? 'Hardware & Building Supplies',
    'receipt_address'      => $kv['receipt_address'] ?? '',
    'receipt_phone'        => $kv['receipt_phone'] ?? '',
    'receipt_footer'       => $kv['receipt_footer'] ?? 'Thank you for your purchase!',
    'receipt_show_sku'     => ($kv['receipt_show_sku'] ?? '1') === '1',
];

$stmt = $pdo->prepare("
    SELECT s.id, s.sale_date, s.payment_method, s.price_tier, s.status,
           s.total_amount, s.bill_discount, s.tax_rate, s.tax_amount, s.net_amount,
           COALESCE(c.name, 'Walk-in Customer') AS customer_name
    FROM sales s
    LEFT JOIN customers c ON c.id = s.customer_id
    WHERE s.tenant_id = ? AND DATE(s.sale_date) BETWEEN ? AND ?
    ORDER BY s.sale_date DESC, s.id DESC
");
$stmt->execute([$tenantId, $from, $to]);
$rows = $stmt->fetchAll();

// Exportable CSV ledger
if (($_GET['export'] ?? '') === 'csv') {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="tax_sales_ledger_' . $from . '_to_' . $to . '.csv"');
    $out = fopen('php://output', 'w');
    fputcsv($out, ['Invoice #', 'Date', 'Customer', 'Status', 'Payment Method', 'Tier', 'Subtotal', 'Bill Discount', 'Taxable Base', 'Tax Rate (%)', 'Tax / VAT', 'Net Total']);
    foreach ($rows as $r) {
        $taxable = max(0, (float)$r['total_amount'] - (float)$r['bill_discount']);
        fputcsv($out, [
            '#' . str_pad((string)$r['id'], 5, '0', STR_PAD_LEFT),
            $r['sale_date'],
            $r['customer_name'],
            $r['status'],
            $r['payment_method'],
            $r['price_tier'] ?? 'retail',
            number_format((float)$r['total_amount'], 2, '.', ''),
            number_format((float)$r['bill_discount'], 2, '.', ''),
            number_format($taxable, 2, '.', ''),
            number_format((float)$r['tax_rate'], 2, '.', ''),
            number_format((float)$r['tax_amount'], 2, '.', ''),
            number_format((float)$r['net_amount'], 2, '.', ''),
        ]);
    }
    fclose($out);
    exit;
}

$activeRows = array_filter($rows, fn($r) => !in_array($r['status'], ['voided', 'refunded'], true));
$grossSales = array_sum(array_column($activeRows, 'total_amount'));
$totalDisc  = array_sum(array_column($activeRows, 'bill_discount'));
$totalTax   = array_sum(array_column($activeRows, 'tax_amount'));
$totalNet   = array_sum(array_column($activeRows, 'net_amount'));

$pageTitle = page_title('Tax / VAT & Exportable Ledger');
include __DIR__ . '/../../includes/header.php';
include __DIR__ . '/../../includes/navbar.php';
?>

<div class="page-head">
    <div>
        <h1 class="page-head__title">Tax / VAT &amp; Exportable Ledger</h1>
        <p class="page-head__sub">Configure store VAT/GST rate, inspect taxable sales, and export CSV/PDF accounting ledgers</p>
    </div>
    <div class="page-head__actions no-print">
        <a href="?from=<?= e($from) ?>&to=<?= e($to) ?>&export=csv" class="btn btn-primary btn-sm">Export CSV Ledger</a>
        <button type="button" class="btn btn-dark btn-sm" onclick="window.print()">Print / Save PDF</button>
    </div>
</div>

<?php include __DIR__ . '/_nav.php'; ?>

<section class="kpi-grid">
    <div class="kpi-card kpi-card--primary">
        <div>
            <div class="kpi-card__label">Net Sales (Excl. Voided)</div>
            <div class="kpi-card__value"><?= format_money($totalNet) ?></div>
            <div class="kpi-card__meta"><?= count($activeRows) ?> active invoices</div>
        </div>
    </div>
    <div class="kpi-card kpi-card--info">
        <div>
            <div class="kpi-card__label">Taxable Base</div>
            <div class="kpi-card__value"><?= format_money(max(0, $grossSales - $totalDisc)) ?></div>
            <div class="kpi-card__meta">Discounts: <?= format_money($totalDisc) ?></div>
        </div>
    </div>
    <div class="kpi-card kpi-card--warning">
        <div>
            <div class="kpi-card__label"><?= e($settings['tax_label']) ?> Collected</div>
            <div class="kpi-card__value" style="color:var(--primary);"><?= format_money($totalTax) ?></div>
            <div class="kpi-card__meta">Current rate: <?= format_qty($settings['tax_rate']) ?>%<?= $settings['tax_reg_no'] ? ' · Reg: ' . e($settings['tax_reg_no']) : '' ?></div>
        </div>
    </div>
</section>

<?php if (Auth::can($pdo, 'users.manage')): ?>
<section class="card no-print" style="margin-block-end:18px;">
    <div class="card-header"><h2 class="card-header__title">Store Tax / VAT &amp; Stock Policy Settings</h2></div>
    <div class="card-body">
        <form method="post" style="display:flex;gap:12px;flex-wrap:wrap;align-items:end;">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="save_tax_settings">
            <div>
                <label class="form-label" for="taxLbl">Tax Label</label>
                <input id="taxLbl" type="text" name="tax_label" class="form-control" value="<?= e($settings['tax_label']) ?>" style="width:120px;" required>
            </div>
            <div>
                <label class="form-label" for="taxRate">Default Tax Rate (%)</label>
                <input id="taxRate" type="number" name="tax_rate" class="form-control mono" min="0" max="50" step="0.01" value="<?= e($settings['tax_rate']) ?>" style="width:140px;" required>
            </div>
            <div>
                <label class="form-label" for="taxReg">Tax / VAT Reg #</label>
                <input id="taxReg" type="text" name="tax_reg_no" class="form-control mono" value="<?= e($settings['tax_reg_no'] ?? '') ?>" placeholder="Optional TIN/VAT #" style="width:200px;">
            </div>
            <div style="display:flex;align-items:center;gap:8px;padding-bottom:8px;">
                <input id="allowNeg" type="checkbox" name="allow_negative_stock" value="1" <?= !empty($settings['allow_negative_stock']) ? 'checked' : '' ?> style="width:17px;height:17px;accent-color:var(--primary);">
                <label for="allowNeg" style="font-size:0.84rem;font-weight:600;margin:0;cursor:pointer;">Allow negative stock on server</label>
            </div>
            <div style="flex-basis:100%;height:1px;background:var(--border);margin:4px 0;"></div>
            <div>
                <label class="form-label" for="rcHdr">Receipt Header Subtitle</label>
                <input id="rcHdr" type="text" name="receipt_header" class="form-control" value="<?= e($settings['receipt_header']) ?>" style="width:220px;">
            </div>
            <div>
                <label class="form-label" for="rcAddr">Store Address (Receipt / A4)</label>
                <input id="rcAddr" type="text" name="receipt_address" class="form-control" value="<?= e($settings['receipt_address']) ?>" style="width:240px;" placeholder="Street, City">
            </div>
            <div>
                <label class="form-label" for="rcPhone">Store Phone</label>
                <input id="rcPhone" type="text" name="receipt_phone" class="form-control mono" value="<?= e($settings['receipt_phone']) ?>" style="width:150px;">
            </div>
            <div style="flex:1;min-inline-size:240px;">
                <label class="form-label" for="rcFoot">Receipt Footer Terms</label>
                <input id="rcFoot" type="text" name="receipt_footer" class="form-control" value="<?= e($settings['receipt_footer']) ?>">
            </div>
            <div style="display:flex;align-items:center;gap:8px;padding-bottom:8px;">
                <input id="rcSku" type="checkbox" name="receipt_show_sku" value="1" <?= !empty($settings['receipt_show_sku']) ? 'checked' : '' ?> style="width:17px;height:17px;accent-color:var(--primary);">
                <label for="rcSku" style="font-size:0.84rem;font-weight:600;margin:0;cursor:pointer;">Show SKUs on A4 Invoice</label>
            </div>
            <button type="submit" class="btn btn-dark">Save Settings</button>
        </form>
    </div>
</section>
<?php endif; ?>

<section class="card">
    <div class="card-header">
        <h2 class="card-header__title">Sales &amp; Tax Ledger (<?= e($from) ?> to <?= e($to) ?>)</h2>
        <form method="get" class="no-print" style="display:flex;gap:8px;align-items:center;flex-wrap:wrap;">
            <input type="date" name="from" value="<?= e($from) ?>" class="form-control" style="height:32px;width:auto;">
            <span>to</span>
            <input type="date" name="to" value="<?= e($to) ?>" class="form-control" style="height:32px;width:auto;">
            <button type="submit" class="btn btn-sm btn-secondary">Filter</button>
        </form>
    </div>
    <?php if (empty($rows)): ?>
    <div class="empty-state">
        <div class="empty-state__title">No invoices in this date range</div>
        <div class="empty-state__desc">Adjust the start/end date above to view or export historical transactions.</div>
    </div>
    <?php else: ?>
    <div class="table-responsive" tabindex="0" role="region" aria-label="Tax ledger table">
        <table class="table table-stack">
            <thead>
                <tr>
                    <th>Invoice</th>
                    <th>Date</th>
                    <th>Customer</th>
                    <th>Status</th>
                    <th style="text-align:end;">Subtotal</th>
                    <th style="text-align:end;">Discount</th>
                    <th style="text-align:end;"><?= e($settings['tax_label']) ?></th>
                    <th style="text-align:end;">Net Total</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($rows as $r): ?>
                <tr>
                    <td data-label="Invoice" class="mono"><a href="<?= BASE_URL ?>/modules/sales/receipt.php?sale_id=<?= (int)$r['id'] ?>">#<?= str_pad((string)$r['id'], 5, '0', STR_PAD_LEFT) ?></a></td>
                    <td data-label="Date" class="mono" style="font-size:0.8rem;color:var(--muted);"><?= date('d M Y H:i', strtotime($r['sale_date'])) ?></td>
                    <td data-label="Customer"><?= e($r['customer_name']) ?></td>
                    <td data-label="Status"><span class="sku-chip"><?= strtoupper(e($r['status'])) ?></span></td>
                    <td data-label="Subtotal" class="cell-num"><?= format_money($r['total_amount']) ?></td>
                    <td data-label="Discount" class="cell-num" style="color:var(--danger);"><?= (float)$r['bill_discount'] > 0 ? '− ' . format_money($r['bill_discount']) : '—' ?></td>
                    <td data-label="Tax" class="cell-num"><?= format_money($r['tax_amount']) ?></td>
                    <td data-label="Net Total" class="cell-num cell-primary"><?= format_money($r['net_amount']) ?></td>
                </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <?php endif; ?>
</section>

<?php include __DIR__ . '/../../includes/footer.php'; ?>
