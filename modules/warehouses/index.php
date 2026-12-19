<?php
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/helpers.php';

use App\Core\Auth;
use App\Core\Flash;
use App\Core\TenantScope;

Auth::requirePermission($pdo, 'branches.manage');
$tenantId = TenantScope::id($pdo);

if (is_post()) {
    $branchId = (int)($_POST['branch_id'] ?? 0);
    $code     = strtoupper(trim($_POST['code'] ?? ''));
    $name     = trim($_POST['name'] ?? '');
    $loc      = trim($_POST['location'] ?? '');

    if ($branchId <= 0 || $code === '' || $name === '') {
        Flash::set('danger', 'Branch, warehouse code, and name are required.');
    } elseif (!TenantScope::find($pdo, 'branches', $branchId, $tenantId)) {
        Flash::set('danger', 'Selected branch not found.');
    } else {
        try {
            $pdo->prepare("INSERT INTO warehouses (tenant_id, branch_id, code, name, location, is_default, is_active) VALUES (?, ?, ?, ?, ?, 0, 1)")
                ->execute([$tenantId, $branchId, $code, $name, $loc ?: null]);
            Flash::set('success', "Warehouse '{$name}' created.");
        } catch (Throwable $e) {
            Flash::set('danger', 'Warehouse code already exists.');
        }
    }
    redirect('index.php');
}

$bSt = $pdo->prepare("SELECT id, name FROM branches WHERE tenant_id = ? AND is_active = 1 ORDER BY is_default DESC, name ASC");
$bSt->execute([$tenantId]);
$branches = $bSt->fetchAll();

