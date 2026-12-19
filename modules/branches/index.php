<?php
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/helpers.php';

use App\Core\Auth;
use App\Core\Flash;

Auth::requirePermission($pdo, 'branches.manage');

if (isset($_GET['switch'])) {
    $bid = (int)$_GET['switch'];
    $chk = $pdo->prepare("SELECT id, name FROM branches WHERE id = ? AND is_active = 1");
    $chk->execute([$bid]);
    $br = $chk->fetch();
    if ($br) {
        Auth::setActiveBranch((int)$br['id']);
        Flash::set('success', "Switched active branch context to {$br['name']}.");
    }
    redirect($_GET['back'] ?? 'index.php');
}

if (isset($_GET['toggle'])) {
    $pdo->prepare("UPDATE branches SET is_active = IF(is_active = 1, 0, 1) WHERE id = ? AND is_default = 0")
        ->execute([(int)$_GET['toggle']]);
    Flash::set('success', 'Branch status updated.');
    redirect('index.php');
}

if (is_post()) {
    $code    = strtoupper(trim($_POST['code'] ?? ''));
    $name    = trim($_POST['name'] ?? '');
    $phone   = trim($_POST['phone'] ?? '');
    $address = trim($_POST['address'] ?? '');

    if ($code === '' || $name === '') {
        Flash::set('danger', 'Branch code and name are required.');
    } else {
        try {
            $pdo->beginTransaction();
            $pdo->prepare("INSERT INTO branches (code, name, phone, address, is_default, is_active) VALUES (?, ?, ?, ?, 0, 1)")
                ->execute([$code, $name, $phone ?: null, $address ?: null]);
            $newBid = (int)$pdo->lastInsertId();
            // Automatically provision a primary warehouse for the new branch
            $pdo->prepare("INSERT INTO warehouses (branch_id, code, name, location, is_default, is_active) VALUES (?, ?, ?, ?, 1, 1)")
                ->execute([$newBid, 'WH-' . $code, $name . ' Store', $address ?: 'Branch Floor']);
            $pdo->commit();
            Flash::set('success', "Branch '{$name}' and its default warehouse created.");
        } catch (Throwable $e) {
            $pdo->rollBack();
            Flash::set('danger', 'Could not create branch (code may already exist): ' . $e->getMessage());
        }
    }
    redirect('index.php');
}

$activeBranchId = Auth::activeBranchId($pdo);

$branches = $pdo->query("
    SELECT b.*,
           (SELECT COUNT(*) FROM warehouses w WHERE w.branch_id = b.id AND w.is_active = 1) AS wh_count,
           (SELECT COUNT(*) FROM sales s WHERE s.branch_id = b.id) AS sale_count,
           (SELECT COALESCE(SUM(s.net_amount), 0) FROM sales s WHERE s.branch_id = b.id) AS total_revenue
    FROM branches b
    ORDER BY b.is_default DESC, b.id ASC
")->fetchAll();

$pageTitle = page_title('Store Branches');
include __DIR__ . '/../../includes/header.php';
include __DIR__ . '/../../includes/navbar.php';
?>

<div class="page-head">
    <div>
        <h1 class="page-head__title">Multiple Branches</h1>
        <p class="page-head__sub">Manage retail locations, switch active POS branch, and compare branch sales</p>
    </div>
    <div class="page-head__actions">
        <a href="<?= BASE_URL ?>/modules/warehouses/index.php" class="btn btn-outline-secondary btn-sm">Warehouses</a>
        <a href="<?= BASE_URL ?>/modules/warehouses/transfers.php" class="btn btn-primary btn-sm">Stock Transfers</a>
    </div>
</div>

<div style="display:grid;grid-template-columns:340px minmax(0,1fr);gap:18px;align-items:start;">
    <section class="card">
        <div class="card-header"><h2 class="card-header__title">Add New Branch</h2></div>
        <div class="card-body">
            <form method="post">
                <div class="mb-3">
                    <label class="form-label" for="brCode">Branch Code *</label>
                    <input id="brCode" type="text" name="code" class="form-control mono" required placeholder="e.g. BR-KANDY">
                </div>
                <div class="mb-3">
                    <label class="form-label" for="brName">Branch Name *</label>
                    <input id="brName" type="text" name="name" class="form-control" required placeholder="e.g. Kandy City Branch">
                </div>
                <div class="mb-3">
                    <label class="form-label" for="brPhone">Phone</label>
                    <input id="brPhone" type="tel" name="phone" class="form-control mono" placeholder="081-XXXXXXX">
                </div>
                <div class="mb-3">
                    <label class="form-label" for="brAddr">Address</label>
                    <input id="brAddr" type="text" name="address" class="form-control" placeholder="Street address">
                </div>
                <button type="submit" class="btn btn-primary" style="width:100%;">Create Branch</button>
            </form>
        </div>
    </section>

    <section class="card">
        <div class="card-header">
            <h2 class="card-header__title">Branch Directory</h2>
            <span class="toolbar-meta"><?= count($branches) ?> branch<?= count($branches) === 1 ? '' : 'es' ?></span>
        </div>
        <div class="table-responsive" tabindex="0" role="region" aria-label="Store branches">
            <table class="table table-stack">
                <thead>
                    <tr>
                        <th>Branch</th>
                        <th>Warehouses</th>
                        <th style="text-align:end;">Sales Revenue</th>
                        <th>Status</th>
                        <th>Actions</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($branches as $b):
                        $isCurrent = ((int)$b['id'] === $activeBranchId);
                    ?>
                    <tr>
                        <td data-label="Branch">
                            <div class="cell-primary">
                                <?= e($b['name']) ?>
                                <?php if ($isCurrent): ?><span class="status-badge status-badge--info" style="margin-inline-start:6px;">Active Session</span><?php endif; ?>
                            </div>
                            <div class="cell-sub mono"><?= e($b['code']) ?><?= $b['address'] ? ' · ' . e($b['address']) : '' ?></div>
                        </td>
                        <td data-label="Warehouses"><span class="sku-chip"><?= (int)$b['wh_count'] ?> WH</span></td>
                        <td data-label="Revenue" class="cell-num">
                            <div class="cell-primary"><?= format_money($b['total_revenue']) ?></div>
                            <div class="cell-sub"><?= (int)$b['sale_count'] ?> sales</div>
                        </td>
                        <td data-label="Status"><?= active_badge($b['is_active']) ?></td>
                        <td data-label="Actions">
                            <div class="module-actions">
                                <?php if (!$isCurrent && $b['is_active']): ?>
                                <a href="?switch=<?= (int)$b['id'] ?>" class="btn btn-sm btn-primary">Switch Here</a>
                                <?php endif; ?>
                                <?php if (!$b['is_default']): ?>
                                <a href="?toggle=<?= (int)$b['id'] ?>" class="btn btn-sm btn-secondary">Toggle</a>
                                <?php endif; ?>
                            </div>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </section>
</div>

<?php include __DIR__ . '/../../includes/footer.php'; ?>
