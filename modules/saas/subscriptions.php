<?php
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/helpers.php';

use App\Core\Auth;
use App\Core\Flash;
use App\Core\Tenant;
use App\Services\SubscriptionService;

Auth::requirePermission($pdo, 'saas.manage');

$tenantId = Tenant::activeId($pdo);
$tenant   = Tenant::current($pdo);

if (is_post()) {
    try {
        $inv = SubscriptionService::changePlan($pdo, $tenantId, (int)$_POST['plan_id'], $_POST['billing_cycle'] ?? 'monthly');
        Flash::set('success', "Subscription updated! Invoice {$inv} recorded.");
    } catch (Throwable $e) {
        Flash::set('danger', $e->getMessage());
    }
    redirect('subscriptions.php');
}

$sub      = SubscriptionService::getActiveSubscription($pdo, $tenantId);
$usage    = SubscriptionService::getUsage($pdo, $tenantId);
$plans    = $pdo->query("SELECT * FROM subscription_plans WHERE is_active = 1 ORDER BY monthly_price ASC")->fetchAll();
$invStmt  = $pdo->prepare("
    SELECT si.*, sp.name AS plan_name
    FROM subscription_invoices si
    JOIN subscription_plans sp ON sp.id = si.plan_id
    WHERE si.tenant_id = ?
    ORDER BY si.billed_at DESC
    LIMIT 30
");
$invStmt->execute([$tenantId]);
$invoices = $invStmt->fetchAll();

$pageTitle = page_title('Subscription Management');
include __DIR__ . '/../../includes/header.php';
include __DIR__ . '/../../includes/navbar.php';
?>

<div class="page-head">
    <div>
        <h1 class="page-head__title">Subscription &amp; Billing</h1>
        <p class="page-head__sub">Active tenant: <strong><?= e($tenant['business_name'] ?? 'Default Store') ?></strong> &middot; Manage SaaS tiers, quotas, and invoices</p>
    </div>
</div>

<?php include __DIR__ . '/_nav.php'; ?>

<!-- Current Quota Meters -->
<?php if ($sub): ?>
<section class="kpi-grid">
    <div class="kpi-card kpi-card--primary">
        <div>
            <div class="kpi-card__label">Current Plan</div>
            <div class="kpi-card__value" style="color:var(--primary);"><?= e($sub['plan_name']) ?></div>
            <div class="kpi-card__meta"><?= ucfirst(e($sub['status'])) ?> &middot; Renews <?= date('d M Y', strtotime($sub['expires_at'])) ?></div>
        </div>
    </div>
    <?php
    $meters = [
        ['Branches', $usage['branches'], (int)$sub['max_branches'], 'kpi-card--info'],
        ['Staff Users', $usage['users'], (int)$sub['max_users'], 'kpi-card--success'],
        ['Catalog SKUs', $usage['products'], (int)$sub['max_products'], 'kpi-card--warning'],
    ];
    foreach ($meters as [$label, $used, $max, $cls]):
        $pct = $max > 0 ? min(100, round(($used / $max) * 100)) : 0;
    ?>
    <div class="kpi-card <?= $cls ?>">
        <div style="width:100%;">
            <div class="kpi-card__label"><?= $label ?> Quota</div>
            <div class="kpi-card__value"><?= number_format($used) ?> <span style="font-size:0.9rem;color:var(--muted);font-weight:500;">/ <?= $max >= 999 ? '∞' : number_format($max) ?></span></div>
            <div style="height:6px;background:var(--bg-2);border-radius:999px;margin-top:8px;overflow:hidden;">
                <div style="height:100%;width:<?= $pct ?>%;background:var(--primary);"></div>
            </div>
        </div>
    </div>
    <?php endforeach; ?>
</section>
<?php endif; ?>

<!-- Available Plans -->
<section style="display:grid;grid-template-columns:repeat(auto-fit, minmax(260px, 1fr));gap:16px;margin-block-end:22px;">
    <?php foreach ($plans as $pl):
        $isCur = $sub && ((int)$sub['plan_id'] === (int)$pl['id']);
        $feats = json_decode($pl['features_json'] ?? '[]', true) ?: [];
    ?>
    <div class="card" style="<?= $isCur ? 'border:2px solid var(--primary);' : '' ?>">
        <div class="card-header">
            <h2 class="card-header__title"><?= e($pl['name']) ?></h2>
            <?php if ($isCur): ?><span class="status-badge status-badge--success">Active</span><?php endif; ?>
        </div>
        <div class="card-body" style="display:flex;flex-direction:column;gap:12px;">
            <div>
                <div style="font-family:var(--font-display);font-size:1.65rem;font-weight:800;color:var(--ink);">
                    <?= format_money($pl['monthly_price']) ?> <span style="font-size:0.8rem;color:var(--muted);font-weight:500;">/ month</span>
                </div>
                <div class="mono" style="font-size:0.76rem;color:var(--muted);">Or <?= format_money($pl['yearly_price']) ?> / year (save ~17%)</div>
            </div>
            <ul style="list-style:none;padding:0;margin:0;font-size:0.84rem;display:flex;flex-direction:column;gap:6px;">
                <?php foreach ($feats as $ft): ?>
                <li>✓ <?= e($ft) ?></li>
                <?php endforeach; ?>
            </ul>
            <form method="post" style="margin-top:auto;display:flex;gap:6px;padding-top:10px;border-top:1px solid var(--border);">
                <?= csrf_field() ?>
                <input type="hidden" name="plan_id" value="<?= (int)$pl['id'] ?>">
                <select name="billing_cycle" class="form-select" style="height:36px;padding:4px 8px;font-size:0.8rem;width:auto;">
                    <option value="monthly">Monthly</option>
                    <option value="yearly">Yearly</option>
                </select>
                <button type="submit" class="btn btn-sm <?= $isCur ? 'btn-secondary' : 'btn-primary' ?>" style="flex:1;">
                    <?= $isCur ? 'Renew Plan' : 'Switch Plan' ?>
                </button>
            </form>
        </div>
    </div>
    <?php endforeach; ?>
</section>

<!-- Billing Invoices -->
<section class="card">
    <div class="card-header"><h2 class="card-header__title">Subscription Invoices</h2></div>
    <?php if (empty($invoices)): ?>
    <div class="empty-state">
        <div class="empty-state__title">No billing invoices yet</div>
        <div class="empty-state__desc">Plan upgrades and renewals will generate invoice records here.</div>
    </div>
    <?php else: ?>
    <div class="table-responsive">
        <table class="table">
            <thead><tr><th>Invoice #</th><th>Date</th><th>Plan</th><th>Status</th><th style="text-align:end;">Amount</th></tr></thead>
            <tbody>
                <?php foreach ($invoices as $inv): ?>
                <tr>
                    <td class="mono cell-primary"><?= e($inv['invoice_number']) ?></td>
                    <td class="mono" style="color:var(--muted);"><?= date('d M Y, H:i', strtotime($inv['billed_at'])) ?></td>
                    <td><?= e($inv['plan_name']) ?> <span class="cell-sub"><?= e($inv['notes'] ?? '') ?></span></td>
                    <td><span class="status-badge status-badge--success"><?= ucfirst(e($inv['status'])) ?></span></td>
                    <td class="cell-num cell-primary"><?= format_money($inv['amount']) ?></td>
                </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <?php endif; ?>
</section>

<?php include __DIR__ . '/../../includes/footer.php'; ?>
