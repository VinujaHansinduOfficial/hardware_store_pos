<?php
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/helpers.php';

use App\Core\Auth;
use App\Core\ErrorHandler;
use App\Core\Flash;
use App\Core\TenantScope;
use App\Services\ReturnService;

Auth::requirePermission($pdo, 'returns.manage');
$tenantId = TenantScope::id($pdo);
$isManagerOrAdmin = in_array(strtolower((string)(Auth::user()['role_name'] ?? '')), ['admin', 'manager'], true);

$saleId = (int)($_GET['sale_id'] ?? $_POST['sale_id'] ?? 0);

if (is_post() && $saleId > 0) {
    $returnQtys = $_POST['return_qty'] ?? [];
    $reason     = trim($_POST['reason'] ?? '');
    $restock    = isset($_POST['restock']);
    $managerPin = trim((string)($_POST['manager_pin'] ?? ''));

    try {
        $refunded = ReturnService::processReturn(
            $pdo,
            $saleId,
            $returnQtys,
            $reason,
            $restock,
            Auth::id(),
            $tenantId,
            $managerPin,
            !$isManagerOrAdmin
        );
        Flash::set('success', 'Return processed! Refunded ' . format_money($refunded) . ($restock ? ' and restocked inventory.' : '.'));
        redirect('refund_return.php?sale_id=' . $saleId);
    } catch (RuntimeException $e) {
        Flash::set('danger', $e->getMessage());
        redirect('refund_return.php?sale_id=' . $saleId);
    } catch (Throwable $e) {
        ErrorHandler::log('RETURN_ERR', $e->getMessage());
        Flash::set('danger', 'Unable to process return. Please try again.');
        redirect('refund_return.php?sale_id=' . $saleId);
    }
}

$sale = $saleId > 0 ? ReturnService::getSaleWithReturnables($pdo, $saleId, $tenantId) : null;

