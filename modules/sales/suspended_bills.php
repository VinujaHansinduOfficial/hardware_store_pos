<?php
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/helpers.php';

use App\Core\Auth;
use App\Core\Flash;
use App\Core\TenantScope;

Auth::requirePermission($pdo, 'pos.access');
$tenantId = TenantScope::id($pdo);

if (is_post() && ($_POST['action'] ?? '') === 'delete') {
    $pdo->prepare("DELETE FROM held_bills WHERE id = ? AND tenant_id = ?")
        ->execute([(int)($_POST['id'] ?? 0), $tenantId]);
    Flash::set('info', 'Suspended bill deleted.');
    redirect('suspended_bills.php');
}

$bStmt = $pdo->prepare("SELECT * FROM held_bills WHERE tenant_id = ? ORDER BY created_at DESC");
$bStmt->execute([$tenantId]);
$bills = $bStmt->fetchAll();

$pageTitle = page_title('Suspended Bills');
include __DIR__ . '/../../includes/header.php';
include __DIR__ . '/../../includes/navbar.php';
?>

<div class="page-head">
    <div>
        <h1 class="page-head__title">Suspended / Held Bills</h1>
        <p class="page-head__sub">Resume parked customer orders directly in the POS terminal</p>
    </div>
    <div class="page-head__actions">
        <a href="pos.php" class="btn btn-primary btn-sm">← Back to POS</a>
    </div>
</div>

<section class="card">
    <?php if (empty($bills)): ?>
    <div class="empty-state">
        <div class="empty-state__title">No suspended bills</div>
        <div class="empty-state__desc">Use "Hold / Suspend Bill" in the POS terminal to park a sale while serving the next customer.</div>
        <a href="pos.php" class="btn btn-primary btn-sm">Open POS</a>
    </div>
    <?php else: ?>
    <div class="table-responsive" tabindex="0" role="region" aria-label="Suspended bills">
        <table class="table table-stack">
            <thead>
                <tr>
                    <th>Hold #</th>
                    <th>Held At</th>
                    <th>Customer</th>
                    <th>Items Preview</th>
                    <th style="text-align:end;">Estimated Total</th>
                    <th>Actions</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($bills as $b):
                    $data  = json_decode($b['bill_data'], true) ?: [];
                    $items = $data['items'] ?? [];
                    $cust  = $data['customer']['name'] ?? 'Walk-in Customer';
                    $disc  = (float)($data['billDiscount'] ?? 0);
                    $sub   = 0.0;
                    $names = [];
                    foreach ($items as $it) {
                        $line = max(0, ((float)($it['price'] ?? 0) * (float)($it['qty'] ?? 1)) - (float)($it['itemDiscount'] ?? 0));
                        $sub += $line;
                        $names[] = ($it['name'] ?? 'Item') . ' × ' . ($it['qty'] ?? 1);
                    }
                    $estTotal = max(0, $sub - $disc);
                ?>
                <tr>
                    <td data-label="Hold #" class="mono cell-primary" style="color:var(--primary);">#<?= str_pad((string)$b['id'], 4, '0', STR_PAD_LEFT) ?></td>
                    <td data-label="Held At" class="mono" style="color:var(--muted);font-size:0.8rem;">
                        <?= date('d M Y, H:i', strtotime($b['created_at'])) ?>
                        <?php if (!empty($data['heldBy'])): ?>
                        <div class="cell-sub">By <?= e($data['heldBy']) ?></div>
                        <?php endif; ?>
                    </td>
                    <td data-label="Customer" class="cell-primary"><?= e($cust) ?></td>
                    <td data-label="Items">
                        <div style="font-size:0.83rem;"><?= e(implode(', ', array_slice($names, 0, 3))) ?><?= count($names) > 3 ? ' +' . (count($names) - 3) . ' more' : '' ?></div>
                        <div class="cell-sub mono"><?= count($items) ?> line<?= count($items) === 1 ? '' : 's' ?></div>
                    </td>
                    <td data-label="Total" class="cell-num cell-primary"><?= format_money($estTotal) ?></td>
                    <td data-label="Actions">
                        <div class="module-actions">
                            <a href="pos.php?resume_id=<?= (int)$b['id'] ?>" class="btn btn-sm btn-primary">Resume in POS</a>
                            <?= post_action_btn('suspended_bills.php', ['action' => 'delete', 'id' => (int)$b['id']], 'Delete', 'btn btn-sm btn-danger', 'Delete this held bill?') ?>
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
