<?php
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/helpers.php';

use App\Core\Auth;
use App\Core\TenantScope;

Auth::requirePermission($pdo, 'customers.manage');
$tenantId = TenantScope::id($pdo);

$st = $pdo->prepare("
    SELECT c.*,
           (SELECT MIN(s.sale_date) FROM sales s WHERE s.customer_id = c.id AND s.status = 'outstanding') AS oldest_due_date,
           (SELECT COUNT(*) FROM sales s WHERE s.customer_id = c.id AND s.status = 'outstanding') AS unpaid_invoices
    FROM customers c
    WHERE c.tenant_id = ? AND c.outstanding_balance > 0
    ORDER BY c.outstanding_balance DESC, c.name ASC
");
$st->execute([$tenantId]);
$rows = $st->fetchAll();

$totalDue   = array_sum(array_column($rows, 'outstanding_balance'));
$overLimit  = 0;
$overdueCnt = 0;
$todayTs    = time();

foreach ($rows as &$r) {
    $days = $r['oldest_due_date'] ? (int)floor(($todayTs - strtotime($r['oldest_due_date'])) / 86400) : 0;
    $r['age_days']  = max(0, $days);
    $r['is_overdue'] = $r['oldest_due_date'] && $r['age_days'] > (int)($r['credit_days'] ?? 30);
    $r['is_over_limit'] = (float)$r['credit_limit'] > 0 && (float)$r['outstanding_balance'] >= (float)$r['credit_limit'];
    if ($r['is_over_limit']) $overLimit++;
    if ($r['is_overdue']) $overdueCnt++;
}
unset($r);

$pageTitle = page_title('Customer Credit & Aging');
include __DIR__ . '/../../includes/header.php';
include __DIR__ . '/../../includes/navbar.php';
?>

<div class="page-head">
    <div>
        <h1 class="page-head__title">Customer Credit Management</h1>
        <p class="page-head__sub">Monitor credit limits, utilization, overdue aging, and receivables collection</p>
    </div>
    <div class="page-head__actions">
        <a href="payments.php" class="btn btn-primary btn-sm">Record Payment</a>
        <a href="index.php" class="btn btn-outline-secondary btn-sm">← Customers</a>
    </div>
</div>

<section class="kpi-grid">
    <div class="kpi-card kpi-card--danger">
        <div>
            <div class="kpi-card__label">Total Receivables</div>
            <div class="kpi-card__value" style="color:var(--danger);"><?= format_money($totalDue) ?></div>
            <div class="kpi-card__meta"><?= count($rows) ?> open credit account<?= count($rows) === 1 ? '' : 's' ?></div>
        </div>
    </div>
    <div class="kpi-card kpi-card--warning">
        <div>
            <div class="kpi-card__label">Overdue Accounts</div>
            <div class="kpi-card__value"><?= $overdueCnt ?></div>
            <div class="kpi-card__meta">Past configured credit days</div>
        </div>
    </div>
    <div class="kpi-card kpi-card--info">
        <div>
            <div class="kpi-card__label">At / Over Credit Limit</div>
            <div class="kpi-card__value"><?= $overLimit ?></div>
            <div class="kpi-card__meta">Blocked from further credit at POS</div>
        </div>
    </div>
</section>

<section class="card">
    <?php if (empty($rows)): ?>
    <div class="empty-state">
        <div class="empty-state__title">All customer credit accounts are settled</div>
        <div class="empty-state__desc">No customers currently owe an outstanding balance.</div>
    </div>
    <?php else: ?>
    <div class="table-responsive" tabindex="0" role="region" aria-label="Customer credit accounts">
        <table class="table table-stack">
            <thead>
                <tr>
                    <th>Customer</th>
                    <th>Aging</th>
                    <th style="text-align:end;">Outstanding</th>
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
                    <td data-label="Customer">
                        <div class="cell-primary"><?= e($row['name']) ?></div>
                        <div class="cell-sub mono"><?= e($row['phone'] ?: '—') ?> &middot; Terms: <?= (int)($row['credit_days'] ?? 30) ?>d</div>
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
                    <td data-label="Outstanding" class="cell-num balance-high"><?= format_money($bal) ?></td>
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
                            <a href="payments.php?customer_id=<?= (int)$row['id'] ?>" class="btn btn-sm btn-success">Collect</a>
                            <?php if (!empty($row['phone'])):
                                $waNum = preg_replace('/\D+/', '', (string)$row['phone']);
                                if (strlen($waNum) === 10 && str_starts_with($waNum, '0')) $waNum = '94' . substr($waNum, 1);
                                $remMsg = "Hello {$row['name']}, this is a friendly reminder from " . APP_NAME . " regarding your outstanding credit balance of " . format_money($bal) . ($row['is_overdue'] ? " (overdue by {$row['age_days']} days)" : '') . ". Kindly arrange settlement at your earliest convenience. Thank you!";
                            ?>
                            <a href="https://wa.me/<?= e($waNum) ?>?text=<?= rawurlencode($remMsg) ?>" target="_blank" rel="noopener" class="btn btn-sm btn-primary" title="Send WhatsApp payment reminder">WhatsApp</a>
                            <?php endif; ?>
                            <a href="history.php?id=<?= (int)$row['id'] ?>" class="btn btn-sm btn-outline-secondary">Ledger</a>
                            <a href="edit.php?id=<?= (int)$row['id'] ?>" class="btn btn-sm btn-secondary">Limit</a>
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
