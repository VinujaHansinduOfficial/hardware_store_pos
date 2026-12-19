<?php
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/helpers.php';

use App\Core\Auth;
use App\Core\Flash;
use App\Core\TenantScope;
use App\Services\DemandForecastService;
use App\Services\ProcurementService;

Auth::requirePermission($pdo, 'ai.view');
$tenantId = TenantScope::id($pdo);
$authUser = Auth::user();
$pinnedBranchId = (($authUser['role_name'] ?? '') !== 'Admin' && !empty($authUser['assigned_branch_id']))
    ? (int)$authUser['assigned_branch_id']
    : null;

if (is_post() && ($_POST['form_action'] ?? '') === 'create_suggested_req') {
    Auth::requirePermission($pdo, 'purchases.manage');
    try {
        $pid = (int)($_POST['product_id'] ?? 0);
        $qty = (float)($_POST['qty'] ?? 0);
        $cost = (float)($_POST['unit_cost'] ?? 0);
        $supId = !empty($_POST['supplier_id']) ? (int)$_POST['supplier_id'] : null;
        $reqId = ProcurementService::createRequisition($pdo, [[
            'product_id'            => $pid,
            'qty'                   => $qty,
            'estimated_unit_cost'   => $cost,
            'preferred_supplier_id' => $supId,
        ]], 'AI Forecast', 'Generated from AI Purchase Recommendation (requires approval)', Auth::id(), $tenantId);
        Flash::set('success', "Suggested Purchase Requisition #{$reqId} created! Review & approve it under Purchases -> Requisitions.");
    } catch (Throwable $e) {
        Flash::set('danger', $e->getMessage());
    }
    redirect('forecasting.php');
}

$horizon = max(7, min(60, (int)($_GET['horizon'] ?? 14)));
$selectedProdId = (int)($_GET['product_id'] ?? 0);

$pSt = $pdo->prepare("SELECT id, name, sku FROM products WHERE tenant_id = ? AND is_active = 1 ORDER BY name ASC LIMIT 200");
$pSt->execute([$tenantId]);
$products = $pSt->fetchAll();

if ($selectedProdId <= 0 && !empty($products)) {
    $selectedProdId = (int)$products[0]['id'];
}

$forecast = null;
if ($selectedProdId > 0) {
    try {
        $forecast = DemandForecastService::forecastProduct($pdo, $tenantId, $selectedProdId, $horizon, $pinnedBranchId, true);
    } catch (Throwable $e) {
        Flash::set('danger', $e->getMessage());
    }
}

$recommendations = DemandForecastService::getPurchaseRecommendations($pdo, $tenantId, $horizon, $pinnedBranchId, 30);

$pageTitle = page_title('AI Demand Forecasting & Purchase Recommendations');
include __DIR__ . '/../../includes/header.php';
include __DIR__ . '/../../includes/navbar.php';
?>
<script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.4/dist/chart.umd.min.js"></script>

<div class="page-head">
    <div>
        <h1 class="page-head__title">AI Demand Forecasting &amp; Smart Reorder</h1>
        <p class="page-head__sub">Walk-forward validated time-series demand forecasts (SMA, Holt Linear, Day-of-Week Seasonal) with 80% prediction intervals &amp; approval-gated purchase suggestions</p>
    </div>
    <div class="page-head__actions">
        <a href="assistant.php" class="btn btn-primary btn-sm">Open AI Business Assistant</a>
        <a href="<?= BASE_URL ?>/modules/purchases/requisitions.php" class="btn btn-outline-secondary btn-sm">Purchase Requisitions</a>
    </div>
</div>

