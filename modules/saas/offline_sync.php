<?php
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/helpers.php';

use App\Core\Auth;

Auth::requirePermission($pdo, 'saas.manage');

$logs = $pdo->query("SELECT * FROM offline_sync_logs ORDER BY synced_at DESC LIMIT 100")->fetchAll();

$pageTitle = page_title('Offline POS & Sync Monitor');
include __DIR__ . '/../../includes/header.php';
include __DIR__ . '/../../includes/navbar.php';
?>

<div class="page-head">
    <div>
        <h1 class="page-head__title">Offline POS &amp; Synchronization</h1>
        <p class="page-head__sub">Service Worker cache, browser offline checkout queue, and idempotent server sync ledger</p>
    </div>
    <div class="page-head__actions">
        <span data-offline-pill class="status-badge status-badge--success">ONLINE</span>
        <button type="button" class="btn btn-primary btn-sm" onclick="manualSync()">Sync Browser Queue Now</button>
    </div>
</div>

<?php include __DIR__ . '/_nav.php'; ?>

<section class="card" style="margin-block-end:18px;">
    <div class="card-header">
        <h2 class="card-header__title">Local Browser Queue (Pending Upload)</h2>
        <span class="toolbar-meta" id="localQueueCount">0 pending</span>
    </div>
    <div class="card-body" id="localQueueBody">
        <p style="margin:0;color:var(--muted);font-size:0.86rem;">No unsynced sales in this browser. When internet drops during POS checkout, bills queue here automatically and sync once reconnected.</p>
    </div>
</section>

<section class="card">
    <div class="card-header">
        <h2 class="card-header__title">Server Sync Audit Log</h2>
        <span class="toolbar-meta"><?= count($logs) ?> synced transactions</span>
    </div>
    <?php if (empty($logs)): ?>
    <div class="empty-state">
        <div class="empty-state__title">No offline-synced sales yet</div>
        <div class="empty-state__desc">Offline POS sales replayed to the server appear here with their deduplicated UUIDs.</div>
    </div>
    <?php else: ?>
    <div class="table-responsive">
        <table class="table table-stack">
            <thead><tr><th>Synced At</th><th>Client UUID</th><th>Sale #</th><th>Status</th></tr></thead>
            <tbody>
                <?php foreach ($logs as $l): ?>
                <tr>
                    <td data-label="Synced At" class="mono" style="color:var(--muted);"><?= date('d M Y, H:i:s', strtotime($l['synced_at'])) ?></td>
                    <td data-label="UUID" class="mono" style="font-size:0.78rem;"><?= e($l['client_tx_uuid']) ?></td>
                    <td data-label="Sale #">
                        <?php if ($l['sale_id']): ?>
                        <a href="<?= BASE_URL ?>/modules/sales/receipt.php?sale_id=<?= (int)$l['sale_id'] ?>" class="mono">#<?= str_pad((string)$l['sale_id'], 5, '0', STR_PAD_LEFT) ?></a>
                        <?php else: ?>—<?php endif; ?>
                    </td>
                    <td data-label="Status"><span class="status-badge status-badge--success"><?= ucfirst(e($l['status'])) ?></span></td>
                </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <?php endif; ?>
</section>

<script>
function renderLocalQueue() {
    if (!window.HwPosOffline) return;
    const q = window.HwPosOffline.getQueue();
    document.getElementById('localQueueCount').textContent = `${q.length} pending`;
    const body = document.getElementById('localQueueBody');
    if (q.length === 0) {
        body.innerHTML = '<p style="margin:0;color:var(--muted);font-size:0.86rem;">All clear — 0 offline bills waiting in this browser.</p>';
        return;
    }
    body.innerHTML = q.map(tx => `
        <div style="display:flex;justify-content:space-between;padding:8px 0;border-bottom:1px solid var(--border);font-size:0.84rem;">
            <div><strong>${tx.items?.length || 0} item(s)</strong> · <span class="mono">${tx.client_tx_uuid}</span></div>
            <div class="mono">${tx.payment_method || 'Cash'} · ${new Date(tx.queued_at).toLocaleTimeString()}</div>
        </div>
    `).join('');
}

async function manualSync() {
    if (!window.HwPosOffline) return;
    const res = await window.HwPosOffline.syncNow(window.HWPOS_BASE_URL);
    renderLocalQueue();
    if (res.synced > 0) location.reload();
    else if (res.remaining === 0) window.showToast('No offline sales waiting to sync.', 'info');
    else window.showToast('Still offline — will retry automatically when connection returns.', 'warning');
}

document.addEventListener('DOMContentLoaded', renderLocalQueue);
</script>

<?php include __DIR__ . '/../../includes/footer.php'; ?>
