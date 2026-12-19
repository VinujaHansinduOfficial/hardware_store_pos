<?php
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/helpers.php';

use App\Core\Auth;
use App\Core\Flash;
use App\Core\TenantScope;
use App\Services\WebhookService;

Auth::requirePermission($pdo, 'api.manage');
$tenantId = TenantScope::id($pdo);
$newSecret = null;

if (is_post()) {
    $act = (string)($_POST['form_action'] ?? '');
    try {
        if ($act === 'create_webhook') {
            $res = WebhookService::subscribe(
                $pdo,
                $tenantId,
                (string)($_POST['name'] ?? ''),
                (string)($_POST['target_url'] ?? ''),
                (array)($_POST['events'] ?? WebhookService::SUPPORTED_EVENTS),
                Auth::id()
            );
            $newSecret = $res['secret_key'];
            Flash::set('success', "Webhook '{$res['name']}' subscribed! Save the HMAC signing secret now.");
        } elseif ($act === 'toggle_webhook') {
            WebhookService::toggle($pdo, (int)($_POST['sub_id'] ?? 0), $tenantId, Auth::id());
            Flash::set('info', 'Webhook subscription status toggled.');
            redirect('webhooks.php');
        } elseif ($act === 'process_queue') {
            $out = WebhookService::processDeliveries($pdo, $tenantId, 25);
            Flash::set('info', "Processed {$out['processed']} queued delivery(ies): {$out['delivered']} delivered, {$out['failed']} failed.");
            redirect('webhooks.php');
        }
    } catch (Throwable $e) {
        Flash::set('danger', $e->getMessage());
    }
}

$sSt = $pdo->prepare("SELECT * FROM webhook_subscriptions WHERE tenant_id = ? ORDER BY is_active DESC, id DESC");
$sSt->execute([$tenantId]);
$subs = $sSt->fetchAll();

$dSt = $pdo->prepare("
    SELECT d.*, s.name AS sub_name
    FROM webhook_deliveries d
    JOIN webhook_subscriptions s ON s.id = d.subscription_id
    WHERE d.tenant_id = ?
    ORDER BY d.id DESC
    LIMIT 40
");
$dSt->execute([$tenantId]);
$deliveries = $dSt->fetchAll();

$pageTitle = page_title('Signed ERP Webhooks');
include __DIR__ . '/../../includes/header.php';
include __DIR__ . '/../../includes/navbar.php';
?>

<div class="page-head">
    <div>
        <h1 class="page-head__title">ERP Webhooks (HMAC-SHA256 Signed)</h1>
        <p class="page-head__sub">Stream real-time POS, inventory, and General Ledger events to Xero, QuickBooks, SAP, or custom integrations</p>
    </div>
    <div class="page-head__actions">
        <?= post_action_btn('webhooks.php', ['form_action' => 'process_queue'], 'Flush Delivery Queue', 'btn btn-primary btn-sm') ?>
        <a href="api_tokens.php" class="btn btn-outline-secondary btn-sm">REST API Tokens</a>
    </div>
</div>

<?php if ($newSecret): ?>
<div class="alert alert-warning" style="margin-block-end:18px;">
    <strong>Signing Secret (shown once):</strong>
    <code class="mono" style="padding:4px 8px;background:#fff;border-radius:4px;user-select:all;"><?= e($newSecret) ?></code>
    <div style="font-size:0.82rem;margin-top:4px;">Verify requests on your receiver using <code>hash_hmac('sha256', $rawBody, $secret)</code> against the <code>X-HWPOS-Signature</code> header.</div>
</div>
<?php endif; ?>

<div style="display:grid;grid-template-columns:360px minmax(0,1fr);gap:18px;align-items:start;margin-block-end:20px;">
    <section class="card">
        <div class="card-header"><h2 class="card-header__title">Add Webhook Endpoint</h2></div>
        <div class="card-body">
            <form method="post">
                <?= csrf_field() ?>
                <input type="hidden" name="form_action" value="create_webhook">
                <div class="mb-3">
                    <label class="form-label">Integration Name *</label>
                    <input type="text" name="name" class="form-control" required placeholder="e.g. Xero Accounting Bridge">
                </div>
                <div class="mb-3">
                    <label class="form-label">Target HTTPS URL *</label>
                    <input type="url" name="target_url" class="form-control mono" required placeholder="https://erp.example.com/webhooks/pos">
                </div>
                <div class="mb-3">
                    <label class="form-label">Subscribed Events</label>
                    <div style="display:flex;flex-direction:column;gap:5px;">
                        <?php foreach (WebhookService::SUPPORTED_EVENTS as $ev): ?>
                        <label style="display:flex;align-items:center;gap:8px;font-size:0.85rem;cursor:pointer;">
                            <input type="checkbox" name="events[]" value="<?= e($ev) ?>" checked>
                            <span class="mono"><?= e($ev) ?></span>
                        </label>
                        <?php endforeach; ?>
                    </div>
                </div>
                <button type="submit" class="btn btn-primary" style="width:100%;">Register Webhook</button>
            </form>
        </div>
    </section>

    <section class="card">
        <div class="card-header"><h2 class="card-header__title">Active Webhook Subscriptions</h2></div>
        <?php if (empty($subs)): ?>
        <div class="empty-state"><div class="empty-state__title">No webhook endpoints registered</div></div>
        <?php else: ?>
        <div class="table-responsive">
            <table class="table table-stack">
                <thead><tr><th>Endpoint</th><th>Events</th><th>Status</th><th></th></tr></thead>
                <tbody>
                    <?php foreach ($subs as $s): ?>
                    <tr>
                        <td>
                            <div class="cell-primary"><?= e($s['name']) ?></div>
                            <div class="cell-sub mono"><?= e($s['target_url']) ?></div>
                        </td>
                        <td class="mono" style="font-size:0.78rem;"><?= e($s['events']) ?></td>
                        <td><?= active_badge($s['is_active']) ?></td>
                        <td style="text-align:end;">
                            <?= post_action_btn('webhooks.php', ['form_action' => 'toggle_webhook', 'sub_id' => (int)$s['id']], $s['is_active'] ? 'Disable' : 'Enable', 'btn btn-sm btn-secondary') ?>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php endif; ?>
    </section>
</div>

<section class="card">
    <div class="card-header"><h2 class="card-header__title">Recent Webhook Deliveries</h2></div>
    <?php if (empty($deliveries)): ?>
    <div class="empty-state"><div class="empty-state__title">No webhook deliveries yet</div></div>
    <?php else: ?>
    <div class="table-responsive">
        <table class="table table-stack">
            <thead><tr><th>Time</th><th>Endpoint</th><th>Event</th><th>Signature</th><th>Status</th></tr></thead>
            <tbody>
                <?php foreach ($deliveries as $d): ?>
                <tr>
                    <td class="mono cell-sub"><?= date('d M H:i', strtotime($d['created_at'])) ?></td>
                    <td><?= e($d['sub_name']) ?></td>
                    <td class="mono"><?= e($d['event_name']) ?></td>
                    <td class="mono cell-sub"><?= e(substr($d['signature'], 0, 14)) ?>&hellip;</td>
                    <td>
                        <span class="status-badge <?= $d['status'] === 'delivered' ? 'status-badge--success' : ($d['status'] === 'failed' ? 'status-badge--danger' : 'status-badge--warning') ?>">
                            <?= e($d['status']) ?><?= $d['http_status'] ? ' (' . (int)$d['http_status'] . ')' : '' ?>
                        </span>
                    </td>
                </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <?php endif; ?>
</section>

<?php include __DIR__ . '/../../includes/footer.php'; ?>