$wSt = $pdo->prepare("
    SELECT w.*, b.name AS branch_name,
           (SELECT COUNT(*) FROM warehouse_stock ws WHERE ws.warehouse_id = w.id AND ws.stock_qty > 0) AS sku_count,
           (SELECT COALESCE(SUM(ws.stock_qty), 0) FROM warehouse_stock ws WHERE ws.warehouse_id = w.id) AS total_units,
           (SELECT COALESCE(SUM(GREATEST(0, ws.stock_qty) * p.cost_price), 0)
            FROM warehouse_stock ws JOIN products p ON p.id = ws.product_id
            WHERE ws.warehouse_id = w.id AND p.tenant_id = ?) AS cost_value
    FROM warehouses w
    JOIN branches b ON b.id = w.branch_id
    WHERE w.tenant_id = ?
    ORDER BY w.is_default DESC, w.id ASC
");
$wSt->execute([$tenantId, $tenantId]);
$warehouses = $wSt->fetchAll();

$viewWh = (int)($_GET['wh_id'] ?? ($warehouses[0]['id'] ?? 0));
$whStock = [];
if ($viewWh > 0 && TenantScope::find($pdo, 'warehouses', $viewWh, $tenantId)) {
    $st = $pdo->prepare("
        SELECT p.id, p.name, p.sku, p.cost_price, COALESCE(u.short_name, 'pcs') AS unit_short, ws.stock_qty
        FROM warehouse_stock ws
        JOIN products p ON p.id = ws.product_id
        LEFT JOIN units u ON u.id = p.unit_id
        WHERE ws.warehouse_id = ? AND p.tenant_id = ?
        ORDER BY ws.stock_qty DESC, p.name ASC
        LIMIT 200
    ");
    $st->execute([$viewWh, $tenantId]);
    $whStock = $st->fetchAll();
}

$pageTitle = page_title('Multiple Warehouses');
include __DIR__ . '/../../includes/header.php';
include __DIR__ . '/../../includes/navbar.php';
?>

<div class="page-head">
    <div>
        <h1 class="page-head__title">Warehouses &amp; Yards</h1>
        <p class="page-head__sub">Manage shop floors, bulk timber/cement yards, and inspect per-warehouse stock</p>
    </div>
    <div class="page-head__actions">
        <a href="<?= BASE_URL ?>/modules/branches/index.php" class="btn btn-outline-secondary btn-sm">Branches</a>
        <a href="locations.php" class="btn btn-outline-secondary btn-sm">Bins &amp; Cycle Counts</a>
        <a href="transfers.php" class="btn btn-primary btn-sm">Transfer Stock Between Warehouses</a>
    </div>
</div>

<div style="display:grid;grid-template-columns:340px minmax(0,1fr);gap:18px;align-items:start;margin-block-end:20px;">
    <section class="card">
        <div class="card-header"><h2 class="card-header__title">Add Warehouse / Yard</h2></div>
        <div class="card-body">
            <form method="post">
                <div class="mb-3">
                    <label class="form-label" for="whBr">Branch *</label>
                    <select id="whBr" name="branch_id" class="form-select" required>
                        <?php foreach ($branches as $b): ?>
                        <option value="<?= (int)$b['id'] ?>"><?= e($b['name']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="mb-3">
                    <label class="form-label" for="whCode">Warehouse Code *</label>
                    <input id="whCode" type="text" name="code" class="form-control mono" required placeholder="e.g. WH-YARD2">
                </div>
                <div class="mb-3">
                    <label class="form-label" for="whName">Warehouse Name *</label>
                    <input id="whName" type="text" name="name" class="form-control" required placeholder="e.g. Steel & Cement Yard">
                </div>
                <div class="mb-3">
                    <label class="form-label" for="whLoc">Location / Bay</label>
                    <input id="whLoc" type="text" name="location" class="form-control" placeholder="e.g. Back Lot, Industrial Zone">
                </div>
                <button type="submit" class="btn btn-primary" style="width:100%;">Create Warehouse</button>
            </form>
        </div>
    </section>

    <section class="card">
        <div class="card-header"><h2 class="card-header__title">Warehouses</h2><span class="toolbar-meta"><?= count($warehouses) ?> locations</span></div>
        <div class="table-responsive">
            <table class="table table-stack">
                <thead>
                    <tr><th>Warehouse</th><th>Branch</th><th style="text-align:center;">Active SKUs</th><th style="text-align:end;">Total Units</th><th style="text-align:end;">Cost Value</th><th></th></tr>
                </thead>
                <tbody>
                    <?php foreach ($warehouses as $w): ?>
                    <tr>
                        <td data-label="Warehouse">
                            <div class="cell-primary"><?= e($w['name']) ?></div>
                            <div class="cell-sub mono"><?= e($w['code']) ?><?= $w['location'] ? ' · ' . e($w['location']) : '' ?></div>
                        </td>
                        <td data-label="Branch"><span class="sku-chip"><?= e($w['branch_name']) ?></span></td>
                        <td data-label="SKUs" style="text-align:center;" class="mono"><?= (int)$w['sku_count'] ?></td>
                        <td data-label="Units" class="cell-num"><?= format_qty($w['total_units']) ?></td>
                        <td data-label="Value" class="cell-num cell-primary"><?= format_money($w['cost_value']) ?></td>
                        <td style="text-align:end;">
                            <a href="?wh_id=<?= (int)$w['id'] ?>" class="btn btn-sm <?= $viewWh === (int)$w['id'] ? 'btn-dark' : 'btn-outline-secondary' ?>">Inspect Stock</a>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </section>
</div>

<!-- Selected Warehouse Stock Table -->
<section class="card">
    <div class="card-header">
        <h2 class="card-header__title">Stock Inside Selected Warehouse</h2>
        <span class="toolbar-meta"><?= count($whStock) ?> products</span>
    </div>
    <?php if (empty($whStock)): ?>
    <div class="empty-state">
        <div class="empty-state__title">No stock recorded in this warehouse yet</div>
        <div class="empty-state__desc">Transfer inventory from another warehouse or receive a GRN to stock this location.</div>
        <a href="transfers.php" class="btn btn-primary btn-sm">Transfer Stock Here</a>
    </div>
    <?php else: ?>
    <div class="table-responsive">
        <table class="table">
            <thead><tr><th>Product</th><th>SKU</th><th style="text-align:end;">Quantity in Warehouse</th></tr></thead>
            <tbody>
                <?php foreach ($whStock as $ws): ?>
                <tr>
                    <td class="cell-primary"><?= e($ws['name']) ?></td>
                    <td class="mono" style="color:var(--muted);"><?= e($ws['sku'] ?: '—') ?></td>
                    <td class="cell-num cell-primary"><?= format_qty($ws['stock_qty']) ?> <?= e($ws['unit_short']) ?></td>
                </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <?php endif; ?>
</section>

<?php include __DIR__ . '/../../includes/footer.php'; ?>
