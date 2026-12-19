<?php
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/helpers.php';

use App\Core\Auth;
use App\Services\BackupService;
use App\Services\SubscriptionService;

Auth::requirePermission($pdo, 'saas.manage');

// DB latency & version
$t0 = microtime(true);
$mysqlVer = (string)$pdo->query('SELECT VERSION()')->fetchColumn();
$dbLatencyMs = round((microtime(true) - $t0) * 1000, 2);

// Storage free disk space
$backupDir = BackupService::backupDir();
$freeBytes = @disk_free_space($backupDir) ?: 0;
$freeGb = round($freeBytes / (1024 * 1024 * 1024), 2);

// Backup freshness
$lastBackup = $pdo->query("SELECT filename, created_at, encrypted, verification_status, verified_at FROM backup_logs ORDER BY id DESC LIMIT 1")->fetch();

// Outbox & security telemetry
$failedOutbox = (int)$pdo->query("SELECT COUNT(*) FROM notification_outbox WHERE status = 'failed'")->fetchColumn();
$queuedOutbox = (int)$pdo->query("SELECT COUNT(*) FROM notification_outbox WHERE status = 'queued'")->fetchColumn();
$recentFailedLogins = (int)$pdo->query("SELECT COUNT(*) FROM login_attempts WHERE attempted_at >= DATE_SUB(NOW(), INTERVAL 24 HOUR)")->fetchColumn();
$migrationsApplied = (int)$pdo->query("SELECT COUNT(*) FROM schema_migrations")->fetchColumn();

// Tenant quota utilization matrix
$tenants = $pdo->query("SELECT id, slug, business_name, status, trial_ends_at FROM tenants ORDER BY id ASC")->fetchAll();
$tenantMatrix = [];
foreach ($tenants as $t) {
    $tid = (int)$t['id'];
    $sub = SubscriptionService::getActiveSubscription($pdo, $tid);
    $use = SubscriptionService::getUsage($pdo, $tid);
    $tenantMatrix[] = [
        'tenant' => $t,
        'sub'    => $sub,
        'usage'  => $use,
    ];
}

