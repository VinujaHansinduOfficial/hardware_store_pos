<?php
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/helpers.php';
$pageTitle = page_title('Sales History');

// ── Filters ──────────────────────────────────────────────
$search     = trim($_GET['search']    ?? '');
$status     = $_GET['status']         ?? '';
$payment    = $_GET['payment']        ?? '';
$date_from  = $_GET['date_from']      ?? '';
$date_to    = $_GET['date_to']        ?? '';

// ── Query ─────────────────────────────────────────────────
$where  = ['1=1'];
$params = [];

if ($search !== '') {
    $where[]  = '(s.id LIKE ? OR c.name LIKE ? OR c.phone LIKE ?)';
    $like     = '%' . $search . '%';
    $params[] = $like; $params[] = $like; $params[] = $like;
}
if ($status !== '') {
    $where[]  = 's.status = ?';
    $params[] = $status;
}
if ($payment !== '') {
    $where[]  = 's.payment_method = ?';
    $params[] = $payment;
}
if ($date_from !== '') {
    $where[]  = 'DATE(s.sale_date) >= ?';
    $params[] = $date_from;
}
if ($date_to !== '') {
    $where[]  = 'DATE(s.sale_date) <= ?';
    $params[] = $date_to;
}

$whereSQL = implode(' AND ', $where);

