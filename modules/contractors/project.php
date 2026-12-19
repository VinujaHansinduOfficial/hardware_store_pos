<?php
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/helpers.php';

use App\Core\Auth;
use App\Core\Flash;
use App\Core\TenantScope;

Auth::requirePermission($pdo, 'contractors.manage');
$tenantId = TenantScope::id($pdo);
$projectId = (int)($_GET['id'] ?? $_POST['project_id'] ?? 0);

$pStmt = $pdo->prepare("
    SELECT cp.*, c.name AS contractor_name, c.company_name, c.phone AS contractor_phone,
           c.outstanding_balance AS contractor_balance, c.credit_limit AS contractor_limit,
           c.contractor_discount_pct
    FROM contractor_projects cp
    JOIN customers c ON c.id = cp.customer_id
    WHERE cp.id = ? AND c.tenant_id = ?
    LIMIT 1
");
$pStmt->execute([$projectId, $tenantId]);
$project = $pStmt->fetch();
if (!$project) {
    http_response_code(404);
    exit('Construction project not found.');
}

// Update project status (active / completed) via POST + CSRF
if (is_post() && ($_POST['form_action'] ?? '') === 'set_status') {
    $newSt = in_array($_POST['status'] ?? '', ['active', 'completed'], true) ? $_POST['status'] : 'active';
    $pdo->prepare("UPDATE contractor_projects SET status = ? WHERE id = ?")->execute([$newSt, $projectId]);
    Flash::set('success', 'Project status updated to ' . ucfirst($newSt) . '.');
    redirect('project.php?id=' . $projectId);
}

// Project Invoices
$invStmt = $pdo->prepare("
    SELECT s.id, s.sale_date, s.payment_method, s.net_amount, s.paid_amount, s.balance_due, s.status,
           (SELECT COUNT(*) FROM sale_items si WHERE si.sale_id = s.id) AS line_count
    FROM sales s
    WHERE s.tenant_id = ? AND s.project_id = ?
    ORDER BY s.sale_date DESC, s.id DESC
");
$invStmt->execute([$tenantId, $projectId]);
$invoices = $invStmt->fetchAll();

// Top Materials Supplied to this Project
$matStmt = $pdo->prepare("
    SELECT p.name AS product_name, p.sku,
           SUM(si.qty) AS total_qty,
           MAX(si.unit_label) AS unit_label,
           SUM(si.line_total) AS total_spent
    FROM sale_items si
    JOIN sales s ON s.id = si.sale_id
    JOIN products p ON p.id = si.product_id
    WHERE s.tenant_id = ? AND s.project_id = ? AND s.status NOT IN ('voided', 'refunded')
    GROUP BY p.id, p.name, p.sku
    ORDER BY total_spent DESC
    LIMIT 25
");
$matStmt->execute([$tenantId, $projectId]);
$materials = $matStmt->fetchAll();

// Linked Deliveries for this Project's Sales
$delStmt = $pdo->prepare("
    SELECT d.*
    FROM deliveries d
    JOIN sales s ON s.id = d.sale_id
    WHERE d.tenant_id = ? AND s.project_id = ?
    ORDER BY d.scheduled_date DESC, d.id DESC
");
$delStmt->execute([$tenantId, $projectId]);
$deliveries = $delStmt->fetchAll();

// Contractor Quotations
$qStmt = $pdo->prepare("
    SELECT id, quote_number, quote_date, valid_until, total_amount, status
    FROM quotations
    WHERE tenant_id = ? AND customer_id = ?
    ORDER BY id DESC
    LIMIT 10
");
$qStmt->execute([$tenantId, (int)$project['customer_id']]);
$quotes = $qStmt->fetchAll();

$activeInvoices = array_filter($invoices, fn($i) => !in_array($i['status'], ['voided', 'refunded'], true));
$billedTotal = array_sum(array_column($activeInvoices, 'net_amount'));
$paidTotal   = array_sum(array_column($activeInvoices, 'paid_amount'));
$creditTotal = array_sum(array_column($activeInvoices, 'balance_due'));
$budget      = (float)$project['budget_estimate'];
$budgetPct   = $budget > 0 ? min(100, round(($billedTotal / $budget) * 100, 1)) : 0;

$pageTitle = page_title('Project: ' . $project['project_name']);
include __DIR__ . '/../../includes/header.php';
include __DIR__ . '/../../includes/navbar.php';
?>

<div class="page-head">
    <div>
        <h1 class="page-head__title">
            <?= e($project['project_name']) ?>
            <span class="status-badge <?= $project['status'] === 'active' ? 'status-badge--success' : 'status-badge--muted' ?>" style="vertical-align:middle;margin-inline-start:6px;"><?= ucfirst(e($project['status'])) ?></span>
        </h1>
        <p class="page-head__sub">
            <?= e($project['contractor_name']) ?><?= $project['company_name'] ? ' · ' . e($project['company_name']) : '' ?>
            <?= $project['site_address'] ? ' · Site: ' . e($project['site_address']) : '' ?>
        </p>
    </div>
    <div class="page-head__actions">
        <a href="index.php" class="btn btn-outline-secondary btn-sm">← All Contractors</a>
        <a href="<?= BASE_URL ?>/modules/quotations/create.php" class="btn btn-outline-secondary btn-sm">New Quotation</a>
        <a href="<?= BASE_URL ?>/modules/customers/payments.php?customer_id=<?= (int)$project['customer_id'] ?>" class="btn btn-outline-secondary btn-sm">Collect Payment</a>
        <?= post_action_btn('project.php?id=' . $projectId, [
            'form_action' => 'set_status',
            'project_id'  => $projectId,
            'status'      => $project['status'] === 'active' ? 'completed' : 'active',
        ], $project['status'] === 'active' ? 'Mark Completed' : 'Reopen Project', 'btn btn-secondary btn-sm') ?>
        <a href="<?= BASE_URL ?>/modules/sales/pos.php?customer_id=<?= (int)$project['customer_id'] ?>&project_id=<?= $projectId ?>" class="btn btn-primary btn-sm">Bill Materials in POS →</a>
    </div>
</div>

<section class="kpi-grid">
    <div class="kpi-card kpi-card--primary">
        <div>
            <div class="kpi-card__label">Billed to Site</div>
            <div class="kpi-card__value" style="color:var(--primary);"><?= format_money($billedTotal) ?></div>
            <div class="kpi-card__meta"><?= count($activeInvoices) ?> invoice<?= count($activeInvoices) === 1 ? '' : 's' ?></div>
        </div>
    </div>
    <div class="kpi-card kpi-card--info">
        <div>
            <div class="kpi-card__label">Project Budget</div>
            <div class="kpi-card__value"><?= $budget > 0 ? format_money($budget) : 'Open' ?></div>
            <div class="kpi-card__meta"><?= $budget > 0 ? "{$budgetPct}% utilized · Rem: " . format_money(max(0, $budget - $billedTotal)) : 'No cap configured' ?></div>
        </div>
    </div>
    <div class="kpi-card kpi-card--success">
        <div>
            <div class="kpi-card__label">Paid vs Credit on Site</div>
            <div class="kpi-card__value" style="color:var(--success);"><?= format_money($paidTotal) ?></div>
            <div class="kpi-card__meta">Credit charged: <?= format_money($creditTotal) ?></div>
        </div>
    </div>
    <div class="kpi-card kpi-card--warning">
        <div>
            <div class="kpi-card__label">Site Deliveries</div>
            <div class="kpi-card__value"><?= count($deliveries) ?></div>
            <div class="kpi-card__meta">Trade disc: <?= format_qty($project['contractor_discount_pct']) ?>%</div>
        </div>
    </div>
</section>

<div style="display:grid;grid-template-columns:1.25fr 1fr;gap:18px;align-items:start;margin-block-end:20px;">
    <!-- Project Invoices -->
    <section class="card">
        <div class="card-header">
            <h2 class="card-header__title">Site Invoices &amp; Bulk Orders</h2>
            <span class="toolbar-meta"><?= count($invoices) ?> bills</span>
        </div>
        <?php if (empty($invoices)): ?>
        <div class="empty-state">
            <div class="empty-state__title">No invoices billed to this site yet</div>
            <div class="empty-state__desc">Click "Bill Materials in POS" to start tracking supplies for this project.</div>
        </div>
        <?php else: ?>
        <div class="table-responsive">
            <table class="table table-stack">
                <thead><tr><th>Invoice</th><th>Payment</th><th style="text-align:end;">Total</th><th style="text-align:end;">Balance</th><th>Actions</th></tr></thead>
                <tbody>
                    <?php foreach ($invoices as $inv): ?>
                    <tr>
                        <td data-label="Invoice">
                            <div class="mono cell-primary">#<?= str_pad((string)$inv['id'], 5, '0', STR_PAD_LEFT) ?></div>
                            <div class="cell-sub"><?= date('d M Y, H:i', strtotime($inv['sale_date'])) ?> &middot; <?= (int)$inv['line_count'] ?> lines</div>
                        </td>
                        <td data-label="Payment"><span class="sku-chip"><?= e($inv['payment_method']) ?></span></td>
                        <td data-label="Total" class="cell-num cell-primary"><?= format_money($inv['net_amount']) ?></td>
                        <td data-label="Balance" class="cell-num" style="color:<?= (float)$inv['balance_due'] > 0 ? 'var(--danger)' : 'var(--success)' ?>;"><?= format_money($inv['balance_due']) ?></td>
                        <td data-label="Actions">
                            <div class="module-actions">
                                <a href="<?= BASE_URL ?>/modules/sales/receipt.php?sale_id=<?= (int)$inv['id'] ?>" class="btn btn-sm btn-outline-secondary">Receipt</a>
                                <a href="<?= BASE_URL ?>/modules/deliveries/index.php?sale_id=<?= (int)$inv['id'] ?>" class="btn btn-sm btn-secondary">Deliver</a>
                            </div>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php endif; ?>
    </section>

    <!-- Materials Breakdown -->
    <section class="card">
        <div class="card-header">
            <h2 class="card-header__title">Materials Supplied to Site</h2>
            <span class="toolbar-meta"><?= count($materials) ?> SKUs</span>
        </div>
        <?php if (empty($materials)): ?>
        <div class="empty-state">
            <div class="empty-state__title">No materials recorded yet</div>
            <div class="empty-state__desc">Aggregated quantities of cement, steel, pipes, and fittings will appear here.</div>
        </div>
        <?php else: ?>
        <div class="table-responsive">
            <table class="table">
                <thead><tr><th>Material</th><th style="text-align:end;">Qty</th><th style="text-align:end;">Total</th></tr></thead>
                <tbody>
                    <?php foreach ($materials as $m): ?>
                    <tr>
                        <td>
                            <div class="cell-primary"><?= e($m['product_name']) ?></div>
                            <?php if ($m['sku']): ?><div class="cell-sub mono"><?= e($m['sku']) ?></div><?php endif; ?>
                        </td>
                        <td class="cell-num mono"><?= format_qty($m['total_qty']) ?> <?= e($m['unit_label'] ?: 'pcs') ?></td>
                        <td class="cell-num cell-primary"><?= format_money($m['total_spent']) ?></td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php endif; ?>
    </section>
</div>

<div style="display:grid;grid-template-columns:1fr 1fr;gap:18px;align-items:start;">
    <!-- Linked Deliveries -->
    <section class="card">
        <div class="card-header">
            <h2 class="card-header__title">Site Deliveries &amp; Challans</h2>
            <a href="<?= BASE_URL ?>/modules/deliveries/index.php" class="btn btn-sm btn-outline-secondary">Dispatch Board</a>
        </div>
        <?php if (empty($deliveries)): ?>
        <div class="empty-state" style="padding:26px 14px;">
            <div class="empty-state__title">No deliveries dispatched yet</div>
            <div class="empty-state__desc">Use the "Deliver" action on any site invoice to schedule lorry drops.</div>
        </div>
        <?php else: ?>
        <div class="table-responsive">
            <table class="table">
                <thead><tr><th>Delivery #</th><th>Date</th><th>Status</th><th></th></tr></thead>
                <tbody>
                    <?php foreach ($deliveries as $dl): ?>
                    <tr>
                        <td class="mono cell-primary"><?= e($dl['delivery_number']) ?></td>
                        <td class="mono" style="color:var(--muted);"><?= date('d M Y', strtotime($dl['scheduled_date'])) ?></td>
                        <td><span class="sku-chip"><?= strtoupper(e($dl['status'])) ?></span></td>
                        <td style="text-align:end;"><a href="<?= BASE_URL ?>/modules/deliveries/note.php?id=<?= (int)$dl['id'] ?>" class="btn btn-sm btn-outline-secondary">Note</a></td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php endif; ?>
    </section>

    <!-- Contractor Quotations -->
    <section class="card">
        <div class="card-header">
            <h2 class="card-header__title">Contractor Quotations</h2>
            <a href="<?= BASE_URL ?>/modules/quotations/index.php" class="btn btn-sm btn-outline-secondary">All Quotes</a>
        </div>
        <?php if (empty($quotes)): ?>
        <div class="empty-state" style="padding:26px 14px;">
            <div class="empty-state__title">No quotations on file</div>
            <div class="empty-state__desc">Prepare an itemized A4 estimate and convert it to a POS sale in one click.</div>
        </div>
        <?php else: ?>
        <div class="table-responsive">
            <table class="table">
                <thead><tr><th>Quote #</th><th>Valid Until</th><th style="text-align:end;">Total</th><th></th></tr></thead>
                <tbody>
                    <?php foreach ($quotes as $q): ?>
                    <tr>
                        <td class="mono cell-primary"><?= e($q['quote_number']) ?></td>
                        <td class="mono" style="color:var(--muted);"><?= date('d M Y', strtotime($q['valid_until'])) ?></td>
                        <td class="cell-num cell-primary"><?= format_money($q['total_amount']) ?></td>
                        <td style="text-align:end;"><a href="<?= BASE_URL ?>/modules/quotations/view.php?id=<?= (int)$q['id'] ?>" class="btn btn-sm btn-outline-secondary">View</a></td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php endif; ?>
    </section>
</div>

<?php include __DIR__ . '/../../includes/footer.php'; ?>
