<?php
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/helpers.php';

use App\Core\Auth;
use App\Core\ErrorHandler;
use App\Core\Flash;
use App\Core\TenantScope;
use App\Services\WarehouseWorkflowService;

Auth::requirePermission($pdo, 'branches.manage');
$tenantId = TenantScope::id($pdo);

if (is_post()) {
    $fa = $_POST['form_action'] ?? '';
    try {
        if ($fa === 'add_location') {
            WarehouseWorkflowService::createLocation(
                $pdo,
                (int)$_POST['warehouse_id'],
                (string)$_POST['aisle'],
                (string)$_POST['rack'],
                (string)$_POST['bin_code'],
                (string)($_POST['label'] ?? ''),
                $tenantId
            );
            Flash::set('success', 'Storage bin location created.');
        } elseif ($fa === 'cycle_count') {
            $whId = (int)$_POST['warehouse_id'];
            $counted = [];
            foreach (($_POST['counted_qty'] ?? []) as $pid => $val) {
                if ($val === '' || $val === null) continue;
                $counted[(int)$pid] = (float)$val;
            }
            $cntId = WarehouseWorkflowService::createAndReconcileCount($pdo, $whId, $counted, trim((string)($_POST['notes'] ?? '')), (int)Auth::id(), $tenantId);
            Flash::set('success', "Cycle count #{$cntId} reconciled and stock variances posted.");
        }
    } catch (RuntimeException $e) {
        Flash::set('danger', $e->getMessage());
    } catch (Throwable $e) {
        ErrorHandler::log('WH_LOC_ERR', $e->getMessage());
        Flash::set('danger', 'Unable to save warehouse location or cycle count.');
    }
    redirect('locations.php?wh_id=' . (int)($_POST['warehouse_id'] ?? 0));
}

$wSt = $pdo->prepare("SELECT id, code, name FROM warehouses WHERE tenant_id = ? AND is_active = 1 ORDER BY is_default DESC, name ASC");
$wSt->execute([$tenantId]);
$warehouses = $wSt->fetchAll();

$selWh = (int)($_GET['wh_id'] ?? ($warehouses[0]['id'] ?? 0));