$salesStmt = $pdo->prepare("
    SELECT s.*,
           c.name  AS customer_name,
           c.phone AS customer_phone,
           (SELECT COUNT(*) FROM sale_items si WHERE si.sale_id = s.id) AS item_count
    FROM   sales s
    LEFT JOIN customers c ON c.id = s.customer_id
    WHERE  {$whereSQL}
    ORDER  BY s.sale_date DESC
    LIMIT  500
");
$salesStmt->execute($params);
$sales = $salesStmt->fetchAll();

$total_sales   = count($sales);
$total_revenue = array_sum(array_column($sales, 'net_amount'));
$total_disc    = array_sum(array_column($sales, 'bill_discount'));
$has_filters   = ($search !== '' || $status !== '' || $payment !== '' || $date_from !== '' || $date_to !== '');

$methods = $pdo->query("SELECT DISTINCT payment_method FROM sales ORDER BY payment_method")->fetchAll(PDO::FETCH_COLUMN);

include __DIR__ . '/../../includes/header.php';
include __DIR__ . '/../../includes/navbar.php';
?>

<style>
.filter-form {
    display: grid;
    grid-template-columns: 1.5fr repeat(4, minmax(120px, 1fr)) auto;
    gap: 12px;
    align-items: end;
}
@media (max-width: 1024px) {
    .filter-form { grid-template-columns: repeat(2, minmax(0, 1fr)); }
}
@media (max-width: 560px) {
    .filter-form { grid-template-columns: 1fr; }
}
</style>

<!-- Page header -->
<div class="page-head">
    <div>
        <h1 class="page-head__title">Sales History</h1>
        <p class="page-head__sub">Browse, filter, and reprint receipts for recorded sales</p>
    </div>
    <div class="page-head__actions">
        <a href="<?= BASE_URL ?>/modules/sales/pos.php" class="btn btn-primary">New Sale</a>
    </div>
</div>

<!-- Summary KPIs -->
<section class="kpi-grid" aria-label="Filtered sales summary">
    <div class="kpi-card kpi-card--info">
        <div>
            <div class="kpi-card__label">Total Sales</div>
            <div class="kpi-card__value"><?= number_format($total_sales) ?></div>
            <div class="kpi-card__meta"><?= $has_filters ? 'Matching active filters' : 'Latest 500 records' ?></div>
        </div>
    </div>
    <div class="kpi-card kpi-card--primary">
        <div>
            <div class="kpi-card__label">Total Revenue</div>
            <div class="kpi-card__value" style="color:var(--primary);"><?= format_money($total_revenue) ?></div>
            <div class="kpi-card__meta">Net collected / billed</div>
        </div>
    </div>
    <div class="kpi-card kpi-card--danger">
        <div>
            <div class="kpi-card__label">Bill Discounts</div>
            <div class="kpi-card__value" style="color:var(--danger);"><?= format_money($total_disc) ?></div>
            <div class="kpi-card__meta">Total bill-level discounts</div>
        </div>
    </div>
</section>

<!-- Filters -->
<section class="card" style="margin-block-end:18px;" aria-label="Filter sales">
    <div class="card-body">
        <form method="get" class="filter-form">
            <div>
                <label class="form-label" for="shSearch">Search</label>
                <input id="shSearch" type="search" name="search" class="form-control" value="<?= e($search) ?>" placeholder="Sale ID, customer or phone…">
            </div>
            <div>
                <label class="form-label" for="shStatus">Status</label>
                <select id="shStatus" name="status" class="form-select">
                    <option value="">All Statuses</option>
                    <option value="completed"   <?= $status === 'completed'   ? 'selected' : '' ?>>Completed</option>
                    <option value="outstanding" <?= $status === 'outstanding' ? 'selected' : '' ?>>Outstanding</option>
                    <option value="refunded"    <?= $status === 'refunded'    ? 'selected' : '' ?>>Refunded</option>
                    <option value="voided"      <?= $status === 'voided'      ? 'selected' : '' ?>>Voided</option>
                </select>
            </div>
            <div>
                <label class="form-label" for="shPayment">Payment</label>
                <select id="shPayment" name="payment" class="form-select">
                    <option value="">All Methods</option>
                    <?php foreach ($methods as $m): ?>
                    <option value="<?= e($m) ?>" <?= $payment === $m ? 'selected' : '' ?>><?= e($m) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div>
                <label class="form-label" for="shFrom">From</label>
                <input id="shFrom" type="date" name="date_from" class="form-control" value="<?= e($date_from) ?>">
            </div>
            <div>
                <label class="form-label" for="shTo">To</label>
                <input id="shTo" type="date" name="date_to" class="form-control" value="<?= e($date_to) ?>">
            </div>
            <div class="module-actions">
                <button type="submit" class="btn btn-primary">Filter</button>
                <?php if ($has_filters): ?>
                <a href="history.php" class="btn btn-secondary">Reset</a>
                <?php endif; ?>
            </div>
        </form>
    </div>
</section>

<!-- Sales Table -->
<section class="card" aria-labelledby="salesHistoryHeading">
    <div class="card-header">
        <h2 class="card-header__title" id="salesHistoryHeading">
            Recorded Sales
            <span class="toolbar-meta" style="margin-inline-start:8px;"><?= number_format($total_sales) ?> result<?= $total_sales === 1 ? '' : 's' ?></span>
        </h2>
        <?php if ($total_sales === 500): ?>
        <span class="status-badge status-badge--warning">Capped at 500 — narrow filters</span>
        <?php endif; ?>
    </div>

    <?php if (empty($sales)): ?>
    <div class="empty-state">
        <div class="empty-state__icon" aria-hidden="true">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M14 2H6a2 2 0 00-2 2v16a2 2 0 002 2h12a2 2 0 002-2V8z"/><polyline points="14 2 14 8 20 8"/></svg>
        </div>
        <div class="empty-state__title">No sales found</div>
        <div class="empty-state__desc"><?= $has_filters ? 'Try clearing or adjusting your search filters.' : 'No sales have been recorded yet.' ?></div>
        <?php if ($has_filters): ?>
        <a href="history.php" class="btn btn-secondary btn-sm">Clear Filters</a>
        <?php endif; ?>
    </div>
    <?php else: ?>
    <div class="table-responsive" tabindex="0" role="region" aria-labelledby="salesHistoryHeading">
        <table class="table table-stack">
            <thead>
                <tr>
                    <th>Sale #</th>
                    <th>Date &amp; Time</th>
                    <th>Customer</th>
                    <th style="text-align:center;">Items</th>
                    <th>Payment</th>
                    <th>Status</th>
                    <th style="text-align:end;">Discount</th>
                    <th style="text-align:end;">Total</th>
                    <th>Actions</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($sales as $sale):
                    $st = strtolower($sale['status'] ?? 'completed');
                    $stClass = $st === 'completed' ? 'status-badge--success'
                             : ($st === 'outstanding' ? 'status-badge--warning'
                             : ($st === 'refunded' ? 'status-badge--danger' : 'status-badge--muted'));
                ?>
                <tr>
                    <td data-label="Sale #">
                        <span class="mono cell-primary" style="color:var(--primary);">#<?= str_pad($sale['id'], 5, '0', STR_PAD_LEFT) ?></span>
                    </td>
                    <td data-label="Date">
                        <div class="cell-primary"><?= date('d M Y', strtotime($sale['sale_date'])) ?></div>
                        <div class="cell-sub mono"><?= date('h:i A', strtotime($sale['sale_date'])) ?></div>
                    </td>
                    <td data-label="Customer">
                        <?php if ($sale['customer_name']): ?>
                            <div class="cell-primary"><?= e($sale['customer_name']) ?></div>
                            <?php if ($sale['customer_phone']): ?>
                            <div class="cell-sub mono"><?= e($sale['customer_phone']) ?></div>
                            <?php endif; ?>
                        <?php else: ?>
                            <span style="color:var(--muted);">Walk-in</span>
                        <?php endif; ?>
                    </td>
                    <td data-label="Items" style="text-align:center;" class="mono"><?= (int)$sale['item_count'] ?></td>
                    <td data-label="Payment"><span class="sku-chip"><?= e($sale['payment_method']) ?></span></td>
                    <td data-label="Status"><span class="status-badge <?= $stClass ?>"><?= ucfirst(e($st)) ?></span></td>
                    <td data-label="Discount" class="cell-num" style="color:var(--muted);">
                        <?= $sale['bill_discount'] > 0 ? '− ' . format_money($sale['bill_discount']) : '—' ?>
                    </td>
                    <td data-label="Total" class="cell-num cell-primary"><?= format_money($sale['net_amount']) ?></td>
                    <td data-label="Actions">
                        <div class="module-actions">
                            <a class="btn btn-sm btn-outline-secondary" href="<?= BASE_URL ?>/modules/sales/receipt.php?sale_id=<?= (int)$sale['id'] ?>">Receipt</a>
                            <a class="btn btn-sm btn-dark" href="<?= BASE_URL ?>/print/receipt_80mm.php?sale_id=<?= (int)$sale['id'] ?>" target="_blank">Print 80mm</a>
                        </div>
                    </td>
                </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <?php endif; ?>
</section>

<?php include __DIR__ . '/../../includes/footer.php'; ?>
