<?php
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/helpers.php';

use App\Core\Auth;
use App\Core\ErrorHandler;
use App\Core\Flash;
use App\Core\TenantScope;
use App\Services\DeliveryService;

Auth::requirePermission($pdo, 'deliveries.manage');
$tenantId = TenantScope::id($pdo);

if (is_post() && ($_POST['form_action'] ?? '') === 'set_status') {
    try {
        $did = (int)($_POST['id'] ?? 0);
        TenantScope::assertOwns($pdo, 'deliveries', $did, $tenantId);
        $newStatus = (string)($_POST['set_status'] ?? '');
        $recvName  = trim((string)($_POST['received_by_name'] ?? ''));
        $podRef    = trim((string)($_POST['proof_of_delivery'] ?? ''));
        DeliveryService::updateStatus($pdo, $did, $newStatus, $recvName ?: null, $podRef ?: null, $tenantId);
        Flash::set('success', 'Delivery status updated to ' . ucfirst(str_replace('_', ' ', $newStatus)) . '.');
    } catch (RuntimeException $e) {
        Flash::set('danger', $e->getMessage());
    } catch (Throwable $e) {
        ErrorHandler::log('DELIVERY_STATUS_ERR', $e->getMessage());
        Flash::set('danger', 'Unable to update delivery status.');
    }
    redirect('index.php');
}

if (is_post()) {
    try {
        $did = DeliveryService::create($pdo, $_POST, Auth::id(), $tenantId);
        Flash::set('success', 'Delivery scheduled successfully.');
        redirect('note.php?id=' . $did);
    } catch (RuntimeException $e) {
        Flash::set('danger', $e->getMessage());
    } catch (Throwable $e) {
        ErrorHandler::log('DELIVERY_CREATE_ERR', $e->getMessage());
        Flash::set('danger', 'Unable to schedule delivery.');
    }
}

$dSt = $pdo->prepare("SELECT id, name, phone FROM delivery_drivers WHERE tenant_id = ? AND is_active = 1 ORDER BY name ASC");
$dSt->execute([$tenantId]);
$drivers = $dSt->fetchAll();

$vSt = $pdo->prepare("SELECT id, vehicle_no, vehicle_type, capacity_kg FROM delivery_vehicles WHERE tenant_id = ? AND is_active = 1 ORDER BY vehicle_no ASC");
$vSt->execute([$tenantId]);
$vehicles = $vSt->fetchAll();

