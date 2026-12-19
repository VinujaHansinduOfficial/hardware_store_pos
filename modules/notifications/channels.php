<?php
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/helpers.php';

use App\Core\Auth;
use App\Core\Flash;
use App\Core\TenantScope;
use App\Services\NotificationDispatcherService;

Auth::requirePermission($pdo, 'settings.manage');
$tenantId = TenantScope::id($pdo);

if (is_post()) {
    $act = (string)($_POST['form_action'] ?? '');
    try {
        if ($act === 'save_channel') {
            $chan = (string)($_POST['channel'] ?? '');
            if (!in_array($chan, ['in_app', 'email', 'sms', 'webhook'], true)) {
                throw new RuntimeException('Invalid notification channel.');
            }
            $enabled = !empty($_POST['is_enabled']) ? 1 : 0;
            $cfgJson = trim((string)($_POST['config_json'] ?? '{}'));
            if (json_decode($cfgJson, true) === null && $cfgJson !== '{}') {
                throw new RuntimeException('Channel configuration must be valid JSON.');
            }
            $pdo->prepare("
                INSERT INTO notification_channels (tenant_id, channel, is_enabled, config_json)
                VALUES (?, ?, ?, ?)
                ON DUPLICATE KEY UPDATE is_enabled = VALUES(is_enabled), config_json = VALUES(config_json)
            ")->execute([$tenantId, $chan, $enabled, $cfgJson]);
            Flash::set('success', strtoupper($chan) . ' notification channel updated.');
        } elseif ($act === 'save_template') {
            $tid = (int)($_POST['template_id'] ?? 0);
            $subj = trim((string)($_POST['subject'] ?? ''));
            $body = trim((string)($_POST['body_template'] ?? ''));
            $pdo->prepare("UPDATE notification_templates SET subject = ?, body_template = ? WHERE id = ? AND tenant_id = ?")
                ->execute([$subj, $body, $tid, $tenantId]);
            Flash::set('success', 'Notification template saved.');
        } elseif ($act === 'process_outbox') {
            $res = NotificationDispatcherService::processOutbox($pdo, $tenantId, 50);
            Flash::set('info', "Outbox processed: {$res['sent']} sent, {$res['skipped']} skipped (channel disabled), {$res['failed']} failed.");
        }
    } catch (Throwable $e) {
        Flash::set('danger', $e->getMessage());
    }
    redirect('channels.php');
}

$cSt = $pdo->prepare("SELECT * FROM notification_channels WHERE tenant_id = ? ORDER BY FIELD(channel,'in_app','email','sms','webhook')");
$cSt->execute([$tenantId]);
$channels = $cSt->fetchAll();

$tSt = $pdo->prepare("SELECT * FROM notification_templates WHERE tenant_id = ? ORDER BY event_key ASC");
$tSt->execute([$tenantId]);
$templates = $tSt->fetchAll();

$oSt = $pdo->prepare("SELECT * FROM notification_outbox WHERE tenant_id = ? ORDER BY id DESC LIMIT 40");
$oSt->execute([$tenantId]);
$outbox = $oSt->fetchAll();

$pageTitle = page_title('Notification Channels & Templates');
include __DIR__ . '/../../includes/header.php';
include __DIR__ . '/../../includes/navbar.php';
?>

<div class="page-head">
    <div>
        <h1 class="page-head__title">Notification Channels, Templates &amp; Outbox</h1>
        <p class="page-head__sub">Configure In-App, Email, SMS, and Webhook delivery without hardcoded credentials</p>
    </div>
    <div class="page-head__actions">
        <?= post_action_btn('channels.php', ['form_action' => 'process_outbox'], 'Process Outbox Queue', 'btn btn-primary btn-sm') ?>
        <a href="index.php" class="btn btn-outline-secondary btn-sm">&larr; Notifications Center</a>
    </div>
</div>

<div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(320px,1fr));gap:16px;margin-block-end:20px;">
    <?php foreach ($channels as $ch): ?>
    <section class="card">
        <div class="card-header">
            <h2 class="card-header__title"><?= strtoupper(e($ch['channel'])) ?> Channel</h2>
            <span class="status-badge <?= $ch['is_enabled'] ? 'status-badge--success' : 'status-badge--warning' ?>"><?= $ch['is_enabled'] ? 'Enabled' : 'Disabled' ?></span>
        </div>
        <div class="card-body">
            <form method="post">
                <?= csrf_field() ?>
                <input type="hidden" name="form_action" value="save_channel">
                <input type="hidden" name="channel" value="<?= e($ch['channel']) ?>">
                <div class="mb-2">
                    <label style="display:flex;align-items:center;gap:8px;cursor:pointer;">
                        <input type="checkbox" name="is_enabled" value="1" <?= $ch['is_enabled'] ? 'checked' : '' ?>> Enable <?= strtoupper(e($ch['channel'])) ?> delivery
                    </label>
                </div>
                <div class="mb-2">
                    <label class="form-label">Provider Config (JSON)</label>
                    <textarea name="config_json" rows="2" class="form-control mono" style="font-size:0.78rem;"><?= e($ch['config_json'] ?: '{}') ?></textarea>
                </div>
                <button type="submit" class="btn btn-sm btn-dark">Save Channel</button>
            </form>
        </div>
    </section>
    <?php endforeach; ?>