// Tail last 25 lines of application error log if present
$logLines = [];
$logFile = realpath(__DIR__ . '/../../') . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'logs' . DIRECTORY_SEPARATOR . 'app.log';
if (is_file($logFile) && is_readable($logFile)) {
    $all = @file($logFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [];
    $logLines = array_reverse(array_slice($all, -25));
}

$pageTitle = page_title('SaaS Platform Health & Monitoring');
include __DIR__ . '/../../includes/header.php';
include __DIR__ . '/../../includes/navbar.php';
?>

<div class="page-head">
    <div>
        <h1 class="page-head__title">Platform Health &amp; SaaS Telemetry</h1>
        <p class="page-head__sub">Live database latency, backup verification freshness, tenant quota matrix, and application error monitoring</p>
    </div>
    <div class="page-head__actions">
        <a href="<?= BASE_URL ?>/health.php" target="_blank" class="btn btn-outline-secondary btn-sm">JSON Readiness Probe &#8599;</a>
        <a href="<?= BASE_URL ?>/store/signup.php" target="_blank" class="btn btn-primary btn-sm">Self-Service Signup Page &#8599;</a>
    </div>
</div>

<?php include __DIR__ . '/_nav.php'; ?>

<section class="kpi-grid">
    <div class="kpi-card kpi-card--success">
        <div>
            <div class="kpi-card__label">Database Health</div>
            <div class="kpi-card__value mono"><?= $dbLatencyMs ?> ms</div>
            <div class="kpi-card__meta">MySQL <?= e($mysqlVer) ?> &middot; PHP <?= e(PHP_VERSION) ?></div>
        </div>
    </div>
    <div class="kpi-card kpi-card--info">
        <div>
            <div class="kpi-card__label">Storage &amp; Migrations</div>
            <div class="kpi-card__value mono"><?= $freeGb ?> GB free</div>
            <div class="kpi-card__meta"><?= $migrationsApplied ?> versioned migrations applied</div>
        </div>
    </div>
    <div class="kpi-card <?= $lastBackup ? 'kpi-card--primary' : 'kpi-card--warning' ?>">
        <div>
            <div class="kpi-card__label">Latest Backup</div>
            <div class="kpi-card__value" style="font-size:1.05rem;"><?= $lastBackup ? date('d M H:i', strtotime($lastBackup['created_at'])) : 'None Yet' ?></div>
            <div class="kpi-card__meta"><?= $lastBackup ? ($lastBackup['verification_status'] ?: 'Unverified') : 'Run backup under Encrypted Backups' ?></div>
        </div>
    </div>
    <div class="kpi-card <?= ($failedOutbox > 0 || $recentFailedLogins > 10) ? 'kpi-card--danger' : 'kpi-card--success' ?>">
        <div>
            <div class="kpi-card__label">Jobs &amp; Security (24h)</div>
            <div class="kpi-card__value mono"><?= $failedOutbox ?> failed</div>
            <div class="kpi-card__meta"><?= $queuedOutbox ?> queued jobs &middot; <?= $recentFailedLogins ?> failed login(s)</div>
        </div>
    </div>
</section>

<section class="card" style="margin-block-end:20px;">
    <div class="card-header"><h2 class="card-header__title">Multi-Tenant Quota Utilization Matrix</h2></div>
    <div class="table-responsive">
        <table class="table table-stack">
            <thead>
                <tr>
                    <th>Tenant</th>
                    <th>Plan &amp; Expiry</th>
                    <th>Branches</th>
                    <th>Users</th>
                    <th>Active SKUs</th>
                    <th>Status</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($tenantMatrix as $row):
                    $t = $row['tenant'];
                    $s = $row['sub'];
                    $u = $row['usage'];
                    $stCls = $t['status'] === 'active' ? 'status-badge--success' : ($t['status'] === 'trial' ? 'status-badge--info' : 'status-badge--danger');
                ?>
                <tr>
                    <td data-label="Tenant">
                        <div class="cell-primary"><?= e($t['business_name']) ?></div>
                        <div class="cell-sub mono"><?= e($t['slug']) ?> (#<?= (int)$t['id'] ?>)</div>
                    </td>
                    <td data-label="Plan">
                        <span class="sku-chip"><?= e($s['plan_name'] ?? 'None') ?></span>
                        <?php if (!empty($s['expires_at'])): ?>
                        <div class="cell-sub mono">Exp: <?= e($s['expires_at']) ?></div>
                        <?php endif; ?>
                    </td>
                    <td data-label="Branches" class="mono"><?= $u['branches'] ?> / <?= ($s && (int)$s['max_branches'] < 999) ? (int)$s['max_branches'] : '&infin;' ?></td>
                    <td data-label="Users" class="mono"><?= $u['users'] ?> / <?= ($s && (int)$s['max_users'] < 999) ? (int)$s['max_users'] : '&infin;' ?></td>
                    <td data-label="SKUs" class="mono"><?= $u['products'] ?> / <?= ($s && (int)$s['max_products'] < 999999) ? number_format((int)$s['max_products']) : '&infin;' ?></td>
                    <td data-label="Status"><span class="status-badge <?= $stCls ?>"><?= ucfirst(e($t['status'])) ?></span></td>
                </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</section>

<section class="card">
    <div class="card-header"><h2 class="card-header__title">Recent Application Error Log (Protected storage/logs/app.log)</h2></div>
    <div class="card-body">
        <?php if (empty($logLines)): ?>
        <div class="cell-sub">No error log entries recorded.</div>
        <?php else: ?>
        <pre class="mono" style="background:var(--dark);color:#e5e7eb;padding:12px;border-radius:8px;font-size:0.75rem;max-height:260px;overflow:auto;margin:0;"><?= e(implode("\n", $logLines)) ?></pre>
        <?php endif; ?>
    </div>
</section>

<?php include __DIR__ . '/../../includes/footer.php'; ?>
