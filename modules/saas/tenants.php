<?php
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/helpers.php';

use App\Core\Auth;
use App\Core\ErrorHandler;
use App\Core\Flash;
use App\Core\Tenant;
use App\Services\AuditService;

Auth::requirePermission($pdo, 'saas.manage');

if (is_post() && ($_POST['action'] ?? '') === 'switch') {
    $tid = (int)($_POST['id'] ?? 0);
    $st = $pdo->prepare("SELECT id, business_name FROM tenants WHERE id = ?");
    $st->execute([$tid]);
    $t = $st->fetch();
    if ($t) {
        Tenant::setActive((int)$t['id']);
        AuditService::log($pdo, 'tenant.switch', 'tenant', (int)$t['id']);
        Flash::set('success', "Switched active tenant context to {$t['business_name']}.");
    }
    redirect('tenants.php');
}

if (is_post() && ($_POST['action'] ?? '') === 'toggle') {
    $tid = (int)($_POST['id'] ?? 0);
    if ($tid !== 1) {
        $pdo->prepare("UPDATE tenants SET status = IF(status = 'suspended', 'active', 'suspended') WHERE id = ?")->execute([$tid]);
        AuditService::log($pdo, 'tenant.toggle_status', 'tenant', $tid);
        Flash::set('info', 'Tenant status updated.');
    }
    redirect('tenants.php');
}

if (is_post()) {
    try {
        $tid = Tenant::provision(
            $pdo,
            trim($_POST['business_name'] ?? ''),
            trim($_POST['slug'] ?? ''),
            trim($_POST['owner_email'] ?? ''),
            trim($_POST['phone'] ?? ''),
            (int)($_POST['plan_id'] ?? 1),
            trim($_POST['admin_username'] ?? ''),
            (string)($_POST['admin_password'] ?? '')
        );
        AuditService::log($pdo, 'tenant.provision', 'tenant', $tid);
        Flash::set('success', "New hardware store tenant #{$tid} provisioned with default branch, warehouse, admin login & 14-day trial!");
    } catch (RuntimeException $e) {
        Flash::set('danger', $e->getMessage());
    } catch (Throwable $e) {
        ErrorHandler::log('TENANT_PROVISION_ERR', $e->getMessage());
        Flash::set('danger', 'Could not provision tenant. The slug or admin username may already exist.');
    }
    redirect('tenants.php');
}

