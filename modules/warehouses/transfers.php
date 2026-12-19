<?php
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/helpers.php';

use App\Core\Auth;
use App\Core\Flash;
use App\Core\TenantScope;
use App\Services\WarehouseWorkflowService;

Auth::requirePermission($pdo, 'branches.manage');
$tenantId = TenantScope::id($pdo);
$canApprove = Auth::can($pdo, 'transfers.approve');

if (is_post()) {
    $action = (string)($_POST['form_action'] ?? 'request_transfer');
    try {
        if ($action === 'request_transfer') {
            $fromWh = (int)($_POST['from_warehouse_id'] ?? 0);
            $toWh   = (int)($_POST['to_warehouse_id'] ?? 0);
            $notes  = trim((string)($_POST['notes'] ?? ''));
            $items  = [];
            foreach (($_POST['product_id'] ?? []) as $i => $pid) {
                $items[] = ['product_id' => (int)$pid, 'qty' => (float)($_POST['qty'][$i] ?? 0)];
            }
            $trId = WarehouseWorkflowService::requestTransfer($pdo, $fromWh, $toWh, $items, $notes, Auth::id(), $tenantId);
            Flash::set('success', "Transfer request #{$trId} submitted for approval.");
        } elseif ($action === 'approve_transfer') {
            Auth::requirePermission($pdo, 'transfers.approve');
            $trId = (int)($_POST['transfer_id'] ?? 0);
            WarehouseWorkflowService::approveTransfer($pdo, $trId, Auth::id(), $tenantId);
            Flash::set('success', "Transfer #{$trId} approved and ready for dispatch.");
        } elseif ($action === 'dispatch_transfer') {
            $trId = (int)($_POST['transfer_id'] ?? 0);
            WarehouseWorkflowService::dispatchTransfer($pdo, $trId, Auth::id(), $tenantId);
            Flash::set('success', "Transfer #{$trId} dispatched; source warehouse stock deducted.");
        } elseif ($action === 'receive_transfer') {
            $trId = (int)($_POST['transfer_id'] ?? 0);
            $receivedMap = [];
            foreach (($_POST['recv_qty'] ?? []) as $pid => $rq) {
                $receivedMap[(int)$pid] = (float)$rq;
            }
            $res = WarehouseWorkflowService::receiveTransfer($pdo, $trId, $receivedMap, Auth::id(), $tenantId);
            $varCnt = count($res['variances']);
            Flash::set('success', "Transfer #{$trId} received and reconciled." . ($varCnt > 0 ? " ({$varCnt} transit variance(s) logged.)" : ''));
        }
        redirect('transfers.php');
    } catch (Throwable $e) {
        Flash::set('danger', $e->getMessage());
    }
}

