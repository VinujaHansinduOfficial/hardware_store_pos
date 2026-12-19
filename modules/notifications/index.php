<?php
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/helpers.php';

use App\Core\Auth;
use App\Core\Flash;
use App\Core\TenantScope;
use App\Services\NotificationService;

Auth::requireLogin();
$tenantId = TenantScope::id($pdo);
$userId   = (int)Auth::id();

if (is_post()) {
    $fa = $_POST['form_action'] ?? '';
    if ($fa === 'mark_all_read') {
        NotificationService::markAllRead($pdo, $tenantId, $userId);
        Flash::set('success', 'All notifications marked as read.');
    } elseif ($fa === 'sync_alerts') {
        $n = NotificationService::syncOperationalAlerts($pdo, $tenantId);
        Flash::set('info', $n > 0 ? "Generated {$n} new operational alert(s)." : 'All operational alerts are already up to date.');
    }
    redirect('index.php');
}

NotificationService::syncOperationalAlerts($pdo, $tenantId);
$items = NotificationService::listForUser($pdo, $tenantId, $userId, 80);
$unread = count(array_filter($items, fn($i) => (int)$i['is_read'] === 0));

$pageTitle = page_title('Notifications & Operational Alerts');
include __DIR__ . '/../../includes/header.php';
include __DIR__ . '/../../includes/navbar.php';
?>

<div class="page-head">
    <div>
        <h1 class="page-head__title">Notifications &amp; Alerts <span class="sku-chip"><?= $unread ?> unread</span></h1>
        <p class="page-head__sub">Low-stock alerts, PO &amp; transfer approval requests, overdue credit accounts, and delivery updates</p>
    </div>
    <div class="page-head__actions">
        <?php if (Auth::can($pdo, 'settings.manage')): ?>
        <a href="channels.php" class="btn btn-outline-secondary btn-sm">Channels &amp; Templates</a>
        <?php endif; ?>
        <?= post_action_btn('index.php', ['form_action' => 'sync_alerts'], 'Scan Live Alerts', 'btn btn-outline-secondary btn-sm') ?>
        <?php if ($unread > 0): ?>
        <?= post_action_btn('index.php', ['form_action' => 'mark_all_read'], 'Mark All Read', 'btn btn-primary btn-sm') ?>
        <?php endif; ?>
    </div>
</div>

<section class="card">
    <?php if (empty($items)): ?>
    <div class="empty-state">
        <div class="empty-state__title">No alerts or notifications</div>
        <div class="empty-state__desc">You're all caught up — operational events will appear here automatically.</div>
    </div>
    <?php else: ?>
    <div class="table-responsive">
        <table class="table table-stack">
            <thead><tr><th>Time</th><th>Type</th><th>Notification</th><th>Status</th><th></th></tr></thead>
            <tbody>
                <?php foreach ($items as $n): ?>
                <tr style="<?= (int)$n['is_read'] === 0 ? 'background:var(--primary-light);' : '' ?>">
                    <td class="mono" style="color:var(--muted);font-size:0.78rem;"><?= date('d M Y, H:i', strtotime($n['created_at'])) ?></td>
                    <td><span class="sku-chip"><?= strtoupper(str_replace('_', ' ', e($n['type']))) ?></span></td>
                    <td>
                        <div class="cell-primary"><?= e($n['title']) ?></div>
                        <div class="cell-sub"><?= e($n['message']) ?></div>
                    </td>
                    <td><?= (int)$n['is_read'] === 0 ? '<span class="status-badge status-badge--warning">Unread</span>' : '<span class="status-badge status-badge--muted">Read</span>' ?></td>
                    <td style="text-align:end;">
                        <?php if (!empty($n['link_url'])): ?>
                        <a href="<?= BASE_URL . e($n['link_url']) ?>" class="btn btn-sm btn-outline-secondary">Open →</a>
                        <?php endif; ?>
                    </td>
                </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <?php endif; ?>
</section>

<?php include __DIR__ . '/../../includes/footer.php'; ?>