</div>

<section class="card" style="margin-block-end:20px;">
    <div class="card-header"><h2 class="card-header__title">Message Templates</h2></div>
    <div class="table-responsive">
        <table class="table table-stack">
            <thead><tr><th>Event &amp; Channel</th><th>Subject &amp; Body Template</th></tr></thead>
            <tbody>
                <?php foreach ($templates as $tp): ?>
                <tr>
                    <td data-label="Event">
                        <div class="mono cell-primary"><?= e($tp['event_key']) ?></div>
                        <span class="sku-chip"><?= strtoupper(e($tp['channel'])) ?></span>
                    </td>
                    <td data-label="Template">
                        <form method="post" style="display:flex;flex-direction:column;gap:6px;">
                            <?= csrf_field() ?>
                            <input type="hidden" name="form_action" value="save_template">
                            <input type="hidden" name="template_id" value="<?= (int)$tp['id'] ?>">
                            <input type="text" name="subject" class="form-control" value="<?= e($tp['subject']) ?>">
                            <div style="display:flex;gap:8px;">
                                <input type="text" name="body_template" class="form-control" value="<?= e($tp['body_template']) ?>">
                                <button type="submit" class="btn btn-sm btn-primary">Save</button>
                            </div>
                        </form>
                    </td>
                </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</section>

<section class="card">
    <div class="card-header"><h2 class="card-header__title">Recent Outbox Jobs (Cron / Worker Log)</h2></div>
    <?php if (empty($outbox)): ?>
    <div class="empty-state"><div class="empty-state__title">Outbox is empty</div></div>
    <?php else: ?>
    <div class="table-responsive">
        <table class="table table-stack">
            <thead><tr><th>Time</th><th>Channel</th><th>Recipient</th><th>Subject</th><th>Status</th></tr></thead>
            <tbody>
                <?php foreach ($outbox as $ob): ?>
                <tr>
                    <td class="mono cell-sub"><?= date('d M H:i', strtotime($ob['created_at'])) ?></td>
                    <td><span class="sku-chip"><?= strtoupper(e($ob['channel'])) ?></span></td>
                    <td class="mono"><?= e($ob['recipient']) ?></td>
                    <td><?= e($ob['subject']) ?><?php if ($ob['last_error']): ?><div class="cell-sub" style="color:var(--danger);"><?= e($ob['last_error']) ?></div><?php endif; ?></td>
                    <td><span class="status-badge <?= $ob['status'] === 'sent' ? 'status-badge--success' : ($ob['status'] === 'failed' ? 'status-badge--danger' : 'status-badge--warning') ?>"><?= e($ob['status']) ?></span></td>
                </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <?php endif; ?>
</section>

<?php include __DIR__ . '/../../includes/footer.php'; ?>