// Optional prefill from Receipt (?sale_id=...)
$prefillSale = null;
$prefillSaleId = (int)($_GET['sale_id'] ?? 0);
if ($prefillSaleId > 0) {
    $st = $pdo->prepare("
        SELECT s.id, s.customer_id, c.name AS customer_name, c.phone AS customer_phone, c.address AS customer_address
        FROM sales s LEFT JOIN customers c ON c.id = s.customer_id
        WHERE s.id = ? AND s.tenant_id = ?
    ");
    $st->execute([$prefillSaleId, $tenantId]);
    $prefillSale = $st->fetch();
}

$statusFilter = (string)($_GET['status'] ?? '');
$where = 'd.tenant_id = ?';
$params = [$tenantId];
if (in_array($statusFilter, DeliveryService::STATUSES, true)) {
    $where .= ' AND d.status = ?';
    $params[] = $statusFilter;
}

$stmt = $pdo->prepare("
    SELECT d.*
    FROM deliveries d
    WHERE {$where}
    ORDER BY FIELD(d.status,'pending','scheduled','picking','packed','dispatched','in_transit','partially_delivered','delivered','failed','cancelled'),
             d.scheduled_date ASC, d.id DESC
    LIMIT 150
");
$stmt->execute($params);
$deliveries = $stmt->fetchAll();

$pendingCnt   = count(array_filter($deliveries, fn($d) => in_array($d['status'], ['pending', 'scheduled', 'picking', 'packed'], true)));
$inTransitCnt = count(array_filter($deliveries, fn($d) => in_array($d['status'], ['dispatched', 'in_transit'], true)));
$deliveredCnt = count(array_filter($deliveries, fn($d) => in_array($d['status'], ['delivered', 'partially_delivered'], true)));

$pageTitle = page_title('Delivery Management');
include __DIR__ . '/../../includes/header.php';
include __DIR__ . '/../../includes/navbar.php';
?>

<div class="page-head">
    <div>
        <h1 class="page-head__title">Delivery &amp; Site Dispatch</h1>
        <p class="page-head__sub">Schedule lorry/van deliveries with fleet assignment, 10-stage status tracking, and Proof of Delivery (POD)</p>
    </div>
    <div class="page-head__actions">
        <a href="fleet.php" class="btn btn-outline-secondary btn-sm">Drivers, Vehicles &amp; Fleet Report</a>
    </div>
</div>

<section class="kpi-grid">
    <div class="kpi-card kpi-card--warning"><div><div class="kpi-card__label">Pending / Picking / Packed</div><div class="kpi-card__value"><?= $pendingCnt ?></div><div class="kpi-card__meta">Pre-dispatch queue</div></div></div>
    <div class="kpi-card kpi-card--info"><div><div class="kpi-card__label">Dispatched / In Transit</div><div class="kpi-card__value"><?= $inTransitCnt ?></div><div class="kpi-card__meta">On the road</div></div></div>
    <div class="kpi-card kpi-card--success"><div><div class="kpi-card__label">Delivered / Partial</div><div class="kpi-card__value" style="color:var(--success);"><?= $deliveredCnt ?></div><div class="kpi-card__meta">Completed drops</div></div></div>
</section>

<div style="display:grid;grid-template-columns:360px minmax(0,1fr);gap:18px;align-items:start;">
    <section class="card">
        <div class="card-header"><h2 class="card-header__title">Schedule Delivery</h2></div>
        <div class="card-body">
            <form method="post">
                <?= csrf_field() ?>
                <input type="hidden" name="customer_id" value="<?= (int)($prefillSale['customer_id'] ?? 0) ?>">
                <div class="mb-3">
                    <label class="form-label" for="dlSale">Linked Sale # (Optional)</label>
                    <input id="dlSale" type="number" name="sale_id" class="form-control mono" value="<?= $prefillSaleId ?: '' ?>" placeholder="e.g. 15">
                </div>
                <div class="mb-3">
                    <label class="form-label" for="dlName">Recipient / Site Contact *</label>
                    <input id="dlName" type="text" name="customer_name" class="form-control" value="<?= e($prefillSale['customer_name'] ?? '') ?>" required>
                </div>
                <div class="mb-3">
                    <label class="form-label" for="dlPhone">Contact Phone</label>
                    <input id="dlPhone" type="tel" name="customer_phone" class="form-control mono" value="<?= e($prefillSale['customer_phone'] ?? '') ?>">
                </div>
                <div class="mb-3">
                    <label class="form-label" for="dlAddr">Site / Delivery Address *</label>
                    <textarea id="dlAddr" name="delivery_address" rows="2" class="form-control" required><?= e($prefillSale['customer_address'] ?? '') ?></textarea>
                </div>
                <div style="display:grid;grid-template-columns:1fr 1fr;gap:10px;" class="mb-3">
                    <div>
                        <label class="form-label" for="dlDriverId">Registered Driver</label>
                        <select id="dlDriverId" name="driver_id" class="form-select">
                            <option value="">&mdash; Custom / Unassigned &mdash;</option>
                            <?php foreach ($drivers as $dr): ?>
                            <option value="<?= (int)$dr['id'] ?>"><?= e($dr['name']) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div>
                        <label class="form-label" for="dlVehId">Fleet Vehicle</label>
                        <select id="dlVehId" name="vehicle_id" class="form-select">
                            <option value="">&mdash; Custom / Unassigned &mdash;</option>
                            <?php foreach ($vehicles as $vh): ?>
                            <option value="<?= (int)$vh['id'] ?>"><?= e($vh['vehicle_no']) ?> (<?= e($vh['vehicle_type']) ?>)</option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                </div>
                <div style="display:grid;grid-template-columns:1fr 1fr;gap:10px;" class="mb-3">
                    <div>
                        <label class="form-label" for="dlDriver">Or Driver Name</label>
                        <input id="dlDriver" type="text" name="driver_name" class="form-control" placeholder="Fallback driver">
                    </div>
                    <div>
                        <label class="form-label" for="dlVeh">Or Vehicle #</label>
                        <input id="dlVeh" type="text" name="vehicle_no" class="form-control mono" placeholder="WP-LD-4021">
                    </div>
                </div>
                <div style="display:grid;grid-template-columns:1fr 1fr;gap:10px;" class="mb-3">
                    <div>
                        <label class="form-label" for="dlDate">Delivery Date *</label>
                        <input id="dlDate" type="date" name="scheduled_date" class="form-control" value="<?= date('Y-m-d') ?>" required>
                    </div>
                    <div>
                        <label class="form-label" for="dlFee">Transport Fee</label>
                        <input id="dlFee" type="number" name="delivery_fee" class="form-control mono" min="0" step="0.01" value="0.00">
                    </div>
                </div>
                <div class="mb-3">
                    <label class="form-label" for="dlStatus">Initial Status</label>
                    <select id="dlStatus" name="status" class="form-select">
                        <option value="pending">Pending</option>
                        <option value="scheduled">Scheduled</option>
                        <option value="picking">Picking</option>
                        <option value="packed">Packed</option>
                    </select>
                </div>
                <div class="mb-3">
                    <label class="form-label" for="dlNotes">Unloading / Gate Notes</label>
                    <input id="dlNotes" type="text" name="notes" class="form-control" placeholder="Call site engineer 15 mins prior">
                </div>
                <button type="submit" class="btn btn-primary" style="width:100%;">Create Delivery Order</button>
            </form>
        </div>
    </section>

    <section class="card">
        <div class="card-header">
            <h2 class="card-header__title">Dispatch Queue</h2>
            <div style="display:flex;gap:5px;flex-wrap:wrap;">
                <?php foreach (['' => 'All', 'pending' => 'Pending', 'scheduled' => 'Scheduled', 'picking' => 'Picking', 'dispatched' => 'Dispatched', 'in_transit' => 'In Transit', 'delivered' => 'Delivered', 'failed' => 'Failed'] as $k => $lbl): ?>
                <a href="index.php<?= $k ? '?status=' . $k : '' ?>" class="btn btn-sm <?= $statusFilter === $k ? 'btn-dark' : 'btn-outline-secondary' ?>"><?= $lbl ?></a>
                <?php endforeach; ?>
            </div>
        </div>
        <?php if (empty($deliveries)): ?>
        <div class="empty-state">
            <div class="empty-state__title">No deliveries scheduled</div>
            <div class="empty-state__desc">Schedule hardware deliveries directly from a Receipt or using the form on the left.</div>
        </div>
        <?php else: ?>
        <div class="table-responsive" tabindex="0" role="region" aria-label="Deliveries table">
            <table class="table table-stack">
                <thead>
                    <tr><th>Delivery #</th><th>Recipient &amp; Site</th><th>Driver / Vehicle</th><th>Status &amp; POD</th><th>Update Status</th></tr>
                </thead>
                <tbody>
                    <?php foreach ($deliveries as $d):
                        $st = (string)$d['status'];
                        $cls = in_array($st, ['delivered', 'partially_delivered'], true) ? 'status-badge--success'
                             : (in_array($st, ['cancelled', 'failed'], true) ? 'status-badge--danger'
                             : (in_array($st, ['pending', 'scheduled', 'picking', 'packed'], true) ? 'status-badge--warning' : 'status-badge--info'));
                    ?>
                    <tr>
                        <td data-label="Delivery #">
                            <div class="mono cell-primary" style="color:var(--primary);"><?= e($d['delivery_number']) ?></div>
                            <div class="cell-sub mono"><?= date('d M Y', strtotime($d['scheduled_date'])) ?><?= $d['sale_id'] ? ' &middot; Sale #' . (int)$d['sale_id'] : '' ?></div>
                        </td>
                        <td data-label="Recipient">
                            <div class="cell-primary"><?= e($d['customer_name']) ?></div>
                            <div class="cell-sub"><?= e($d['delivery_address']) ?></div>
                        </td>
                        <td data-label="Driver">
                            <div><?= e($d['driver_name'] ?: 'Unassigned') ?></div>
                            <?php if ($d['vehicle_no']): ?><div class="cell-sub mono"><?= e($d['vehicle_no']) ?></div><?php endif; ?>
                        </td>
                        <td data-label="Status">
                            <span class="status-badge <?= $cls ?>"><?= ucfirst(str_replace('_', ' ', e($st))) ?></span>
                            <?php if (!empty($d['received_by_name'])): ?>
                            <div class="cell-sub">Signed: <?= e($d['received_by_name']) ?></div>
                            <?php endif; ?>
                            <?php if (!empty($d['proof_of_delivery'])): ?>
                            <div class="cell-sub mono">POD: <?= e($d['proof_of_delivery']) ?></div>
                            <?php endif; ?>
                        </td>
                        <td data-label="Actions">
                            <div class="module-actions" style="flex-direction:column;align-items:stretch;gap:6px;">
                                <a href="note.php?id=<?= (int)$d['id'] ?>" class="btn btn-sm btn-outline-secondary">Delivery Note</a>
                                <form method="post" style="display:flex;flex-direction:column;gap:4px;">
                                    <?= csrf_field() ?>
                                    <input type="hidden" name="form_action" value="set_status">
                                    <input type="hidden" name="id" value="<?= (int)$d['id'] ?>">
                                    <select name="set_status" class="form-select" style="height:28px;font-size:0.78rem;padding:2px 6px;">
                                        <?php foreach (DeliveryService::STATUSES as $opt): ?>
                                        <option value="<?= e($opt) ?>" <?= $opt === $st ? 'selected' : '' ?>><?= ucfirst(str_replace('_', ' ', $opt)) ?></option>
                                        <?php endforeach; ?>
                                    </select>
                                    <input type="text" name="received_by_name" class="form-control" style="height:26px;font-size:0.76rem;padding:2px 6px;" placeholder="POD Receiver (if delivered)" value="<?= e($d['received_by_name'] ?? '') ?>">
                                    <button type="submit" class="btn btn-sm btn-primary">Save</button>
                                </form>
                            </div>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php endif; ?>
    </section>
</div>

<?php include __DIR__ . '/../../includes/footer.php'; ?>