$rStmt = $pdo->prepare("
    SELECT r.*, p.name AS product_name, p.sku, usr.full_name AS staff_name
    FROM returns r
    LEFT JOIN products p ON p.id = r.product_id
    LEFT JOIN users usr ON usr.id = r.user_id
    WHERE r.tenant_id = ?
    ORDER BY r.return_date DESC, r.id DESC
    LIMIT 60
");
$rStmt->execute([$tenantId]);
$recentReturns = $rStmt->fetchAll();

$pageTitle = page_title('Returns & Refunds');
include __DIR__ . '/../../includes/header.php';
include __DIR__ . '/../../includes/navbar.php';
?>

<div class="page-head">
    <div>
        <h1 class="page-head__title">Returns &amp; Refunds</h1>
        <p class="page-head__sub">Look up an invoice, refund items, and automatically restock returned hardware</p>
    </div>
    <div class="page-head__actions">
        <a href="<?= BASE_URL ?>/modules/purchases/history.php" class="btn btn-outline-secondary btn-sm">Sales History</a>
        <a href="pos.php" class="btn btn-primary btn-sm">Open POS</a>
    </div>
</div>

<!-- Invoice Lookup -->
<section class="card" style="margin-block-end:18px;">
    <div class="card-body">
        <form method="get" style="display:flex;gap:10px;align-items:end;flex-wrap:wrap;">
            <div style="flex:1;max-inline-size:320px;">
                <label class="form-label" for="lookupSaleId">Invoice / Sale ID</label>
                <input id="lookupSaleId" type="number" min="1" name="sale_id" class="form-control mono" value="<?= $saleId ?: '' ?>" placeholder="e.g. 12" required>
            </div>
            <button type="submit" class="btn btn-primary">Find Sale</button>
        </form>
    </div>
</section>

<?php if ($saleId > 0 && !$sale): ?>
<div class="alert alert-warning">Sale #<?= str_pad((string)$saleId, 5, '0', STR_PAD_LEFT) ?> was not found.</div>
<?php elseif ($sale): ?>
<section class="card" style="margin-block-end:22px;">
    <div class="card-header">
        <h2 class="card-header__title">
            Sale #<?= str_pad((string)$sale['id'], 5, '0', STR_PAD_LEFT) ?> &middot;
            <?= $sale['customer_name'] ? e($sale['customer_name']) : 'Walk-in' ?> &middot;
            <?= date('d M Y, H:i', strtotime($sale['sale_date'])) ?>
        </h2>
        <span class="sku-chip"><?= e($sale['payment_method']) ?> &middot; <?= ucfirst(str_replace('_', ' ', e($sale['status']))) ?></span>
    </div>

    <form method="post">
        <input type="hidden" name="sale_id" value="<?= (int)$sale['id'] ?>">
        <div class="table-responsive">
            <table class="table">
                <thead>
                    <tr>
                        <th>Product</th>
                        <th style="text-align:end;">Sold</th>
                        <th style="text-align:end;">Returned</th>
                        <th style="text-align:end;">Returnable</th>
                        <th style="text-align:end;">Unit Net</th>
                        <th style="width:140px;">Return Qty</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($sale['items'] as $item):
                        $rem = max(0.0, (float)$item['qty'] - (float)$item['already_returned']);
                        $unitNet = (float)$item['qty'] > 0 ? ((float)$item['line_total'] / (float)$item['qty']) : (float)$item['unit_price'];
                    ?>
                    <tr>
                        <td>
                            <div class="cell-primary"><?= e($item['product_name']) ?></div>
                            <?php if ($item['sku']): ?><div class="cell-sub mono"><?= e($item['sku']) ?></div><?php endif; ?>
                        </td>
                        <td class="cell-num"><?= format_qty($item['qty']) ?> <?= e($item['unit_label'] ?? '') ?></td>
                        <td class="cell-num" style="color:var(--danger);"><?= format_qty($item['already_returned']) ?></td>
                        <td class="cell-num cell-primary"><?= format_qty($rem) ?></td>
                        <td class="cell-num"><?= format_money($unitNet) ?></td>
                        <td>
                            <input type="number" name="return_qty[<?= (int)$item['product_id'] ?>]"
                                   class="form-control mono" min="0" max="<?= $rem ?>" step="0.01" value="0"
                                   <?= $rem <= 0 ? 'disabled' : '' ?>>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>

        <div class="card-body" style="border-block-start:1px solid var(--border);">
            <div class="form-grid">
                <div>
                    <label class="form-label" for="retReason">Return Reason *</label>
                    <input id="retReason" type="text" name="reason" class="form-control" required placeholder="e.g. Wrong pipe diameter, defective switch">
                </div>
                <div style="display:flex;align-items:center;gap:10px;padding-top:24px;">
                    <input id="retRestock" type="checkbox" name="restock" value="1" checked style="width:18px;height:18px;accent-color:var(--primary);">
                    <label for="retRestock" style="font-size:0.88rem;font-weight:600;margin:0;cursor:pointer;">Restock returned items back into sellable inventory</label>
                </div>
                <?php if (!$isManagerOrAdmin): ?>
                <div>
                    <label class="form-label" for="retPin">Manager Approval PIN *</label>
                    <input id="retPin" type="password" name="manager_pin" class="form-control mono" inputmode="numeric" minlength="4" maxlength="10" required placeholder="4-6 digit Manager PIN" autocomplete="off">
                </div>
                <?php endif; ?>
                <div class="span-2" style="display:flex;gap:10px;flex-wrap:wrap;align-items:center;">
                    <button type="submit" class="btn btn-danger">Process Return &amp; Refund</button>
                    <a href="pos.php?exchange_of=<?= (int)$sale['id'] ?><?= !empty($sale['customer_id']) ? '&customer_id=' . (int)$sale['customer_id'] : '' ?>" class="btn btn-primary">Issue Product Exchange in POS →</a>
                </div>
            </div>
        </div>
    </form>
</section>
<?php endif; ?>

<!-- Recent Returns Log -->
<section class="card">
    <div class="card-header">
        <h2 class="card-header__title">Recent Returns &amp; Refunds</h2>
        <span class="toolbar-meta"><?= count($recentReturns) ?> entries</span>
    </div>
    <?php if (empty($recentReturns)): ?>
    <div class="empty-state">
        <div class="empty-state__title">No returns recorded yet</div>
        <div class="empty-state__desc">Processed customer returns and refunds will be logged here.</div>
    </div>
    <?php else: ?>
    <div class="table-responsive" tabindex="0" role="region" aria-label="Returns history">
        <table class="table table-stack">
            <thead>
                <tr>
                    <th>Date</th>
                    <th>Sale #</th>
                    <th>Product</th>
                    <th style="text-align:end;">Qty</th>
                    <th style="text-align:end;">Refunded</th>
                    <th>Inventory</th>
                    <th>Reason</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($recentReturns as $r): ?>
                <tr>
                    <td data-label="Date" class="mono" style="color:var(--muted);font-size:0.8rem;"><?= date('d M Y, H:i', strtotime($r['return_date'])) ?></td>
                    <td data-label="Sale #" class="mono"><a href="receipt.php?sale_id=<?= (int)$r['sale_id'] ?>">#<?= str_pad((string)$r['sale_id'], 5, '0', STR_PAD_LEFT) ?></a></td>
                    <td data-label="Product" class="cell-primary"><?= e($r['product_name'] ?? 'Product') ?></td>
                    <td data-label="Qty" class="cell-num"><?= format_qty($r['qty']) ?></td>
                    <td data-label="Refunded" class="cell-num" style="color:var(--danger);font-weight:700;"><?= format_money($r['refund_amount']) ?></td>
                    <td data-label="Inventory">
                        <?= !empty($r['restocked']) ? '<span class="status-badge status-badge--success">Restocked</span>' : '<span class="status-badge status-badge--muted">Not Restocked</span>' ?>
                    </td>
                    <td data-label="Reason">
                        <div><?= e($r['reason'] ?: '—') ?></div>
                        <?php if (!empty($r['staff_name'])): ?><div class="cell-sub">By <?= e($r['staff_name']) ?></div><?php endif; ?>
                    </td>
                </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <?php endif; ?>
</section>

<?php include __DIR__ . '/../../includes/footer.php'; ?>