<section class="card" style="margin-block-end:18px;">
    <div class="card-body">
        <form method="get" style="display:flex;gap:12px;align-items:end;flex-wrap:wrap;">
            <div style="flex:1;min-width:240px;">
                <label class="form-label" for="fcProd">Inspect Product Forecast</label>
                <select id="fcProd" name="product_id" class="form-select">
                    <?php foreach ($products as $p): ?>
                    <option value="<?= (int)$p['id'] ?>" <?= (int)$p['id'] === $selectedProdId ? 'selected' : '' ?>><?= e($p['name']) ?><?= $p['sku'] ? ' [' . e($p['sku']) . ']' : '' ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div>
                <label class="form-label" for="fcHor">Horizon</label>
                <select id="fcHor" name="horizon" class="form-select">
                    <?php foreach ([7 => '7 Days', 14 => '14 Days', 30 => '30 Days', 60 => '60 Days'] as $d => $lbl): ?>
                    <option value="<?= $d ?>" <?= $horizon === $d ? 'selected' : '' ?>><?= $lbl ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <button type="submit" class="btn btn-dark">Run Forecast</button>
        </form>
    </div>
</section>

<?php if ($forecast):
    $confCls = $forecast['confidence_level'] === 'high' ? 'status-badge--success'
             : ($forecast['confidence_level'] === 'medium' ? 'status-badge--info' : 'status-badge--warning');
?>
<?php if ($forecast['warning']): ?>
<div class="alert alert-warning" style="margin-block-end:16px;">
    <strong>Low-Confidence Notice:</strong> <?= e($forecast['warning']) ?>
</div>
<?php endif; ?>

<section class="kpi-grid">
    <div class="kpi-card kpi-card--primary">
        <div>
            <div class="kpi-card__label">Predicted Demand (<?= (int)$forecast['horizon_days'] ?>d)</div>
            <div class="kpi-card__value mono"><?= format_qty($forecast['predicted_qty']) ?></div>
            <div class="kpi-card__meta">80% Interval: <?= format_qty($forecast['lower_bound']) ?> &ndash; <?= format_qty($forecast['upper_bound']) ?></div>
        </div>
    </div>
    <div class="kpi-card kpi-card--warning">
        <div>
            <div class="kpi-card__label">Recommended Reorder Qty</div>
            <div class="kpi-card__value mono"><?= format_qty($forecast['recommended_reorder_qty']) ?></div>
            <div class="kpi-card__meta">On Hand: <?= format_qty($forecast['current_stock']) ?> (Reorder Lvl: <?= format_qty($forecast['reorder_level']) ?>)</div>
        </div>
    </div>
    <div class="kpi-card kpi-card--info">
        <div>
            <div class="kpi-card__label">Winning Model</div>
            <div class="kpi-card__value" style="font-size:1.25rem;"><?= e($forecast['model_name']) ?></div>
            <div class="kpi-card__meta">MAE: <?= number_format((float)$forecast['mae'], 2) ?><?= $forecast['mape'] !== null ? ' &middot; MAPE: ' . number_format((float)$forecast['mape'], 1) . '%' : '' ?></div>
        </div>
    </div>
    <div class="kpi-card kpi-card--success">
        <div>
            <div class="kpi-card__label">Statistical Confidence</div>
            <div class="kpi-card__value"><span class="status-badge <?= $confCls ?>"><?= strtoupper(e($forecast['confidence_level'])) ?></span></div>
            <div class="kpi-card__meta"><?= (int)$forecast['history_days_used'] ?> active sales day(s) in 90d window</div>
        </div>
    </div>
</section>

<section class="card" style="margin-block-end:20px;">
    <div class="card-header"><h2 class="card-header__title">Historical vs Predicted Daily Demand &mdash; <?= e($forecast['product_name']) ?></h2></div>
    <div class="card-body" style="height:260px;">
        <canvas id="fcChart"></canvas>
    </div>
</section>
<?php endif; ?>

