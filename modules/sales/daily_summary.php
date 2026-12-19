<?php
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/helpers.php';
$pageTitle = page_title('Daily Sales Summary');

// ── Selected date (default: today) ───────────────────────
$date = $_GET['date'] ?? date('Y-m-d');
$date = preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) ? $date : date('Y-m-d');
$display_date = date('l, d F Y', strtotime($date));

// ── Sales for the day ─────────────────────────────────────
$salesStmt = $pdo->prepare("
    SELECT s.*,
           c.name  AS customer_name,
           c.phone AS customer_phone,
           (SELECT COUNT(*) FROM sale_items si WHERE si.sale_id = s.id) AS item_count
    FROM   sales s
    LEFT JOIN customers c ON c.id = s.customer_id
    WHERE  DATE(s.sale_date) = ?
    ORDER  BY s.sale_date ASC
");
$salesStmt->execute([$date]);
$sales = $salesStmt->fetchAll();

// ── Aggregate totals ──────────────────────────────────────
$total_transactions = count($sales);
$total_revenue      = array_sum(array_column($sales, 'net_amount'));
$total_gross        = array_sum(array_column($sales, 'total_amount'));
$total_discounts    = array_sum(array_column($sales, 'bill_discount'));
$outstanding_sales  = array_filter($sales, fn($s) => $s['status'] === 'outstanding');
$outstanding_amt    = array_sum(array_column($outstanding_sales, 'net_amount'));
$outstanding_count  = count($outstanding_sales);

// Payment method breakdown
$by_payment = [];
foreach ($sales as $s) {
    $m = $s['payment_method'];
    if (!isset($by_payment[$m])) $by_payment[$m] = ['count' => 0, 'amount' => 0];
    $by_payment[$m]['count']++;
    $by_payment[$m]['amount'] += $s['net_amount'];
}
arsort($by_payment);

// Hourly breakdown
$by_hour = array_fill(0, 24, 0);
foreach ($sales as $s) {
    $h = (int)date('G', strtotime($s['sale_date']));
    $by_hour[$h] += $s['net_amount'];
}
$peak_revenue = max($by_hour);
$peak_hour    = array_search($peak_revenue, $by_hour);

// Top products sold today
$topStmt = $pdo->prepare("
    SELECT p.name, p.sku,
           SUM(si.qty)        AS total_qty,
           SUM(si.line_total) AS total_revenue
    FROM   sale_items si
    JOIN   products p   ON p.id = si.product_id
    JOIN   sales s      ON s.id = si.sale_id
    WHERE  DATE(s.sale_date) = ?
    GROUP  BY p.id
    ORDER  BY total_revenue DESC
    LIMIT  8
");
$topStmt->execute([$date]);
$top_products = $topStmt->fetchAll();

// Item discounts total
$itemDiscStmt = $pdo->prepare("
    SELECT COALESCE(SUM(si.item_discount), 0) AS total
    FROM   sale_items si
    JOIN   sales s ON s.id = si.sale_id
    WHERE  DATE(s.sale_date) = ?
");
$itemDiscStmt->execute([$date]);
$total_item_disc = (float)$itemDiscStmt->fetch()['total'];

$prev_date = date('Y-m-d', strtotime($date . ' -1 day'));
$next_date = date('Y-m-d', strtotime($date . ' +1 day'));
$is_today  = $date === date('Y-m-d');

include __DIR__ . '/../../includes/header.php';
include __DIR__ . '/../../includes/navbar.php';
?>

<style>
.ds-date-nav { display: flex; align-items: center; gap: 6px; flex-wrap: wrap; }
.ds-date-form { display: flex; align-items: center; gap: 6px; }
.ds-date-input { height: 36px; width: auto; }
.ds-grid {
    display: grid;
    grid-template-columns: minmax(0, 1fr) 330px;
    gap: 18px;
    margin-block-end: 18px;
    align-items: start;
}

.hour-chart {
    display: flex;
    align-items: flex-end;
    gap: 4px;
    height: 92px;
    padding-block-start: 8px;
}
.hour-bar-wrap { flex: 1; display: flex; flex-direction: column; align-items: center; gap: 4px; }
.hour-bar {
    width: 100%;
    background: var(--primary);
    border-radius: 3px 3px 0 0;
    opacity: 0.85;
    min-height: 3px;
    transition: opacity var(--trans);
}
.hour-bar:hover { opacity: 1; }
.hour-bar.peak { background: var(--primary-dark); opacity: 1; }
.hour-bar.zero { background: var(--bg-2); opacity: 1; }
.hour-label { font-size: 0.65rem; color: var(--muted); font-family: var(--font-mono); }

.pay-row { padding: 10px 0; border-block-end: 1px solid rgba(20, 23, 31, 0.07); }
.pay-row:last-child { border-block-end: none; }
.pay-bar-track { width: 100%; height: 6px; background: var(--bg-2); border-radius: 999px; margin: 6px 0 4px; overflow: hidden; }
.pay-bar-fill  { height: 100%; background: var(--primary); border-radius: 999px; }

.prod-row { display: flex; align-items: center; gap: 10px; padding: 10px 0; border-block-end: 1px solid rgba(20, 23, 31, 0.07); }
.prod-row:last-child { border-block-end: none; }
.prod-rank {
    width: 24px; height: 24px; border-radius: 50%;
    background: var(--bg-2); border: 1px solid var(--border);
    display: flex; align-items: center; justify-content: center;
    font-size: 0.72rem; font-weight: 700; color: var(--muted); flex-shrink: 0;
}
.prod-rank.gold   { background: #fef3c7; border-color: #f59e0b; color: #92400e; }
.prod-rank.silver { background: #f1f5f9; border-color: #94a3b8; color: #475569; }
.prod-rank.bronze { background: #fdf4e8; border-color: #d97706; color: #7c4a0a; }
.prod-info { flex: 1; min-width: 0; }

.table tfoot td {
    padding: 12px 16px;
    font-weight: 700;
    background: var(--surface-subtle);
    border-block-start: 1.5px solid var(--border);
}

@media (max-width: 980px) {
    .ds-grid { grid-template-columns: 1fr; }
}
</style>

<!-- Page Header -->
<div class="page-head">
    <div>
        <h1 class="page-head__title">Daily Sales Summary</h1>
        <p class="page-head__sub"><?= $display_date ?></p>
    </div>
    <div class="ds-date-nav">
        <a href="?date=<?= $prev_date ?>" class="btn btn-outline-secondary btn-sm" title="Previous day" aria-label="Previous day">‹ Prev</a>
        <form method="get" class="ds-date-form">
            <input type="date" name="date" value="<?= e($date) ?>" class="form-control ds-date-input" aria-label="Select date">
            <button type="submit" class="btn btn-primary btn-sm">Go</button>
        </form>
        <a href="?date=<?= $next_date ?>" class="btn btn-outline-secondary btn-sm <?= $is_today ? 'disabled' : '' ?>" title="Next day" aria-label="Next day" <?= $is_today ? 'aria-disabled="true" style="opacity:0.45;pointer-events:none;"' : '' ?>>Next ›</a>
        <?php if (!$is_today): ?>
        <a href="daily_summary.php" class="btn btn-secondary btn-sm">Today</a>
        <?php endif; ?>
    </div>
</div>

<!-- KPI Row -->
<section class="kpi-grid" aria-label="Daily sales KPIs">
    <div class="kpi-card kpi-card--primary">
        <div>
            <div class="kpi-card__label">Net Revenue</div>
            <div class="kpi-card__value" style="color:var(--primary);"><?= format_money($total_revenue) ?></div>
            <div class="kpi-card__meta">Gross <?= format_money($total_gross) ?></div>
        </div>
    </div>
    <div class="kpi-card kpi-card--success">
        <div>
            <div class="kpi-card__label">Transactions</div>
            <div class="kpi-card__value"><?= $total_transactions ?></div>
            <div class="kpi-card__meta">
                <?= $total_transactions > 0 ? 'Avg ' . format_money($total_revenue / $total_transactions) . ' / sale' : 'No sales yet' ?>
            </div>
        </div>
    </div>
    <div class="kpi-card kpi-card--warning">
        <div>
            <div class="kpi-card__label">Discounts Given</div>
            <div class="kpi-card__value"><?= format_money($total_discounts + $total_item_disc) ?></div>
            <div class="kpi-card__meta">Bill <?= format_money($total_discounts) ?> · Item <?= format_money($total_item_disc) ?></div>
        </div>
    </div>
    <div class="kpi-card kpi-card--danger">
        <div>
            <div class="kpi-card__label">Outstanding</div>
            <div class="kpi-card__value" style="<?= $outstanding_amt > 0 ? 'color:var(--danger);' : '' ?>"><?= format_money($outstanding_amt) ?></div>
            <div class="kpi-card__meta"><?= $outstanding_count ?> pending sale<?= $outstanding_count === 1 ? '' : 's' ?></div>
        </div>
    </div>
</section>

<?php if (empty($sales)): ?>
<div class="card">
    <div class="empty-state">
        <div class="empty-state__icon" aria-hidden="true">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="3" y="4" width="18" height="18" rx="2" ry="2"/><line x1="16" y1="2" x2="16" y2="6"/><line x1="8" y1="2" x2="8" y2="6"/><line x1="3" y1="10" x2="21" y2="10"/></svg>
        </div>
        <div class="empty-state__title">No sales recorded on <?= $display_date ?></div>
        <div class="empty-state__desc">Choose another date above or start a new checkout in the POS terminal.</div>
        <a href="pos.php" class="btn btn-primary btn-sm">Open POS</a>
    </div>
</div>
<?php else: ?>

<div class="ds-grid">
    <!-- Hourly Activity -->
    <div class="card">
        <div class="card-header">
            <h2 class="card-header__title">Sales Activity by Hour</h2>
            <?php if ($peak_revenue > 0): ?>
            <span class="toolbar-meta">Peak <?= str_pad($peak_hour, 2, '0', STR_PAD_LEFT) ?>:00 — <?= format_money($peak_revenue) ?></span>
            <?php endif; ?>
        </div>
        <div class="card-body">
            <?php $max_hour = max($by_hour) ?: 1; ?>
            <div class="hour-chart">
                <?php for ($h = 0; $h < 24; $h++):
                    $pct    = round(($by_hour[$h] / $max_hour) * 72);
                    $cls    = $by_hour[$h] == 0 ? 'zero' : ($h === $peak_hour ? 'peak' : '');
                    $height = max($by_hour[$h] > 0 ? 5 : 3, $pct);
                    $tip    = str_pad($h, 2, '0', STR_PAD_LEFT) . ':00 — ' . format_money($by_hour[$h]);
                ?>
                <div class="hour-bar-wrap" title="<?= e($tip) ?>">
                    <div class="hour-bar <?= $cls ?>" style="height:<?= $height ?>px;"></div>
                    <div class="hour-label"><?= $h % 6 === 0 ? str_pad($h, 2, '0', STR_PAD_LEFT) : '' ?></div>
                </div>
                <?php endfor; ?>
            </div>
        </div>
    </div>

    <!-- Payment Breakdown -->
    <div class="card">
        <div class="card-header">
            <h2 class="card-header__title">By Payment Method</h2>
        </div>
        <div class="card-body" style="padding-block:10px;">
            <?php foreach ($by_payment as $method => $data):
                $pct = $total_revenue > 0 ? round(($data['amount'] / $total_revenue) * 100) : 0;
            ?>
            <div class="pay-row">
                <div style="display:flex;justify-content:space-between;align-items:baseline;gap:8px;">
                    <span class="cell-primary" style="font-size:0.86rem;"><?= e($method) ?></span>
                    <span class="cell-sub"><?= $data['count'] ?> sale<?= $data['count'] === 1 ? '' : 's' ?></span>
                </div>
                <div class="pay-bar-track"><div class="pay-bar-fill" style="width:<?= $pct ?>%;"></div></div>
                <div style="display:flex;justify-content:space-between;font-size:0.76rem;">
                    <span class="mono" style="color:var(--muted);"><?= $pct ?>%</span>
                    <span class="mono cell-primary"><?= format_money($data['amount']) ?></span>
                </div>
            </div>
            <?php endforeach; ?>
        </div>
    </div>
</div>

<div class="ds-grid">
    <!-- Transactions Table -->
    <div class="card">
        <div class="card-header">
            <h2 class="card-header__title" id="txTableTitle">Transactions (<?= $total_transactions ?>)</h2>
            <a href="<?= BASE_URL ?>/modules/purchases/history.php?date_from=<?= $date ?>&date_to=<?= $date ?>" class="btn btn-sm btn-outline-secondary">Open in History</a>
        </div>
        <div class="table-responsive" tabindex="0" role="region" aria-labelledby="txTableTitle">
            <table class="table">
                <thead>
                    <tr>
                        <th>Time</th>
                        <th>Sale #</th>
                        <th>Customer</th>
                        <th style="text-align:center;">Items</th>
                        <th>Payment</th>
                        <th>Status</th>
                        <th style="text-align:end;">Total</th>
                        <th>Actions</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($sales as $s):
                        $st = strtolower($s['status'] ?? 'completed');
                        $stClass = $st === 'completed' ? 'status-badge--success' : ($st === 'outstanding' ? 'status-badge--warning' : 'status-badge--danger');
                    ?>
                    <tr>
                        <td class="mono" style="color:var(--muted);"><?= date('H:i', strtotime($s['sale_date'])) ?></td>
                        <td class="mono cell-primary" style="color:var(--primary);">#<?= str_pad($s['id'], 5, '0', STR_PAD_LEFT) ?></td>
                        <td>
                            <?php if ($s['customer_name']): ?>
                                <div class="cell-primary"><?= e($s['customer_name']) ?></div>
                                <?php if ($s['customer_phone']): ?>
                                <div class="cell-sub mono"><?= e($s['customer_phone']) ?></div>
                                <?php endif; ?>
                            <?php else: ?>
                                <span style="color:var(--muted);">Walk-in</span>
                            <?php endif; ?>
                        </td>
                        <td style="text-align:center;" class="mono"><?= (int)$s['item_count'] ?></td>
                        <td><span class="sku-chip"><?= e($s['payment_method']) ?></span></td>
                        <td><span class="status-badge <?= $stClass ?>"><?= ucfirst(e($st)) ?></span></td>
                        <td class="cell-num cell-primary"><?= format_money($s['net_amount']) ?></td>
                        <td>
                            <div class="module-actions">
                                <a class="btn btn-sm btn-outline-secondary" href="<?= BASE_URL ?>/modules/sales/receipt.php?sale_id=<?= (int)$s['id'] ?>">View</a>
                                <a class="btn btn-sm btn-dark" href="<?= BASE_URL ?>/print/receipt_80mm.php?sale_id=<?= (int)$s['id'] ?>" target="_blank">Print</a>
                            </div>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
                <tfoot>
                    <tr>
                        <td colspan="6" style="text-align:end;color:var(--muted);font-weight:500;">
                            Day Total (<?= $total_transactions ?> transaction<?= $total_transactions === 1 ? '' : 's' ?>)
                        </td>
                        <td class="cell-num" style="color:var(--primary);"><?= format_money($total_revenue) ?></td>
                        <td></td>
                    </tr>
                </tfoot>
            </table>
        </div>
    </div>

    <!-- Top Products -->
    <div class="card">
        <div class="card-header">
            <h2 class="card-header__title">Top Products</h2>
        </div>
        <div class="card-body" style="padding-block:10px;">
            <?php if (empty($top_products)): ?>
            <p style="color:var(--muted);font-size:0.85rem;margin:8px 0;">No product data.</p>
            <?php else: ?>
            <?php foreach ($top_products as $i => $p):
                $rank_cls = $i === 0 ? 'gold' : ($i === 1 ? 'silver' : ($i === 2 ? 'bronze' : ''));
            ?>
            <div class="prod-row">
                <div class="prod-rank <?= $rank_cls ?>"><?= $i + 1 ?></div>
                <div class="prod-info">
                    <div class="cell-primary" style="font-size:0.84rem;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;"><?= e($p['name']) ?></div>
                    <?php if ($p['sku']): ?>
                    <div class="cell-sub mono"><?= e($p['sku']) ?></div>
                    <?php endif; ?>
                </div>
                <div style="text-align:end;">
                    <div class="mono cell-primary" style="font-size:0.82rem;"><?= format_money($p['total_revenue']) ?></div>
                    <div class="cell-sub mono">&times; <?= number_format($p['total_qty'], 0) ?> sold</div>
                </div>
            </div>
            <?php endforeach; ?>
            <?php endif; ?>
        </div>
    </div>
</div>
<?php endif; ?>

<?php include __DIR__ . '/../../includes/footer.php'; ?>