$locSt = $pdo->prepare("
    SELECT l.*, w.name AS warehouse_name
    FROM warehouse_locations l
    JOIN warehouses w ON w.id = l.warehouse_id
    WHERE l.tenant_id = ?
    ORDER BY w.name ASC, l.aisle ASC, l.rack ASC, l.bin_code ASC
");
$locSt->execute([$tenantId]);
$locations = $locSt->fetchAll();

$whProds = [];
if ($selWh > 0) {
    $wpSt = $pdo->prepare("
        SELECT p.id, p.name, p.sku, COALESCE(ws.stock_qty, 0) AS wh_qty
        FROM products p
        LEFT JOIN warehouse_stock ws ON ws.product_id = p.id AND ws.warehouse_id = ?
        WHERE p.tenant_id = ? AND p.is_active = 1
        ORDER BY p.name ASC
        LIMIT 80
    ");
    $wpSt->execute([$selWh, $tenantId]);
    $whProds = $wpSt->fetchAll();
}

$cntSt = $pdo->prepare("
    SELECT sc.*, w.name AS warehouse_name, u.full_name AS staff_name,
           (SELECT COUNT(*) FROM stock_count_items sci WHERE sci.count_id = sc.id) AS sku_counted
    FROM stock_counts sc
    JOIN warehouses w ON w.id = sc.warehouse_id
    LEFT JOIN users u ON u.id = sc.reconciled_by
    WHERE sc.tenant_id = ?
    ORDER BY sc.id DESC
    LIMIT 25
");
$cntSt->execute([$tenantId]);
$counts = $cntSt->fetchAll();

$pageTitle = page_title('Warehouse Bins & Cycle Counts');
include __DIR__ . '/../../includes/header.php';
include __DIR__ . '/../../includes/navbar.php';
?>

<div class="page-head">
    <div>
        <h1 class="page-head__title">Storage Bins &amp; Physical Cycle Counts</h1>
        <p class="page-head__sub">Map warehouse aisles, racks, and bins, and reconcile physical inventory counts</p>
    </div>
    <div class="page-head__actions">
        <a href="index.php" class="btn btn-outline-secondary btn-sm">← Warehouses</a>
        <a href="transfers.php" class="btn btn-primary btn-sm">Stock Transfers</a>
    </div>
</div>

<div style="display:grid;grid-template-columns:340px minmax(0,1fr);gap:18px;align-items:start;margin-block-end:20px;">
    <section class="card">
        <div class="card-header"><h2 class="card-header__title">Add Storage Bin</h2></div>
        <div class="card-body">
            <form method="post">
                <?= csrf_field() ?>
                <input type="hidden" name="form_action" value="add_location">
                <div class="mb-2">
                    <label class="form-label" for="locWh">Warehouse *</label>
                    <select id="locWh" name="warehouse_id" class="form-select" required>
                        <?php foreach ($warehouses as $w): ?>
                        <option value="<?= (int)$w['id'] ?>" <?= $selWh === (int)$w['id'] ? 'selected' : '' ?>><?= e($w['name']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div style="display:grid;grid-template-columns:1fr 1fr;gap:8px;" class="mb-2">
                    <div><label class="form-label" for="locAisle">Aisle *</label><input id="locAisle" type="text" name="aisle" class="form-control mono" required placeholder="A1"></div>
                    <div><label class="form-label" for="locRack">Rack *</label><input id="locRack" type="text" name="rack" class="form-control mono" required placeholder="R04"></div>
                </div>
                <div class="mb-2">
                    <label class="form-label" for="locBin">Bin Code *</label>
                    <input id="locBin" type="text" name="bin_code" class="form-control mono" required placeholder="A1-R04-B2">
                </div>
                <div class="mb-3">
                    <label class="form-label" for="locLbl">Description / Section</label>
                    <input id="locLbl" type="text" name="label" class="form-control" placeholder="e.g. Fasteners & Bolts">
                </div>
                <button type="submit" class="btn btn-primary" style="width:100%;">Add Bin Location</button>
            </form>
        </div>
    </section>

    <section class="card">
        <div class="card-header"><h2 class="card-header__title">Configured Storage Bins</h2><span class="toolbar-meta"><?= count($locations) ?> bins</span></div>
        <?php if (empty($locations)): ?>
        <div class="empty-state"><div class="empty-state__title">No bin locations mapped yet</div><div class="empty-state__desc">Define aisle/rack/bin codes to speed up picking and cycle counts.</div></div>
        <?php else: ?>
        <div class="table-responsive">
            <table class="table">
                <thead><tr><th>Warehouse</th><th>Bin Code</th><th>Aisle / Rack</th><th>Section</th></tr></thead>
                <tbody>
                    <?php foreach ($locations as $l): ?>
                    <tr>
                        <td><?= e($l['warehouse_name']) ?></td>
                        <td class="mono cell-primary" style="color:var(--primary);"><?= e($l['bin_code']) ?></td>
                        <td class="mono"><?= e($l['aisle']) ?> / <?= e($l['rack']) ?></td>
                        <td><?= e($l['label'] ?: '—') ?></td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php endif; ?>
    </section>
</div>

<!-- Physical Cycle Count Reconciliation -->
<section class="card" style="margin-block-end:20px;">
    <div class="card-header">
        <h2 class="card-header__title">Physical Cycle Count &amp; Stock Reconciliation</h2>
        <form method="get" style="display:flex;gap:6px;">
            <select name="wh_id" class="form-select" style="height:32px;width:auto;" onchange="this.form.submit()">
                <?php foreach ($warehouses as $w): ?>
                <option value="<?= (int)$w['id'] ?>" <?= $selWh === (int)$w['id'] ? 'selected' : '' ?>><?= e($w['name']) ?></option>
                <?php endforeach; ?>
            </select>
        </form>
    </div>
    <form method="post">
        <?= csrf_field() ?>
        <input type="hidden" name="form_action" value="cycle_count">
        <input type="hidden" name="warehouse_id" value="<?= $selWh ?>">
        <div class="table-responsive" style="max-height:360px;overflow-y:auto;">
            <table class="table">
                <thead><tr><th>Product</th><th style="text-align:end;">System Qty</th><th style="width:150px;">Physical Count</th></tr></thead>
                <tbody>
                    <?php foreach ($whProds as $wp): ?>
                    <tr>
                        <td><div class="cell-primary"><?= e($wp['name']) ?></div><?php if ($wp['sku']): ?><div class="cell-sub mono"><?= e($wp['sku']) ?></div><?php endif; ?></td>
                        <td class="cell-num mono"><?= format_qty($wp['wh_qty']) ?></td>
                        <td><input type="number" name="counted_qty[<?= (int)$wp['id'] ?>]" class="form-control mono" min="0" step="0.01" placeholder="Leave blank to skip"></td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <div class="card-body" style="border-block-start:1px solid var(--border);display:flex;gap:10px;align-items:center;flex-wrap:wrap;">
            <input type="text" name="notes" class="form-control" style="flex:1;min-inline-size:220px;" placeholder="Cycle count reason / audit ref">
            <button type="submit" class="btn btn-dark">Post Cycle Count &amp; Reconcile Variances</button>
        </div>
    </form>
</section>

<?php if (!empty($counts)): ?>
<section class="card">
    <div class="card-header"><h2 class="card-header__title">Recent Cycle Counts</h2></div>
    <div class="table-responsive">
        <table class="table">
            <thead><tr><th>Count #</th><th>Warehouse</th><th>SKUs</th><th>Reconciled By</th><th>Date</th></tr></thead>
            <tbody>
                <?php foreach ($counts as $c): ?>
                <tr>
                    <td class="mono cell-primary"><?= e($c['count_number']) ?></td>
                    <td><?= e($c['warehouse_name']) ?></td>
                    <td class="mono"><?= (int)$c['sku_counted'] ?></td>
                    <td><?= e($c['staff_name'] ?: 'Staff') ?></td>
                    <td class="mono" style="color:var(--muted);"><?= date('d M Y, H:i', strtotime($c['created_at'])) ?></td>
                </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</section>
<?php endif; ?>

<?php include __DIR__ . '/../../includes/footer.php'; ?>
