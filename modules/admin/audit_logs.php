<?php
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/helpers.php';

use App\Core\Auth;
use App\Core\TenantScope;

Auth::requirePermission($pdo, 'audit.view');
$tenantId = TenantScope::id($pdo);

$actionFilter = trim((string)($_GET['action'] ?? ''));
$entityFilter = trim((string)($_GET['entity'] ?? ''));
$dateFrom     = trim((string)($_GET['from'] ?? date('Y-m-d', strtotime('-14 days'))));
$dateTo       = trim((string)($_GET['to'] ?? date('Y-m-d')));

$where  = ['a.tenant_id = ?'];
$params = [$tenantId];

if ($actionFilter !== '') {
    $where[]  = 'a.action LIKE ?';
    $params[] = '%' . $actionFilter . '%';
}
if ($entityFilter !== '') {
    $where[]  = 'a.entity_type = ?';
    $params[] = $entityFilter;
}
if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateFrom)) {
    $where[]  = 'DATE(a.created_at) >= ?';
    $params[] = $dateFrom;
}
if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateTo)) {
    $where[]  = 'DATE(a.created_at) <= ?';
    $params[] = $dateTo;
}

$sql = "
    SELECT a.*, u.username, u.full_name
    FROM audit_logs a
    LEFT JOIN users u ON u.id = a.user_id
    WHERE " . implode(' AND ', $where) . "
    ORDER BY a.id DESC
    LIMIT 250
";
$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$logs = $stmt->fetchAll();

$pageTitle = page_title('Security & Audit Log');
include __DIR__ . '/../../includes/header.php';
include __DIR__ . '/../../includes/navbar.php';
?>

<div class="page-head">
    <div>
        <h1 class="page-head__title">Security &amp; Audit Log</h1>
        <p class="page-head__sub">Immutable trail of logins, price changes, voids, refunds, stock adjustments, and account updates</p>
    </div>
    <div class="page-head__actions">
        <a href="<?= BASE_URL ?>/modules/users/index.php" class="btn btn-outline-secondary btn-sm">← Staff Accounts</a>
    </div>
</div>

<section class="card" style="margin-block-end:18px;">
    <div class="card-body">
        <form method="get" style="display:flex;gap:10px;flex-wrap:wrap;align-items:end;">
            <div>
                <label class="form-label" for="afAct">Action Filter</label>
                <input id="afAct" type="text" name="action" class="form-control mono" value="<?= e($actionFilter) ?>" placeholder="e.g. sale.void, auth.login">
            </div>
            <div>
                <label class="form-label" for="afEnt">Entity</label>
                <select id="afEnt" name="entity" class="form-select">
                    <option value="">All Entities</option>
                    <?php foreach (['auth', 'sale', 'product', 'shift', 'user', 'branch', 'tenant', 'expense', 'store_settings'] as $et): ?>
                    <option value="<?= e($et) ?>" <?= $entityFilter === $et ? 'selected' : '' ?>><?= ucfirst(e($et)) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div>
                <label class="form-label" for="afFrom">From</label>
                <input id="afFrom" type="date" name="from" class="form-control" value="<?= e($dateFrom) ?>">
            </div>
            <div>
                <label class="form-label" for="afTo">To</label>
                <input id="afTo" type="date" name="to" class="form-control" value="<?= e($dateTo) ?>">
            </div>
            <button type="submit" class="btn btn-primary">Filter</button>
            <a href="audit_logs.php" class="btn btn-secondary">Reset</a>
        </form>
    </div>
</section>

<section class="card">
    <div class="card-header">
        <h2 class="card-header__title">Audit Events</h2>
        <span class="toolbar-meta"><?= count($logs) ?> event<?= count($logs) === 1 ? '' : 's' ?></span>
    </div>
    <?php if (empty($logs)): ?>
    <div class="empty-state">
        <div class="empty-state__title">No audit events match your filter</div>
        <div class="empty-state__desc">Security and financial actions will appear here as staff use the system.</div>
    </div>
    <?php else: ?>
    <div class="table-responsive" tabindex="0" role="region" aria-label="Audit logs">
        <table class="table table-stack">
            <thead>
                <tr>
                    <th>Time</th>
                    <th>User</th>
                    <th>Action</th>
                    <th>Entity</th>
                    <th>Details</th>
                    <th>IP</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($logs as $lg):
                    $isWarn = str_contains($lg['action'], 'fail') || str_contains($lg['action'], 'void') || str_contains($lg['action'], 'delete') || str_contains($lg['action'], 'refund');
                ?>
                <tr>
                    <td data-label="Time" class="mono" style="font-size:0.78rem;color:var(--muted);"><?= date('d M Y, H:i:s', strtotime($lg['created_at'])) ?></td>
                    <td data-label="User">
                        <div class="cell-primary"><?= e($lg['full_name'] ?: ($lg['username'] ?: 'System')) ?></div>
                    </td>
                    <td data-label="Action">
                        <span class="status-badge <?= $isWarn ? 'status-badge--danger' : 'status-badge--info' ?> mono"><?= e($lg['action']) ?></span>
                    </td>
                    <td data-label="Entity" class="mono" style="font-size:0.8rem;">
                        <?= e($lg['entity_type']) ?><?= $lg['entity_id'] ? ' #' . (int)$lg['entity_id'] : '' ?>
                    </td>
                    <td data-label="Details" class="mono" style="font-size:0.76rem;max-inline-size:340px;word-break:break-word;color:var(--ink-secondary);">
                        <?= e($lg['details_json'] ?: '—') ?>
                    </td>
                    <td data-label="IP" class="mono" style="font-size:0.76rem;color:var(--muted);"><?= e($lg['ip_address'] ?: '—') ?></td>
                </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <?php endif; ?>
</section>

<?php include __DIR__ . '/../../includes/footer.php'; ?>
