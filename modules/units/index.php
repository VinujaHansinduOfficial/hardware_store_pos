<?php
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/helpers.php';

use App\Core\Auth;
use App\Core\Flash;

Auth::requirePermission($pdo, 'products.manage');

if (is_post() && ($_POST['action'] ?? '') === 'toggle') {
    $pdo->prepare("UPDATE units SET is_active = IF(is_active = 1, 0, 1) WHERE id = ?")
        ->execute([(int)($_POST['id'] ?? 0)]);
    Flash::set('success', 'Unit status updated.');
    redirect('index.php');
}

if (is_post()) {
    $name         = trim($_POST['name'] ?? '');
    $shortName    = trim($_POST['short_name'] ?? '');
    $allowDecimal = isset($_POST['allow_decimal']) ? 1 : 0;

    if ($name === '' || $shortName === '') {
        Flash::set('danger', 'Unit name and abbreviation are required.');
    } else {
        try {
            $pdo->prepare("INSERT INTO units (name, short_name, allow_decimal, is_active) VALUES (?, ?, ?, 1)")
                ->execute([$name, $shortName, $allowDecimal]);
            Flash::set('success', "Unit '{$name} ({$shortName})' added.");
        } catch (PDOException $e) {
            Flash::set('danger', 'Unit name already exists.');
        }
    }
    redirect('index.php');
}

$units = $pdo->query("
    SELECT u.*,
           (SELECT COUNT(*) FROM products p WHERE p.unit_id = u.id) AS prod_count,
           (SELECT COUNT(*) FROM product_units pu WHERE pu.unit_id = u.id) AS conv_count
    FROM units u
    ORDER BY u.name ASC
")->fetchAll();

$pageTitle = page_title('Measurement Units');
include __DIR__ . '/../../includes/header.php';
include __DIR__ . '/../../includes/navbar.php';
?>

<div class="page-head">
    <div>
        <h1 class="page-head__title">Measurement Units</h1>
        <p class="page-head__sub">Define base &amp; pack units (pcs, box, m, ft, kg, roll, bag, L) for hardware items</p>
    </div>
    <div class="page-head__actions">
        <a href="<?= BASE_URL ?>/modules/products/index.php" class="btn btn-outline-secondary btn-sm">← Back to Products</a>
    </div>
</div>

<div style="display:grid;grid-template-columns:340px minmax(0,1fr);gap:18px;align-items:start;">
    <!-- Add Unit Card -->
    <section class="card">
        <div class="card-header"><h2 class="card-header__title">Add New Unit</h2></div>
        <div class="card-body">
            <form method="post">
                <div class="mb-3">
                    <label class="form-label" for="uName">Unit Name *</label>
                    <input id="uName" type="text" name="name" class="form-control" required placeholder="e.g. Bundle, Gallon, Coil">
                </div>
                <div class="mb-3">
                    <label class="form-label" for="uShort">Short Symbol *</label>
                    <input id="uShort" type="text" name="short_name" class="form-control mono" required placeholder="e.g. bdl, gal, coil">
                </div>
                <div class="mb-3" style="display:flex;align-items:center;gap:8px;">
                    <input id="uDec" type="checkbox" name="allow_decimal" value="1" style="width:17px;height:17px;accent-color:var(--primary);">
                    <label for="uDec" style="font-size:0.86rem;font-weight:600;margin:0;cursor:pointer;">Allow fractional quantities (e.g. 2.5 m, 0.75 kg)</label>
                </div>
                <button type="submit" class="btn btn-primary" style="width:100%;">Add Unit</button>
            </form>
        </div>
    </section>

    <!-- Units Table -->
    <section class="card">
        <div class="card-header">
            <h2 class="card-header__title">Configured Units</h2>
            <span class="toolbar-meta"><?= count($units) ?> units</span>
        </div>
        <div class="table-responsive" tabindex="0" role="region" aria-label="Measurement units">
            <table class="table table-stack">
                <thead>
                    <tr>
                        <th>Unit Name</th>
                        <th>Symbol</th>
                        <th>Fractional</th>
                        <th style="text-align:center;">Used By</th>
                        <th>Status</th>
                        <th>Action</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($units as $u): ?>
                    <tr>
                        <td data-label="Unit" class="cell-primary"><?= e($u['name']) ?></td>
                        <td data-label="Symbol"><span class="sku-chip"><?= e($u['short_name']) ?></span></td>
                        <td data-label="Fractional"><?= $u['allow_decimal'] ? 'Yes (decimal)' : 'Whole numbers' ?></td>
                        <td data-label="Used By" style="text-align:center;" class="mono">
                            <?= (int)$u['prod_count'] + (int)$u['conv_count'] ?>
                        </td>
                        <td data-label="Status"><?= active_badge($u['is_active']) ?></td>
                        <td data-label="Action">
                            <?= post_action_btn('index.php', ['action' => 'toggle', 'id' => (int)$u['id']], 'Toggle', 'btn btn-sm btn-secondary') ?>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </section>
</div>

<?php include __DIR__ . '/../../includes/footer.php'; ?>