<section class="card">
    <div class="card-header">
        <h2 class="card-header__title">Traceable AI Purchase Recommendations (<?= $horizon ?>-Day Horizon)</h2>
        <span class="toolbar-meta">Human manager approval required before issuing POs</span>
    </div>
    <div class="table-responsive">
        <table class="table table-stack">
            <thead>
                <tr>
                    <th>Product</th>
                    <th>Signal</th>
                    <th style="text-align:end;">On Hand</th>
                    <th style="text-align:end;">Forecast (80% Band)</th>
                    <th style="text-align:end;">Suggested Order</th>
                    <th>Best Supplier</th>
                    <th>Action</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($recommendations as $r):
                    $sigCls = $r['signal'] === 'stockout_risk' ? 'status-badge--danger'
                            : ($r['signal'] === 'reorder_soon' ? 'status-badge--warning'
                            : ($r['signal'] === 'slow_moving' || $r['signal'] === 'overstocked' ? 'status-badge--info' : 'status-badge--success'));
                ?>
                <tr>
                    <td data-label="Product">
                        <div class="cell-primary"><a href="?product_id=<?= (int)$r['product_id'] ?>&horizon=<?= $horizon ?>"><?= e($r['product_name']) ?></a></div>
                        <div class="cell-sub mono"><?= e($r['model_name']) ?> &middot; <?= strtoupper(e($r['confidence_level'])) ?> conf.</div>
                    </td>
                    <td data-label="Signal"><span class="status-badge <?= $sigCls ?>"><?= ucfirst(str_replace('_', ' ', e($r['signal']))) ?></span></td>
                    <td data-label="On Hand" class="cell-num mono"><?= format_qty($r['current_stock']) ?></td>
                    <td data-label="Forecast" class="cell-num mono">
                        <?= format_qty($r['predicted_qty']) ?>
                        <div class="cell-sub">[<?= format_qty($r['lower_bound']) ?>&ndash;<?= format_qty($r['upper_bound']) ?>]</div>
                    </td>
                    <td data-label="Suggested" class="cell-num mono" style="font-weight:700;color:<?= $r['recommended_reorder_qty'] > 0 ? 'var(--primary)' : 'var(--muted)' ?>;">
                        <?= format_qty($r['recommended_reorder_qty']) ?>
                    </td>
                    <td data-label="Supplier">
                        <div><?= e($r['supplier_name']) ?></div>
                        <div class="cell-sub mono"><?= format_money($r['estimated_unit_cost']) ?></div>
                    </td>
                    <td data-label="Action">
                        <?php if ($r['recommended_reorder_qty'] > 0 && Auth::can($pdo, 'purchases.manage')): ?>
                        <?= post_action_btn('forecasting.php', [
                            'form_action' => 'create_suggested_req',
                            'product_id'  => (int)$r['product_id'],
                            'qty'         => $r['recommended_reorder_qty'],
                            'unit_cost'   => $r['estimated_unit_cost'],
                            'supplier_id' => (int)($r['supplier_id'] ?? 0),
                        ], 'Create Requisition', 'btn btn-sm btn-primary', 'Submit a Purchase Requisition for manager approval?') ?>
                        <?php else: ?>
                        <span class="cell-sub">&mdash;</span>
                        <?php endif; ?>
                    </td>
                </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</section>

<?php if ($forecast):
    $histLabels = $forecast['historical_dates'];
    $futLabels = [];
    for ($i = 1; $i <= count($forecast['daily_forecast']); $i++) {
        $futLabels[] = date('Y-m-d', strtotime("+{$i} days"));
    }
    $allLabels = array_merge($histLabels, $futLabels);
    $histSeries = array_merge($forecast['historical_values'], array_fill(0, count($futLabels), null));
    $predSeries = array_merge(array_fill(0, count($histLabels), null), $forecast['daily_forecast']);
?>
<script>
new Chart(document.getElementById('fcChart'), {
    type: 'line',
    data: {
        labels: <?= json_encode($allLabels) ?>,
        datasets: [
            { label: 'Actual Daily Sales (Historical)', data: <?= json_encode($histSeries) ?>, borderColor: '#1f2937', backgroundColor: 'rgba(31,41,55,0.1)', tension: 0.25, fill: true },
            { label: 'Predicted Demand (<?= e($forecast['model_name']) ?>)', data: <?= json_encode($predSeries) ?>, borderColor: '#d96b06', borderDash: [6, 4], tension: 0.25, fill: false }
        ]
    },
    options: { responsive: true, maintainAspectRatio: false, scales: { y: { beginAtZero: true } } }
});
</script>
<?php endif; ?>

<?php include __DIR__ . '/../../includes/footer.php'; ?>
