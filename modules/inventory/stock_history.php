<?php
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/helpers.php';

use App\Core\Auth;

Auth::requirePermission($pdo, 'inventory.manage');

$productId = (int)($_GET['product_id'] ?? 0);
$type      = $_GET['type'] ?? '';
$refType   = $_GET['ref'] ?? '';
$dateFrom  = $_GET['date_from'] ?? '';
$dateTo    = $_GET['date_to'] ?? '';

$where = ['1=1'];
$params = [];

if ($productId > 0) {
    $where[] = 't.product_id = ?';
    $params[] = $productId;
}
if (in_array($type, ['stock_in', 'stock_out', 'adjustment'], true)) {
    $where[] = 't.transaction_type = ?';
    $params[] = $type;
}
if ($refType !== '') {
    $where[] = 't.reference_type = ?';
    $params[] = $refType;
}
if ($dateFrom !== '') {
    $where[] = 'DATE(t.created_at) >= ?';
    $params[] = $dateFrom;
}
if ($dateTo !== '') {
    $where[] = 'DATE(t.created_at) <= ?';
    $params[] = $dateTo;
}

$whereSql = implode(' AND ', $where);
$stmt = $pdo->prepare("
    SELECT t.*,
           p.name AS product_name,
           p.sku,
           COALESCE(u.short_name, 'pcs') AS unit_short,
           usr.full_name AS staff_name
    FROM inventory_transactions t
    JOIN products p ON p.id = t.product_id
    LEFT JOIN units u ON u.id = p.unit_id
    LEFT JOIN users usr ON usr.id = t.user_id
    WHERE {$whereSql}
    ORDER BY t.created_at DESC, t.id DESC
    LIMIT 400
");
$stmt->execute($params);
$rows = $stmt->fetchAll();

$totalIn = 0.0;
$totalOut = 0.0;
foreach ($rows as $r) {
    if ($r['transaction_type'] === 'stock_in') $totalIn += (float)$r['qty'];
    elseif ($r['transaction_type'] === 'stock_out') $totalOut += (float)$r['qty'];
}

$products = $pdo->query("SELECT id, name, sku FROM products ORDER BY name ASC")->fetchAll();
$hasFilters = ($productId > 0 || $type !== '' || $refType !== '' || $dateFrom !== '' || $dateTo !== '');

$pageTitle = page_title('Inventory Transaction History');
include __DIR__ . '/../../includes/header.php';
include __DIR__ . '/../../includes/navbar.php';
?>

<style>
.inv-filter-grid {
    display: grid;
    grid-template-columns: 1.4fr 1fr 1fr 1fr 1fr auto;
    gap: 10px;
    align-items: end;
}
@media (max-width: 1024px) {
    .inv-filter-grid { grid-template-columns: repeat(2, minmax(0, 1fr)); }
}
@media (max-width: 560px) {
    .inv-filter-grid { grid-template-columns: 1fr; }
}
</style>

<div class="page-head">
    <div>
        <h1 class="page-head__title">Inventory Transaction History</h1>
        <p class="page-head__sub">Complete audit ledger of every stock movement across sales, GRNs, returns, and manual adjustments</p>
    </div>
    <div class="page-head__actions">
        <a href="<?= BASE_URL ?>/modules/branches/index.php" class="btn btn-outline-secondary btn-sm">Branches</a>
        <a href="<?= BASE_URL ?>/modules/warehouses/index.php" class="btn btn-outline-secondary btn-sm">Warehouses</a>
        <a href="<?= BASE_URL ?>/modules/warehouses/transfers.php" class="btn btn-outline-secondary btn-sm">Transfers</a>
        <a href="low_stock.php" class="btn btn-outline-secondary btn-sm">Low Stock</a>
        <a href="stock_in.php" class="btn btn-success btn-sm">+ Stock In</a>
        <a href="stock_out.php" class="btn btn-danger btn-sm">− Stock Out / Adjust</a>
    </div>
</div>

<section class="kpi-grid" aria-label="Inventory movement totals">
    <div class="kpi-card kpi-card--info">
        <div>
            <div class="kpi-card__label">Movements Shown</div>
            <div class="kpi-card__value"><?= number_format(count($rows)) ?></div>
            <div class="kpi-card__meta"><?= $hasFilters ? 'Filtered results' : 'Latest 400 transactions' ?></div>
        </div>
    </div>
    <div class="kpi-card kpi-card--success">
        <div>
            <div class="kpi-card__label">Total Stock In</div>
            <div class="kpi-card__value" style="color:var(--success);">+<?= format_qty($totalIn) ?></div>
            <div class="kpi-card__meta">GRNs, returns &amp; manual additions</div>
        </div>
    </div>
    <div class="kpi-card kpi-card--danger">
        <div>
            <div class="kpi-card__label">Total Stock Out</div>
            <div class="kpi-card__value" style="color:var(--danger);">−<?= format_qty($totalOut) ?></div>
            <div class="kpi-card__meta">POS sales &amp; manual deductions</div>
        </div>
    </div>
</section>

<section class="card" style="margin-block-end:18px;">
    <div class="card-body">
        <form method="get" class="inv-filter-grid">
            <div>
                <label class="form-label" for="fProd">Product</label>
                <select id="fProd" name="product_id" class="form-select">
                    <option value="0">All Products</option>
                    <?php foreach ($products as $p): ?>
                    <option value="<?= (int)$p['id'] ?>" <?= $productId === (int)$p['id'] ? 'selected' : '' ?>>
                        <?= e($p['name']) ?><?= $p['sku'] ? ' (' . e($p['sku']) . ')' : '' ?>
                    </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div>
                <label class="form-label" for="fType">Type</label>
                <select id="fType" name="type" class="form-select">
                    <option value="">All Types</option>
                    <option value="stock_in"   <?= $type === 'stock_in' ? 'selected' : '' ?>>Stock In</option>
                    <option value="stock_out"  <?= $type === 'stock_out' ? 'selected' : '' ?>>Stock Out</option>
                    <option value="adjustment" <?= $type === 'adjustment' ? 'selected' : '' ?>>Adjustment</option>
                </select>
            </div>
            <div>
                <label class="form-label" for="fRef">Source</label>
                <select id="fRef" name="ref" class="form-select">
                    <option value="">All Sources</option>
                    <option value="sale"    <?= $refType === 'sale' ? 'selected' : '' ?>>POS Sale</option>
                    <option value="grn"     <?= $refType === 'grn' ? 'selected' : '' ?>>GRN Receipt</option>
                    <option value="return"  <?= $refType === 'return' ? 'selected' : '' ?>>Customer Return</option>
                    <option value="manual"  <?= $refType === 'manual' ? 'selected' : '' ?>>Manual</option>
                    <option value="opening" <?= $refType === 'opening' ? 'selected' : '' ?>>Opening Stock</option>
                    <option value="import"  <?= $refType === 'import' ? 'selected' : '' ?>>CSV Import</option>
                </select>
            </div>
            <div>
                <label class="form-label" for="fFrom">From</label>
                <input id="fFrom" type="date" name="date_from" class="form-control" value="<?= e($dateFrom) ?>">
            </div>
            <div>
                <label class="form-label" for="fTo">To</label>
                <input id="fTo" type="date" name="date_to" class="form-control" value="<?= e($dateTo) ?>">
            </div>
            <div class="module-actions">
                <button type="submit" class="btn btn-primary">Filter</button>
                <?php if ($hasFilters): ?>
                <a href="stock_history.php" class="btn btn-secondary">Reset</a>
                <?php endif; ?>
            </div>
        </form>
    </div>
</section>

<section class="card">
    <?php if (empty($rows)): ?>
    <div class="empty-state">
        <div class="empty-state__title">No inventory transactions found</div>
        <div class="empty-state__desc">Stock movements from POS sales, GRNs, returns, and manual adjustments appear here automatically.</div>
    </div>
    <?php else: ?>
    <div class="table-responsive" tabindex="0" role="region" aria-label="Inventory ledger">
        <table class="table table-stack">
            <thead>
                <tr>
                    <th>Date &amp; Time</th>
                    <th>Product</th>
                    <th>Type</th>
                    <th style="text-align:end;">Quantity</th>
                    <th style="text-align:end;">Balance After</th>
                    <th>Reference</th>
                    <th>Notes &amp; Staff</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($rows as $r):
                    $t = $r['transaction_type'];
                    $badge = $t === 'stock_in' ? 'status-badge--success'
                           : ($t === 'stock_out' ? 'status-badge--danger' : 'status-badge--warning');
                    $sign = $t === 'stock_in' ? '+' : ($t === 'stock_out' ? '−' : ((float)$r['qty'] >= 0 ? '+' : ''));
                ?>
                <tr>
                    <td data-label="Date" class="mono" style="color:var(--muted);font-size:0.8rem;">
                        <?= date('d M Y', strtotime($r['created_at'])) ?><br>
                        <span><?= date('H:i', strtotime($r['created_at'])) ?></span>
                    </td>
                    <td data-label="Product">
                        <div class="cell-primary"><?= e($r['product_name']) ?></div>
                        <?php if ($r['sku']): ?><div class="cell-sub mono"><?= e($r['sku']) ?></div><?php endif; ?>
                    </td>
                    <td data-label="Type"><span class="status-badge <?= $badge ?>"><?= ucfirst(str_replace('_', ' ', e($t))) ?></span></td>
                    <td data-label="Quantity" class="cell-num cell-primary">
                        <?= $sign . format_qty($r['qty']) ?> <?= e($r['unit_short']) ?>
                    </td>
                    <td data-label="Balance After" class="cell-num" style="color:var(--muted);">
                        <?= $r['balance_after'] !== null ? format_qty($r['balance_after']) . ' ' . e($r['unit_short']) : '—' ?>
                    </td>
                    <td data-label="Reference">
                        <span class="sku-chip"><?= strtoupper(e($r['reference_type'] ?: 'manual')) ?><?= $r['reference_id'] ? ' #' . (int)$r['reference_id'] : '' ?></span>
                    </td>
                    <td data-label="Notes">
                        <div style="font-size:0.84rem;"><?= e($r['notes'] ?: '—') ?></div>
                        <?php if (!empty($r['staff_name'])): ?>
                        <div class="cell-sub">By <?= e($r['staff_name']) ?></div>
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
