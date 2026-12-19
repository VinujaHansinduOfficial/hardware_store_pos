<?php
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/helpers.php';

use App\Core\Auth;
use App\Core\Flash;
use App\Core\TenantScope;

Auth::requirePermission($pdo, 'contractors.manage');
$tenantId = TenantScope::id($pdo);

if (is_post()) {
    $action = $_POST['form_action'] ?? '';
    if ($action === 'add_contractor') {
        $name    = trim($_POST['name'] ?? '');
        $company = trim($_POST['company_name'] ?? '');
        $phone   = trim($_POST['phone'] ?? '');
        $address = trim($_POST['address'] ?? '');
        $limit   = max(0.0, (float)($_POST['credit_limit'] ?? 0));
        $disc    = max(0.0, min(50.0, (float)($_POST['contractor_discount_pct'] ?? 0)));
        $days    = max(0, (int)($_POST['credit_days'] ?? 30));

        if ($name === '' || $phone === '') {
            Flash::set('danger', 'Contractor name and phone are required.');
        } else {
            $pdo->prepare("
                INSERT INTO customers (tenant_id, name, customer_type, company_name, phone, address, outstanding_balance, credit_limit, credit_days, contractor_discount_pct, is_active)
                VALUES (?, ?, 'contractor', ?, ?, ?, 0, ?, ?, ?, 1)
            ")->execute([$tenantId, $name, $company ?: null, $phone, $address ?: null, $limit, $days, $disc]);
            Flash::set('success', "Contractor account '{$name}' created.");
        }
        redirect('index.php');
    }

    if ($action === 'add_project') {
        $cid    = (int)($_POST['customer_id'] ?? 0);
        $pname  = trim($_POST['project_name'] ?? '');
        $site   = trim($_POST['site_address'] ?? '');
        $budget = max(0.0, (float)($_POST['budget_estimate'] ?? 0));

        if ($cid <= 0 || $pname === '') {
            Flash::set('danger', 'Select a contractor and enter a project / site name.');
        } elseif (!TenantScope::find($pdo, 'customers', $cid, $tenantId)) {
            Flash::set('danger', 'Selected contractor not found.');
        } else {
            $pdo->prepare("
                INSERT INTO contractor_projects (customer_id, project_name, site_address, budget_estimate, status)
                VALUES (?, ?, ?, ?, 'active')
            ")->execute([$cid, $pname, $site ?: null, $budget]);
            Flash::set('success', "Job site '{$pname}' added.");
        }
        redirect('index.php');
    }
}

$cStmt = $pdo->prepare("
    SELECT c.*,
           (SELECT COUNT(*) FROM contractor_projects cp WHERE cp.customer_id = c.id AND cp.status = 'active') AS active_projects,
           (SELECT COALESCE(SUM(s.net_amount), 0) FROM sales s WHERE s.customer_id = c.id AND s.tenant_id = ? AND s.status NOT IN ('voided','refunded')) AS lifetime_spend
    FROM customers c
    WHERE c.tenant_id = ? AND c.customer_type = 'contractor'
    ORDER BY c.id DESC
");
$cStmt->execute([$tenantId, $tenantId]);
$contractors = $cStmt->fetchAll();

$pStmt = $pdo->prepare("
    SELECT cp.*, c.name AS contractor_name, c.company_name,
           (SELECT COALESCE(SUM(s.net_amount), 0) FROM sales s WHERE s.project_id = cp.id AND s.tenant_id = ? AND s.status NOT IN ('voided','refunded')) AS billed_total
    FROM contractor_projects cp
    JOIN customers c ON c.id = cp.customer_id
    WHERE c.tenant_id = ?
    ORDER BY cp.status ASC, cp.id DESC
    LIMIT 100
");
$pStmt->execute([$tenantId, $tenantId]);
$projects = $pStmt->fetchAll();

$pageTitle = page_title('Contractor Accounts');
include __DIR__ . '/../../includes/header.php';
include __DIR__ . '/../../includes/navbar.php';
?>

<div class="page-head">
    <div>
        <h1 class="page-head__title">Contractor Accounts &amp; Job Sites</h1>
        <p class="page-head__sub">Manage builder/electrician/plumber trade discounts, credit limits, and project material billing</p>
    </div>
    <div class="page-head__actions">
        <a href="<?= BASE_URL ?>/modules/customers/outstanding.php" class="btn btn-outline-secondary btn-sm">Credit &amp; Aging</a>
        <a href="<?= BASE_URL ?>/modules/sales/pos.php" class="btn btn-primary btn-sm">Open POS</a>
    </div>
</div>

<div style="display:grid;grid-template-columns:360px minmax(0,1fr);gap:18px;align-items:start;margin-block-end:20px;">
    <!-- Register Contractor -->
    <section class="card">
        <div class="card-header"><h2 class="card-header__title">Register Contractor</h2></div>
        <div class="card-body">
            <form method="post">
                <input type="hidden" name="form_action" value="add_contractor">
                <div class="mb-3">
                    <label class="form-label" for="ctName">Contact Person *</label>
                    <input id="ctName" type="text" name="name" class="form-control" required placeholder="e.g. Eng. Kamal Perera">
                </div>
                <div class="mb-3">
                    <label class="form-label" for="ctComp">Company / Trade Name</label>
                    <input id="ctComp" type="text" name="company_name" class="form-control" placeholder="e.g. Apex Civil Builders">
                </div>
                <div class="mb-3">
                    <label class="form-label" for="ctPhone">Phone *</label>
                    <input id="ctPhone" type="tel" name="phone" class="form-control mono" required>
                </div>
                <div style="display:grid;grid-template-columns:1fr 1fr;gap:10px;" class="mb-3">
                    <div>
                        <label class="form-label" for="ctDisc">Trade Disc. (%)</label>
                        <input id="ctDisc" type="number" name="contractor_discount_pct" class="form-control mono" min="0" max="50" step="0.5" value="5">
                    </div>
                    <div>
                        <label class="form-label" for="ctDays">Terms (Days)</label>
                        <input id="ctDays" type="number" name="credit_days" class="form-control mono" min="0" value="30">
                    </div>
                </div>
                <div class="mb-3">
                    <label class="form-label" for="ctLimit">Credit Limit (<?= CURRENCY ?>)</label>
                    <input id="ctLimit" type="number" name="credit_limit" class="form-control mono" min="0" step="0.01" value="250000.00">
                </div>
                <div class="mb-3">
                    <label class="form-label" for="ctAddr">Office / Billing Address</label>
                    <input id="ctAddr" type="text" name="address" class="form-control">
                </div>
                <button type="submit" class="btn btn-primary" style="width:100%;">Create Contractor Account</button>
            </form>
        </div>
    </section>

    <!-- Contractors Table -->
    <section class="card">
        <div class="card-header">
            <h2 class="card-header__title">Trade Contractors</h2>
            <span class="toolbar-meta"><?= count($contractors) ?> accounts</span>
        </div>
        <?php if (empty($contractors)): ?>
        <div class="empty-state">
            <div class="empty-state__title">No contractor accounts yet</div>
            <div class="empty-state__desc">Contractors automatically get wholesale pricing &amp; project tracking in POS.</div>
        </div>
        <?php else: ?>
        <div class="table-responsive">
            <table class="table table-stack">
                <thead>
                    <tr><th>Contractor</th><th>Trade Disc.</th><th style="text-align:end;">Outstanding / Limit</th><th style="text-align:end;">Lifetime Spend</th><th>Actions</th></tr>
                </thead>
                <tbody>
                    <?php foreach ($contractors as $c): ?>
                    <tr>
                        <td data-label="Contractor">
                            <div class="cell-primary"><?= e($c['name']) ?></div>
                            <div class="cell-sub"><?= e($c['company_name'] ?: $c['phone']) ?> &middot; <?= (int)$c['active_projects'] ?> site(s)</div>
                        </td>
                        <td data-label="Trade Disc."><span class="status-badge status-badge--info"><?= format_qty($c['contractor_discount_pct']) ?>% + Wholesale</span></td>
                        <td data-label="Credit" class="cell-num">
                            <div class="<?= $c['outstanding_balance'] > 0 ? 'balance-high' : 'balance-low' ?>"><?= format_money($c['outstanding_balance']) ?></div>
                            <div class="cell-sub">Limit: <?= format_money($c['credit_limit']) ?></div>
                        </td>
                        <td data-label="Spend" class="cell-num cell-primary"><?= format_money($c['lifetime_spend']) ?></td>
                        <td data-label="Actions">
                            <div class="module-actions">
                                <a href="<?= BASE_URL ?>/modules/sales/pos.php?customer_id=<?= (int)$c['id'] ?>" class="btn btn-sm btn-primary">Bill in POS</a>
                                <a href="<?= BASE_URL ?>/modules/customers/history.php?id=<?= (int)$c['id'] ?>" class="btn btn-sm btn-outline-secondary">Ledger</a>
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

<!-- Job Sites / Projects -->
<section class="card">
    <div class="card-header"><h2 class="card-header__title">Active Construction Projects &amp; Job Sites</h2></div>
    <div class="card-body" style="border-block-end:1px solid var(--border);">
        <form method="post" style="display:grid;grid-template-columns:1.2fr 1.2fr 1.2fr 1fr auto;gap:10px;align-items:end;">
            <input type="hidden" name="form_action" value="add_project">
            <div>
                <label class="form-label" for="prCust">Contractor *</label>
                <select id="prCust" name="customer_id" class="form-select" required>
                    <option value="">— Select Contractor —</option>
                    <?php foreach ($contractors as $c): ?>
                    <option value="<?= (int)$c['id'] ?>"><?= e($c['name']) ?><?= $c['company_name'] ? ' (' . e($c['company_name']) . ')' : '' ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div>
                <label class="form-label" for="prName">Project / Job Site Name *</label>
                <input id="prName" type="text" name="project_name" class="form-control" required placeholder="e.g. Galle Rd Villa Phase 2">
            </div>
            <div>
                <label class="form-label" for="prSite">Site Address</label>
                <input id="prSite" type="text" name="site_address" class="form-control" placeholder="Site location">
            </div>
            <div>
                <label class="form-label" for="prBud">Budget Est.</label>
                <input id="prBud" type="number" name="budget_estimate" class="form-control mono" min="0" step="0.01" value="0">
            </div>
            <button type="submit" class="btn btn-dark">+ Add Site</button>
        </form>
    </div>

    <?php if (!empty($projects)): ?>
    <div class="table-responsive">
        <table class="table table-stack">
            <thead><tr><th>Project / Site</th><th>Contractor</th><th style="text-align:end;">Billed to Date</th><th style="text-align:end;">Budget</th><th>Actions</th></tr></thead>
            <tbody>
                <?php foreach ($projects as $pr): ?>
                <tr>
                    <td data-label="Project">
                        <div class="cell-primary"><?= e($pr['project_name']) ?></div>
                        <?php if ($pr['site_address']): ?><div class="cell-sub"><?= e($pr['site_address']) ?></div><?php endif; ?>
                    </td>
                    <td data-label="Contractor"><?= e($pr['contractor_name']) ?></td>
                    <td data-label="Billed" class="cell-num cell-primary"><?= format_money($pr['billed_total']) ?></td>
                    <td data-label="Budget" class="cell-num" style="color:var(--muted);"><?= format_money($pr['budget_estimate']) ?></td>
                    <td data-label="Actions">
                        <div class="module-actions">
                            <a href="project.php?id=<?= (int)$pr['id'] ?>" class="btn btn-sm btn-outline-secondary">Site Hub</a>
                            <a href="<?= BASE_URL ?>/modules/sales/pos.php?customer_id=<?= (int)$pr['customer_id'] ?>&project_id=<?= (int)$pr['id'] ?>" class="btn btn-sm btn-primary">Bill to Site →</a>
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
