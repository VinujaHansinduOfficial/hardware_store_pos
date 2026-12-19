<?php
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/helpers.php';

use App\Core\Auth;
use App\Core\Flash;
use App\Core\TenantScope;
use App\Services\ApiTokenService;

Auth::requirePermission($pdo, 'api.manage');
$tenantId = TenantScope::id($pdo);

$newPlainToken = null;
if (is_post()) {
    $action = (string)($_POST['form_action'] ?? '');
    try {
        if ($action === 'create_token') {
            $name = trim((string)($_POST['name'] ?? ''));
            $scopes = (array)($_POST['scopes'] ?? ApiTokenService::DEFAULT_SCOPES);
            $created = ApiTokenService::generateToken($pdo, Auth::id(), $name, $scopes, $tenantId);
            $newPlainToken = $created['token'];
            Flash::set('success', "API token '{$created['name']}' created. Copy the secret now — it will not be shown again.");
        } elseif ($action === 'revoke_token') {
            $tid = (int)($_POST['token_id'] ?? 0);
            ApiTokenService::revokeToken($pdo, $tid, Auth::id(), $tenantId);
            Flash::set('info', "API token #{$tid} revoked.");
            redirect('api_tokens.php');
        }
    } catch (Throwable $e) {
        Flash::set('danger', $e->getMessage());
    }
}

$tSt = $pdo->prepare("
    SELECT t.*, u.full_name AS owner_name
    FROM api_tokens t
    LEFT JOIN users u ON u.id = t.user_id
    WHERE t.tenant_id = ?
    ORDER BY t.is_active DESC, t.created_at DESC
");
$tSt->execute([$tenantId]);
$tokens = $tSt->fetchAll();

$pageTitle = page_title('REST API v1 Tokens');
include __DIR__ . '/../../includes/header.php';
include __DIR__ . '/../../includes/navbar.php';
?>

<div class="page-head">
    <div>
        <h1 class="page-head__title">REST API v1 &amp; Integration Tokens</h1>
        <p class="page-head__sub">Issue scoped Bearer tokens for ERP, accounting, or external integrations (60 req/min rate limit)</p>
    </div>
    <div class="page-head__actions">
        <a href="<?= BASE_URL ?>/modules/users/index.php" class="btn btn-outline-secondary btn-sm">&larr; Staff &amp; Access</a>
    </div>
</div>

<?php if ($newPlainToken): ?>
<div class="alert alert-warning" style="margin-block-end:18px;">
    <strong>New Bearer Token (shown once only):</strong>
    <div style="margin-top:6px;display:flex;gap:8px;align-items:center;flex-wrap:wrap;">
        <code class="mono" style="padding:6px 10px;background:#fff;border:1px solid var(--border);border-radius:6px;font-size:0.9rem;user-select:all;"><?= e($newPlainToken) ?></code>
        <span style="font-size:0.82rem;">Use as header: <code>Authorization: Bearer <?= e($newPlainToken) ?></code></span>
    </div>
</div>
<?php endif; ?>

<div style="display:grid;grid-template-columns:360px minmax(0,1fr);gap:18px;align-items:start;">
    <section class="card">
        <div class="card-header"><h2 class="card-header__title">Generate API Token</h2></div>
        <div class="card-body">
            <form method="post">
                <?= csrf_field() ?>
                <input type="hidden" name="form_action" value="create_token">
                <div class="mb-3">
                    <label class="form-label" for="tkName">Integration / Client Name *</label>
                    <input id="tkName" type="text" name="name" class="form-control" required placeholder="e.g. Accounting Sync / ERP Bridge">
                </div>
                <div class="mb-3">
                    <label class="form-label">Allowed Scopes</label>
                    <div style="display:flex;flex-direction:column;gap:6px;">
                        <?php foreach (ApiTokenService::DEFAULT_SCOPES as $sc): ?>
                        <label style="display:flex;align-items:center;gap:8px;font-size:0.86rem;cursor:pointer;">
                            <input type="checkbox" name="scopes[]" value="<?= e($sc) ?>" checked>
                            <span class="mono"><?= e($sc) ?></span>
                        </label>
                        <?php endforeach; ?>
                    </div>
                </div>
                <button type="submit" class="btn btn-primary" style="width:100%;">Create Bearer Token</button>
            </form>
        </div>
    </section>

    <section class="card">
        <div class="card-header">
            <h2 class="card-header__title">Issued Tokens</h2>
            <span class="toolbar-meta mono"><?= BASE_URL ?>/api/v1/index.php?resource=products</span>
        </div>
        <?php if (empty($tokens)): ?>
        <div class="empty-state">
            <div class="empty-state__title">No API tokens issued yet</div>
            <div class="empty-state__desc">Generate a scoped Bearer token on the left to authenticate API v1 requests.</div>
        </div>
        <?php else: ?>
        <div class="table-responsive">
            <table class="table table-stack">
                <thead><tr><th>Name &amp; Owner</th><th>Scopes</th><th>Last Used</th><th>Status</th><th></th></tr></thead>
                <tbody>
                    <?php foreach ($tokens as $tk): ?>
                    <tr>
                        <td data-label="Name">
                            <div class="cell-primary"><?= e($tk['name']) ?></div>
                            <div class="cell-sub"><?= e($tk['owner_name'] ?: 'Admin') ?> &middot; Created <?= date('d M Y', strtotime($tk['created_at'])) ?></div>
                        </td>
                        <td data-label="Scopes" style="font-size:0.78rem;" class="mono"><?= e($tk['scopes']) ?></td>
                        <td data-label="Last Used" class="mono" style="font-size:0.8rem;color:var(--muted);">
                            <?= $tk['last_used_at'] ? date('d M Y, H:i', strtotime($tk['last_used_at'])) : 'Never' ?>
                        </td>
                        <td data-label="Status">
                            <span class="status-badge <?= $tk['is_active'] ? 'status-badge--success' : 'status-badge--danger' ?>">
                                <?= $tk['is_active'] ? 'Active' : 'Revoked' ?>
                            </span>
                        </td>
                        <td style="text-align:end;">
                            <?php if ($tk['is_active']): ?>
                            <?= post_action_btn('api_tokens.php', ['form_action' => 'revoke_token', 'token_id' => (int)$tk['id']], 'Revoke', 'btn btn-sm btn-danger', 'Revoke this API token immediately?') ?>
                            <?php endif; ?>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php endif; ?>
    </section>
</div>

<?php include __DIR__ . '/../../includes/footer.php'; ?>
