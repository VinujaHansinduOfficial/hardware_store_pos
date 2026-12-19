<?php
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/helpers.php';

use App\Core\Auth;
use App\Core\TenantScope;

Auth::requirePermission($pdo, 'quotations.manage');
$tenantId = TenantScope::id($pdo);

// Auto-mark expired open quotations (tenant-scoped)
$pdo->prepare("UPDATE quotations SET status = 'expired' WHERE tenant_id = ? AND status IN ('draft','pending','sent') AND valid_until < CURDATE()")
    ->execute([$tenantId]);

$status = $_GET['status'] ?? '';
$where  = 'q.tenant_id = ?';
$params = [$tenantId];
if (in_array($status, ['draft', 'pending', 'sent', 'accepted', 'rejected', 'converted', 'expired'], true)) {
    $where .= ' AND q.status = ?';
    $params[] = $status;
}

$stmt = $pdo->prepare("
    SELECT q.*,
           (SELECT COUNT(*) FROM quotation_items qi WHERE qi.quotation_id = q.id) AS item_count
    FROM quotations q
    WHERE {$where}
    ORDER BY q.id DESC
    LIMIT 200
");
$stmt->execute($params);
$quotes = $stmt->fetchAll();

$openVal = array_sum(array_map(fn($q) => in_array($q['status'], ['draft','sent','accepted'], true) ? (float)$q['total_amount'] : 0, $quotes));
$convCount = count(array_filter($quotes, fn($q) => $q['status'] === 'converted'));

$pageTitle = page_title('Quotations & Estimates');
include __DIR__ . '/../../includes/header.php';
include __DIR__ . '/../../includes/navbar.php';
?>

<div class="page-head">
    <div>
        <h1 class="page-head__title">Quotations &amp; Estimates</h1>
        <p class="page-head__sub">Prepare formal hardware price quotes for contractors and convert them into POS sales in one click</p>
    </div>
    <div class="page-head__actions">
        <a href="boq.php" class="btn btn-outline-secondary">BOQ Manager</a>
        <a href="create.php" class="btn btn-primary">+ New Quotation</a>
    </div>
</div>

<section class="kpi-grid">
    <div class="kpi-card kpi-card--info">
        <div>
            <div class="kpi-card__label">Total Quotations</div>
            <div class="kpi-card__value"><?= number_format(count($quotes)) ?></div>
            <div class="kpi-card__meta"><?= $convCount ?> converted to sales</div>
        </div>
    </div>
    <div class="kpi-card kpi-card--primary">
        <div>
            <div class="kpi-card__label">Open Pipeline Value</div>
            <div class="kpi-card__value" style="color:var(--primary);"><?= format_money($openVal) ?></div>
            <div class="kpi-card__meta">Draft, sent &amp; accepted quotes</div>
        </div>
    </div>
</section>

<section class="card">
    <div class="table-toolbar">
        <div class="search-field">
            <svg class="search-field__icon" viewBox="0 0 20 20" fill="currentColor" aria-hidden="true"><path fill-rule="evenodd" d="M8 4a4 4 0 100 8 4 4 0 000-8zM2 8a6 6 0 1110.89 3.476l4.817 4.817a1 1 0 01-1.414 1.414l-4.816-4.816A6 6 0 012 8z" clip-rule="evenodd"/></svg>
            <input type="search" class="form-control" placeholder="Search quote #, customer, or phone…" data-table-search="quotesTable" data-count-target="quotesCount">
        </div>
        <div style="display:flex;gap:6px;flex-wrap:wrap;align-items:center;">
            <?php foreach (['' => 'All', 'draft' => 'Draft', 'pending' => 'Pending', 'sent' => 'Sent', 'accepted' => 'Accepted', 'rejected' => 'Rejected', 'converted' => 'Converted', 'expired' => 'Expired'] as $k => $lbl): ?>
            <a href="index.php<?= $k ? '?status=' . $k : '' ?>" class="btn btn-sm <?= $status === $k ? 'btn-dark' : 'btn-outline-secondary' ?>"><?= $lbl ?></a>
            <?php endforeach; ?>
            <span class="toolbar-meta" id="quotesCount"><?= count($quotes) ?> of <?= count($quotes) ?></span>
        </div>
    </div>

    <?php if (empty($quotes)): ?>
    <div class="empty-state">
        <div class="empty-state__title">No quotations yet</div>
        <div class="empty-state__desc">Create a formal quote for a contractor or retail customer and print or convert it to a sale.</div>
        <a href="create.php" class="btn btn-primary btn-sm">Create Quotation</a>
    </div>
    <?php else: ?>
    <div class="table-responsive" tabindex="0" role="region" aria-label="Quotations table">
        <table class="table table-stack" id="quotesTable">
            <thead>
                <tr>
                    <th>Quote #</th>
                    <th>Date / Valid Until</th>
                    <th>Customer</th>
                    <th style="text-align:center;">Items</th>
                    <th style="text-align:end;">Total</th>
                    <th>Status</th>
                    <th>Actions</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($quotes as $q):
                    $st = $q['status'];
                    $cls = $st === 'converted' ? 'status-badge--success'
                         : ($st === 'accepted' ? 'status-badge--info'
                         : ($st === 'expired' ? 'status-badge--danger' : 'status-badge--warning'));
                ?>
                <tr data-search-row>
                    <td data-label="Quote #" class="mono cell-primary" style="color:var(--primary);"><?= e($q['quote_number']) ?></td>
                    <td data-label="Valid Until" class="mono" style="font-size:0.8rem;">
                        <div><?= date('d M Y', strtotime($q['quote_date'])) ?></div>
                        <div class="cell-sub">Valid to <?= date('d M Y', strtotime($q['valid_until'])) ?></div>
                    </td>
                    <td data-label="Customer">
                        <div class="cell-primary"><?= e($q['customer_name']) ?></div>
                        <?php if ($q['customer_phone']): ?><div class="cell-sub mono"><?= e($q['customer_phone']) ?></div><?php endif; ?>
                    </td>
                    <td data-label="Items" style="text-align:center;" class="mono"><?= (int)$q['item_count'] ?></td>
                    <td data-label="Total" class="cell-num cell-primary"><?= format_money($q['total_amount']) ?></td>
                    <td data-label="Status"><span class="status-badge <?= $cls ?>"><?= ucfirst(e($st)) ?></span></td>
                    <td data-label="Actions">
                        <div class="module-actions">
                            <a href="view.php?id=<?= (int)$q['id'] ?>" class="btn btn-sm btn-outline-secondary">View / Print</a>
                            <?php if ($st !== 'converted' && $st !== 'expired'): ?>
                            <a href="<?= BASE_URL ?>/modules/sales/pos.php?quote_id=<?= (int)$q['id'] ?>" class="btn btn-sm btn-primary">Convert to POS</a>
                            <?php elseif (!empty($q['converted_sale_id'])): ?>
                            <a href="<?= BASE_URL ?>/modules/sales/receipt.php?sale_id=<?= (int)$q['converted_sale_id'] ?>" class="btn btn-sm btn-success">View Sale</a>
                            <?php endif; ?>
                        </div>
                    </td>
                </tr>
                <?php endforeach; ?>
                <tr data-empty-filter hidden><td colspan="7" style="text-align:center;padding:28px;color:var(--muted);">No matching quotations.</td></tr>
            </tbody>
        </table>
    </div>
    <?php endif; ?>
</section>

<?php include __DIR__ . '/../../includes/footer.php'; ?>