$whStmt = $pdo->prepare("
    SELECT w.id, w.name, w.code, b.name AS branch_name
    FROM warehouses w
    JOIN branches b ON b.id = w.branch_id
    WHERE w.tenant_id = ? AND w.is_active = 1
    ORDER BY w.is_default DESC, w.name ASC
");
$whStmt->execute([$tenantId]);
$warehouses = $whStmt->fetchAll();

$pStmt = $pdo->prepare("SELECT id, name, sku, stock_qty FROM products WHERE tenant_id = ? AND is_active = 1 ORDER BY name ASC");
$pStmt->execute([$tenantId]);
$products = $pStmt->fetchAll();

$trStmt = $pdo->prepare("
    SELECT t.*,
           fw.name AS from_wh, tw.name AS to_wh,
           u.full_name AS staff_name,
           ap.full_name AS approver_name
    FROM stock_transfers t
    JOIN warehouses fw ON fw.id = t.from_warehouse_id
    JOIN warehouses tw ON tw.id = t.to_warehouse_id
    LEFT JOIN users u ON u.id = t.user_id
    LEFT JOIN users ap ON ap.id = t.approved_by
    WHERE t.tenant_id = ?
    ORDER BY t.created_at DESC, t.id DESC
    LIMIT 60
");
$trStmt->execute([$tenantId]);
$transfers = $trStmt->fetchAll();

// Fetch line items for transfers so receiving can accept partial quantities
$itemsByTransfer = [];
if (!empty($transfers)) {
    $ids = array_map(fn($r) => (int)$r['id'], $transfers);
    $ph = implode(',', array_fill(0, count($ids), '?'));
    $liSt = $pdo->prepare("
        SELECT ti.*, p.name AS product_name, p.sku
        FROM stock_transfer_items ti
        JOIN products p ON p.id = ti.product_id
        WHERE ti.transfer_id IN ({$ph})
    ");
    $liSt->execute($ids);
    foreach ($liSt->fetchAll() as $li) {
        $itemsByTransfer[(int)$li['transfer_id']][] = $li;
    }
}

$pageTitle = page_title('Inter-Warehouse Stock Transfers');
include __DIR__ . '/../../includes/header.php';
include __DIR__ . '/../../includes/navbar.php';
?>

<div class="page-head">
    <div>
        <h1 class="page-head__title">Inter-Warehouse Stock Transfers</h1>
        <p class="page-head__sub">4-stage controlled transfer workflow: Request &rarr; Approval &rarr; Dispatch &rarr; Receiving &amp; Reconciliation</p>
    </div>
    <div class="page-head__actions">
        <a href="locations.php" class="btn btn-outline-secondary btn-sm">Bins &amp; Cycle Counts</a>
        <a href="index.php" class="btn btn-outline-secondary btn-sm">&larr; Warehouses</a>
    </div>
</div>

<section class="card form-card" style="margin-block-end:20px;">
    <div class="card-header"><h2 class="card-header__title">Request New Stock Transfer</h2></div>
    <div class="card-body">
        <?php if (count($warehouses) < 2): ?>
        <div class="alert alert-info">Create at least 2 warehouses under <a href="index.php">Warehouses</a> before requesting a stock transfer.</div>
        <?php else: ?>
        <form method="post">
            <?= csrf_field() ?>
            <input type="hidden" name="form_action" value="request_transfer">
            <div class="form-grid" style="margin-block-end:16px;">
                <div>
                    <label class="form-label" for="trFrom">From Warehouse *</label>
                    <select id="trFrom" name="from_warehouse_id" class="form-select" required>
                        <?php foreach ($warehouses as $w): ?>
                        <option value="<?= (int)$w['id'] ?>"><?= e($w['name']) ?> (<?= e($w['branch_name']) ?>)</option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div>
                    <label class="form-label" for="trTo">To Warehouse *</label>
                    <select id="trTo" name="to_warehouse_id" class="form-select" required>
                        <?php foreach ($warehouses as $idx => $w): ?>
                        <option value="<?= (int)$w['id'] ?>" <?= $idx === 1 ? 'selected' : '' ?>><?= e($w['name']) ?> (<?= e($w['branch_name']) ?>)</option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div>
                    <label class="form-label" for="trProd">Product *</label>
                    <select id="trProd" name="product_id[]" class="form-select" required>
                        <option value="">&mdash; Select Product &mdash;</option>
                        <?php foreach ($products as $p): ?>
                        <option value="<?= (int)$p['id'] ?>"><?= e($p['name']) ?><?= $p['sku'] ? ' [' . e($p['sku']) . ']' : '' ?> (Total: <?= format_qty($p['stock_qty']) ?>)</option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div>
                    <label class="form-label" for="trQty">Transfer Qty *</label>
                    <input id="trQty" type="number" name="qty[]" class="form-control mono" min="0.01" step="0.01" required>
                </div>
                <div class="span-2">
                    <label class="form-label" for="trNotes">Notes / Vehicle Ref</label>
                    <input id="trNotes" type="text" name="notes" class="form-control" placeholder="e.g. Lorry dispatch to Branch 2">
                </div>
                <div class="span-2">
                    <button type="submit" class="btn btn-primary">Submit Transfer Request</button>
                </div>
            </div>
        </form>
        <?php endif; ?>
    </div>
</section>

<section class="card">
    <div class="card-header"><h2 class="card-header__title">Transfer Queue &amp; History</h2></div>
    <?php if (empty($transfers)): ?>
    <div class="empty-state">
        <div class="empty-state__title">No transfers recorded yet</div>
        <div class="empty-state__desc">Requested, dispatched, and reconciled inter-warehouse stock movements will appear here.</div>
    </div>
    <?php else: ?>
    <div class="table-responsive">
        <table class="table table-stack">
            <thead><tr><th>Transfer #</th><th>Route</th><th>Items</th><th>Status</th><th>Workflow Action</th></tr></thead>
            <tbody>
                <?php foreach ($transfers as $t):
                    $st = (string)$t['status'];
                    $lines = $itemsByTransfer[(int)$t['id']] ?? [];
                    $badgeCls = in_array($st, ['reconciled', 'completed'], true) ? 'status-badge--success'
                        : ($st === 'dispatched' ? 'status-badge--info'
                        : ($st === 'cancelled' ? 'status-badge--danger' : 'status-badge--warning'));
                ?>
                <tr>
                    <td data-label="Transfer #">
                        <div class="mono cell-primary" style="color:var(--primary);"><?= e($t['transfer_number']) ?></div>
                        <div class="cell-sub mono"><?= date('d M Y, H:i', strtotime($t['created_at'])) ?> &middot; <?= e($t['staff_name'] ?: 'Staff') ?></div>
                    </td>
                    <td data-label="Route">
                        <span class="sku-chip"><?= e($t['from_wh']) ?></span> &rarr; <span class="sku-chip"><?= e($t['to_wh']) ?></span>
                        <?php if ($t['notes']): ?><div class="cell-sub"><?= e($t['notes']) ?></div><?php endif; ?>
                    </td>
                    <td data-label="Items">
                        <?php foreach ($lines as $li): ?>
                        <div class="cell-sub">
                            <?= e($li['product_name']) ?>: <span class="mono"><?= format_qty($li['qty']) ?></span>
                            <?php if ($li['received_qty'] !== null): ?>
                            (Rcvd: <span class="mono"><?= format_qty($li['received_qty']) ?></span>)
                            <?php endif; ?>
                        </div>
                        <?php endforeach; ?>
                    </td>
                    <td data-label="Status">
                        <span class="status-badge <?= $badgeCls ?>"><?= ucfirst(str_replace('_', ' ', e($st))) ?></span>
                        <?php if ($t['approver_name']): ?><div class="cell-sub">By <?= e($t['approver_name']) ?></div><?php endif; ?>
                    </td>
                    <td data-label="Action">
                        <?php if ($st === 'requested'): ?>
                            <?php if ($canApprove): ?>
                            <?= post_action_btn('transfers.php', ['form_action' => 'approve_transfer', 'transfer_id' => (int)$t['id']], 'Approve', 'btn btn-sm btn-primary') ?>
                            <?php else: ?>
                            <span class="cell-sub">Awaiting manager approval</span>
                            <?php endif; ?>
                        <?php elseif ($st === 'approved'): ?>
                            <?= post_action_btn('transfers.php', ['form_action' => 'dispatch_transfer', 'transfer_id' => (int)$t['id']], 'Dispatch Stock', 'btn btn-sm btn-warning', 'Deduct stock from source warehouse and mark dispatched?') ?>
                        <?php elseif ($st === 'dispatched'): ?>
                            <form method="post" style="display:flex;flex-direction:column;gap:6px;min-width:190px;">
                                <?= csrf_field() ?>
                                <input type="hidden" name="form_action" value="receive_transfer">
                                <input type="hidden" name="transfer_id" value="<?= (int)$t['id'] ?>">
                                <?php foreach ($lines as $li): ?>
                                <div style="display:flex;gap:6px;align-items:center;font-size:0.78rem;">
                                    <span style="flex:1;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;" title="<?= e($li['product_name']) ?>"><?= e($li['product_name']) ?></span>
                                    <input type="number" name="recv_qty[<?= (int)$li['product_id'] ?>]" value="<?= (float)$li['qty'] ?>" min="0" max="<?= (float)$li['qty'] ?>" step="0.01" class="form-control mono" style="width:76px;height:28px;padding:2px 6px;" aria-label="Received qty">
                                </div>
                                <?php endforeach; ?>
                                <button type="submit" class="btn btn-sm btn-success">Receive &amp; Reconcile</button>
                            </form>
                        <?php else: ?>
                            <span class="cell-sub">Finalized</span>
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
