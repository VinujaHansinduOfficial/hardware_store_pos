<?php
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/helpers.php';

use App\Core\Auth;
use App\Core\Flash;
use App\Core\TenantScope;

Auth::requirePermission($pdo, 'deliveries.manage');
$tenantId = TenantScope::id($pdo);

if (is_post()) {
    $fa = $_POST['form_action'] ?? '';
    if ($fa === 'add_driver') {
        $name = trim((string)($_POST['name'] ?? ''));
        if ($name !== '') {
            $pdo->prepare("INSERT INTO delivery_drivers (tenant_id, name, phone, license_no, is_active) VALUES (?, ?, ?, ?, 1)")
                ->execute([$tenantId, $name, trim((string)($_POST['phone'] ?? '')) ?: null, trim((string)($_POST['license_no'] ?? '')) ?: null]);
            Flash::set('success', "Driver '{$name}' registered.");
        }
    } elseif ($fa === 'add_vehicle') {
        $vno = strtoupper(trim((string)($_POST['vehicle_no'] ?? '')));
        if ($vno !== '') {
            try {
                $pdo->prepare("INSERT INTO delivery_vehicles (tenant_id, vehicle_no, vehicle_type, capacity_kg, is_active) VALUES (?, ?, ?, ?, 1)")
                    ->execute([$tenantId, $vno, trim((string)($_POST['vehicle_type'] ?? 'Lorry')), max(100.0, (float)($_POST['capacity_kg'] ?? 1500))]);
                Flash::set('success', "Vehicle '{$vno}' registered.");
            } catch (Throwable $e) {
                Flash::set('danger', 'Vehicle number already registered.');
            }
        }
    }
    redirect('fleet.php');
}