$activeTenantId = Tenant::activeId($pdo);
$plans = $pdo->query("SELECT id, name, monthly_price FROM subscription_plans WHERE is_active = 1 ORDER BY monthly_price ASC")->fetchAll();
$tenants = $pdo->query("
    SELECT t.*,
           (SELECT sp.name FROM tenant_subscriptions ts JOIN subscription_plans sp ON sp.id = ts.plan_id WHERE ts.tenant_id = t.id ORDER BY ts.id DESC LIMIT 1) AS plan_name,
           (SELECT COUNT(*) FROM branches b WHERE b.tenant_id = t.id) AS branch_count,
           (SELECT COUNT(*) FROM users u WHERE u.tenant_id = t.id) AS user_count,
           (SELECT COUNT(*) FROM products p WHERE p.tenant_id = t.id) AS prod_count
    FROM tenants t
    ORDER BY t.id ASC
")->fetchAll();

$pageTitle = page_title('Multi-Tenant Administration');
include __DIR__ . '/../../includes/header.php';
include __DIR__ . '/../../includes/navbar.php';
?>

<div class="page-head">
    <div>
        <h1 class="page-head__title">Multi-Tenant Architecture</h1>
        <p class="page-head__sub">Provision and manage isolated hardware store accounts on a shared SaaS instance</p>
    </div>
</div>

<?php include __DIR__ . '/_nav.php'; ?>

<div style="display:grid;grid-template-columns:360px minmax(0,1fr);gap:18px;align-items:start;">
    <section class="card">
        <div class="card-header"><h2 class="card-header__title">Provision New Store Tenant</h2></div>
        <div class="card-body">
            <form method="post">
                <?= csrf_field() ?>
                <div class="mb-3">
                    <label class="form-label" for="tnName">Store / Business Name *</label>
                    <input id="tnName" type="text" name="business_name" class="form-control" required placeholder="e.g. Lanka Steel & Hardware">
                </div>
                <div class="mb-3">
                    <label class="form-label" for="tnSlug">Tenant Slug (Subdomain) *</label>
                    <input id="tnSlug" type="text" name="slug" class="form-control mono" required placeholder="e.g. lanka-steel">
                </div>
                <div class="mb-3">
                    <label class="form-label" for="tnEmail">Owner Email</label>
                    <input id="tnEmail" type="email" name="owner_email" class="form-control" placeholder="owner@store.lk">
                </div>
                <div class="mb-3">
                    <label class="form-label" for="tnPhone">Phone</label>
                    <input id="tnPhone" type="tel" name="phone" class="form-control mono">
                </div>
                <div class="mb-3">
                    <label class="form-label" for="tnPlan">Initial Plan *</label>
                    <select id="tnPlan" name="plan_id" class="form-select" required>
                        <?php foreach ($plans as $pl): ?>
                        <option value="<?= (int)$pl['id'] ?>"><?= e($pl['name']) ?> (<?= format_money($pl['monthly_price']) ?>/mo)</option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div style="display:grid;grid-template-columns:1fr 1fr;gap:10px;" class="mb-3">
                    <div>
                        <label class="form-label" for="tnUser">Admin Username *</label>
                        <input id="tnUser" type="text" name="admin_username" class="form-control mono" required>
                    </div>
                    <div>
                        <label class="form-label" for="tnPass">Password *</label>
                        <input id="tnPass" type="password" name="admin_password" class="form-control" minlength="6" required>
                    </div>
                </div>
                <button type="submit" class="btn btn-primary" style="width:100%;">Provision Store Tenant</button>
            </form>
        </div>
    </section>

    <section class="card">
        <div class="card-header">
            <h2 class="card-header__title">Registered Store Tenants</h2>
            <span class="toolbar-meta"><?= count($tenants) ?> tenant<?= count($tenants) === 1 ? '' : 's' ?></span>
        </div>
        <div class="table-responsive" tabindex="0" role="region" aria-label="Tenants table">
            <table class="table table-stack">
                <thead>
                    <tr><th>Business &amp; Slug</th><th>Plan</th><th>Usage</th><th>Status</th><th>Actions</th></tr>
                </thead>
                <tbody>
                    <?php foreach ($tenants as $t):
                        $isCur = ((int)$t['id'] === $activeTenantId);
                        $stCls = $t['status'] === 'active' ? 'status-badge--success' : ($t['status'] === 'trial' ? 'status-badge--info' : 'status-badge--danger');
                    ?>
                    <tr>
                        <td data-label="Business">
                            <div class="cell-primary">
                                <?= e($t['business_name']) ?>
                                <?php if ($isCur): ?><span class="status-badge status-badge--info" style="margin-inline-start:6px;">Active Context</span><?php endif; ?>
                            </div>
                            <div class="cell-sub mono"><?= e($t['slug']) ?><?= $t['owner_email'] ? ' · ' . e($t['owner_email']) : '' ?></div>
                        </td>
                        <td data-label="Plan"><span class="sku-chip"><?= e($t['plan_name'] ?: 'None') ?></span></td>
                        <td data-label="Usage" class="mono" style="font-size:0.78rem;">
                            <?= (int)$t['branch_count'] ?> br · <?= (int)$t['user_count'] ?> usr · <?= (int)$t['prod_count'] ?> sku
                        </td>
                        <td data-label="Status"><span class="status-badge <?= $stCls ?>"><?= ucfirst(e($t['status'])) ?></span></td>
                        <td data-label="Actions">
                            <div class="module-actions">
                                <?php if (!$isCur): ?>
                                <?= post_action_btn('tenants.php', ['action' => 'switch', 'id' => (int)$t['id']], 'Switch', 'btn btn-sm btn-primary') ?>
                                <?php endif; ?>
                                <?php if ((int)$t['id'] !== 1): ?>
                                <?= post_action_btn('tenants.php', ['action' => 'toggle', 'id' => (int)$t['id']], $t['status'] === 'suspended' ? 'Activate' : 'Suspend', 'btn btn-sm btn-secondary') ?>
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
