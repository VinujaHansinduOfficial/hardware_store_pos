<?php
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/helpers.php';

use App\Core\Auth;

Auth::requirePermission($pdo, 'suppliers.manage');

$rows = $pdo->query("
    SELECT s.*,
           (SELECT MIN(po.purchase_date) FROM purchases po WHERE po.supplier_id = s.id AND po.outstanding_amount > 0) AS oldest_po_date
    FROM suppliers s
    WHERE s.outstanding_balance > 0
    ORDER BY s.outstanding_balance DESC, s.name ASC
")->fetchAll();

$totalPayable = array_sum(array_column($rows, 'outstanding_balance'));
$overdueCnt   = 0;
$todayTs      = time();

foreach ($rows as &$r) {
    $days = $r['oldest_po_date'] ? (int)floor(($todayTs - strtotime($r['oldest_po_date'])) / 86400) : 0;
    $r['age_days']   = max(0, $days);
    $r['is_overdue'] = $r['oldest_po_date'] && $r['age_days'] > (int)($r['payment_terms_days'] ?? 30);
    if ($r['is_overdue']) $overdueCnt++;
}
unset($r);

$pageTitle = page_title('Supplier Credit & Payables');
include __DIR__ . '/../../includes/header.php';
include __DIR__ . '/../../includes/navbar.php';
?>

<div class="page-head">
    <div>
        <h1 class="page-head__title">Supplier Credit &amp; Payables</h1>
        <p class="page-head__sub">Track vendor credit limits, payment due terms, and payables settlement</p>
    </div>
    <div class="page-head__actions">
        <a href="payments.php" class="btn btn-primary btn-sm">Pay Supplier</a>
        <a href="index.php" class="btn btn-outline-secondary btn-sm">← Suppliers</a>
    </div>
</div>

<section class="kpi-grid">
    <div class="kpi-card kpi-card--danger">
        <div>
            <div class="kpi-card__label">Total Payables</div>
            <div class="kpi-card__value" style="color:var(--danger);"><?= format_money($totalPayable) ?></div>
            <div class="kpi-card__meta"><?= count($rows) ?> supplier<?= count($rows) === 1 ? '' : 's' ?> with open balance</div>
        </div>
    </div>
    <div class="kpi-card kpi-card--warning">
        <div>
            <div class="kpi-card__label">Overdue Payables</div>
            <div class="kpi-card__value"><?= $overdueCnt ?></div>
            <div class="kpi-card__meta">Past vendor payment terms</div>
        </div>
    </div>
</section>

<section class="card">
    <?php if (empty($rows)): ?>
    <div class="empty-state">
        <div class="empty-state__title">No pending supplier balances</div>
        <div class="empty-state__desc">All supplier payables are currently settled.</div>
    </div>
    <?php else: ?>
    <div class="table-responsive" tabindex="0" role="region" aria-label="Supplier credit payables">
        <table class="table table-stack">
            <thead>
                <tr>
                    <th>Supplier</th>
                    <th>Aging</th>
                    <th style="text-align:end;">Payable</th>
                    <th>Credit Limit &amp; Utilization</th>
                    <th>Actions</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($rows as $row):
                    $lim = (float)($row['credit_limit'] ?? 0);
                    $bal = (float)$row['outstanding_balance'];
                    $pct = $lim > 0 ? min(100, round(($bal / $lim) * 100)) : 0;
                    $barColor = $pct >= 100 ? 'var(--danger)' : ($pct >= 80 ? 'var(--warning)' : 'var(--primary)');
                ?>
                <tr>
                    <td data-label="Supplier">
                        <div class="cell-primary"><?= e($row['name']) ?></div>
                        <div class="cell-sub mono"><?= e($row['phone'] ?: '—') ?> &middot; Net <?= (int)($row['payment_terms_days'] ?? 30) ?>d</div>
                    </td>
                    <td data-label="Aging">
                        <?php if ($row['is_overdue']): ?>
                        <span class="status-badge status-badge--danger">Overdue (<?= $row['age_days'] ?>d)</span>
                        <?php elseif ($row['age_days'] > 0): ?>
                        <span class="status-badge status-badge--warning"><?= $row['age_days'] ?> days</span>
                        <?php else: ?>
                        <span class="status-badge status-badge--info">Current</span>
                        <?php endif; ?>
                    </td>
                    <td data-label="Payable" class="cell-num balance-high"><?= format_money($bal) ?></td>
                    <td data-label="Credit Limit" style="min-inline-size:180px;">
                        <?php if ($lim > 0): ?>
                        <div style="display:flex;justify-content:space-between;font-size:0.75rem;" class="mono">
                            <span>Limit: <?= format_money($lim) ?></span>
                            <span style="font-weight:700;color:<?= $barColor ?>;"><?= $pct ?>%</span>
                        </div>
                        <div style="height:6px;background:var(--bg-2);border-radius:999px;margin-top:4px;overflow:hidden;">
                            <div style="height:100%;width:<?= $pct ?>%;background:<?= $barColor ?>;"></div>
                        </div>
                        <?php else: ?>
                        <span style="color:var(--muted);font-size:0.8rem;">No limit set</span>
                        <?php endif; ?>
                    </td>
                    <td data-label="Actions">
                        <div class="module-actions">
                            <a href="payments.php?supplier_id=<?= (int)$row['id'] ?>" class="btn btn-sm btn-primary">Pay</a>
                            <a href="history.php?id=<?= (int)$row['id'] ?>" class="btn btn-sm btn-outline-secondary">Ledger</a>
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