$dSt = $pdo->prepare("
    SELECT d.*,
           (SELECT COUNT(*) FROM deliveries dl WHERE dl.driver_id = d.id AND dl.tenant_id = ?) AS total_trips,
           (SELECT COUNT(*) FROM deliveries dl WHERE dl.driver_id = d.id AND dl.tenant_id = ? AND dl.status = 'delivered') AS delivered_trips,
           (SELECT COUNT(*) FROM deliveries dl WHERE dl.driver_id = d.id AND dl.tenant_id = ? AND dl.status = 'failed') AS failed_trips
    FROM delivery_drivers d
    WHERE d.tenant_id = ?
    ORDER BY d.name ASC
");
$dSt->execute([$tenantId, $tenantId, $tenantId, $tenantId]);
$drivers = $dSt->fetchAll();

$vSt = $pdo->prepare("SELECT * FROM delivery_vehicles WHERE tenant_id = ? ORDER BY vehicle_no ASC");
$vSt->execute([$tenantId]);
$vehicles = $vSt->fetchAll();

$pageTitle = page_title('Delivery Fleet & Driver Performance');
include __DIR__ . '/../../includes/header.php';
include __DIR__ . '/../../includes/navbar.php';
?>

<div class="page-head">
    <div>
        <h1 class="page-head__title">Drivers, Fleet &amp; Performance</h1>
        <p class="page-head__sub">Register store drivers &amp; lorries with load capacities and track on-time delivery completion</p>
    </div>
    <div class="page-head__actions">
        <a href="index.php" class="btn btn-outline-secondary btn-sm">← Delivery Dispatch Board</a>
    </div>
</div>

<div style="display:grid;grid-template-columns:1fr 1fr;gap:18px;align-items:start;margin-block-end:20px;">
    <section class="card">
        <div class="card-header"><h2 class="card-header__title">Register Driver</h2></div>
        <div class="card-body">
            <form method="post" class="form-grid">
                <?= csrf_field() ?>
                <input type="hidden" name="form_action" value="add_driver">
                <div class="span-2"><label class="form-label" for="drName">Driver Full Name *</label><input id="drName" type="text" name="name" class="form-control" required></div>
                <div><label class="form-label" for="drPhone">Phone</label><input id="drPhone" type="tel" name="phone" class="form-control mono"></div>
                <div><label class="form-label" for="drLic">Driving License #</label><input id="drLic" type="text" name="license_no" class="form-control mono"></div>
                <div class="span-2"><button type="submit" class="btn btn-primary btn-sm">Register Driver</button></div>
            </form>
        </div>
    </section>

    <section class="card">
        <div class="card-header"><h2 class="card-header__title">Register Vehicle</h2></div>
        <div class="card-body">
            <form method="post" class="form-grid">
                <?= csrf_field() ?>
                <input type="hidden" name="form_action" value="add_vehicle">
                <div><label class="form-label" for="vhNo">Plate / Reg # *</label><input id="vhNo" type="text" name="vehicle_no" class="form-control mono" required placeholder="WP-LD-4021"></div>
                <div><label class="form-label" for="vhType">Vehicle Type</label><input id="vhType" type="text" name="vehicle_type" class="form-control" value="Lorry" placeholder="Lorry, Tipper, Van"></div>
                <div class="span-2"><label class="form-label" for="vhCap">Payload Capacity (kg)</label><input id="vhCap" type="number" name="capacity_kg" class="form-control mono" min="100" step="50" value="3000"></div>
                <div class="span-2"><button type="submit" class="btn btn-dark btn-sm">Register Vehicle</button></div>
            </form>
        </div>
    </section>
</div>

<div style="display:grid;grid-template-columns:1.2fr 1fr;gap:18px;align-items:start;">
    <section class="card">
        <div class="card-header"><h2 class="card-header__title">Driver Performance Report</h2><span class="toolbar-meta"><?= count($drivers) ?> drivers</span></div>
        <div class="table-responsive">
            <table class="table">
                <thead><tr><th>Driver</th><th style="text-align:center;">Trips</th><th style="text-align:center;">Delivered</th><th style="text-align:center;">Success %</th></tr></thead>
                <tbody>
                    <?php if (empty($drivers)): ?>
                    <tr><td colspan="4" style="text-align:center;color:var(--muted);padding:20px;">No drivers registered yet.</td></tr>
                    <?php else: foreach ($drivers as $d):
                        $rate = (int)$d['total_trips'] > 0 ? round(((int)$d['delivered_trips'] / (int)$d['total_trips']) * 100, 1) : 100.0;
                    ?>
                    <tr>
                        <td><div class="cell-primary"><?= e($d['name']) ?></div><div class="cell-sub mono"><?= e($d['phone'] ?: '—') ?><?= $d['license_no'] ? ' · Lic: ' . e($d['license_no']) : '' ?></div></td>
                        <td style="text-align:center;" class="mono"><?= (int)$d['total_trips'] ?></td>
                        <td style="text-align:center;color:var(--success);font-weight:700;" class="mono"><?= (int)$d['delivered_trips'] ?></td>
                        <td style="text-align:center;" class="mono"><?= number_format($rate, 1) ?>%</td>
                    </tr>
                    <?php endforeach; endif; ?>
                </tbody>
            </table>
        </div>
    </section>

    <section class="card">
        <div class="card-header"><h2 class="card-header__title">Registered Fleet</h2><span class="toolbar-meta"><?= count($vehicles) ?> vehicles</span></div>
        <div class="table-responsive">
            <table class="table">
                <thead><tr><th>Vehicle #</th><th>Type</th><th style="text-align:end;">Capacity</th></tr></thead>
                <tbody>
                    <?php if (empty($vehicles)): ?>
                    <tr><td colspan="3" style="text-align:center;color:var(--muted);padding:20px;">No vehicles registered yet.</td></tr>
                    <?php else: foreach ($vehicles as $v): ?>
                    <tr>
                        <td class="mono cell-primary"><?= e($v['vehicle_no']) ?></td>
                        <td><?= e($v['vehicle_type']) ?></td>
                        <td class="cell-num mono"><?= number_format((float)$v['capacity_kg'], 0) ?> kg</td>
                    </tr>
                    <?php endforeach; endif; ?>
                </tbody>
            </table>
        </div>
    </section>
</div>

<?php include __DIR__ . '/../../includes/footer.php'; ?>
