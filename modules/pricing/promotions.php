<?php
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/helpers.php';

use App\Core\Auth;
use App\Core\Flash;
use App\Core\TenantScope;

Auth::requirePermission($pdo, 'products.manage');
$tenantId = TenantScope::id($pdo);

if (is_post()) {
    $fa = $_POST['form_action'] ?? '';
    if ($fa === 'add_promo') {
        $name = trim((string)($_POST['name'] ?? ''));
        $type = in_array($_POST['promo_type'] ?? 'percent', ['percent', 'fixed', 'bundle'], true) ? $_POST['promo_type'] : 'percent';
        $val  = max(0.0, (float)($_POST['discount_value'] ?? 0));
        if ($name !== '' && $val > 0) {
            $pdo->prepare("
                INSERT INTO promotions (tenant_id, name, promo_type, product_id, category_id, discount_value, min_qty, priority, starts_at, ends_at, is_active)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 1)
            ")->execute([
                $tenantId,
                $name,
                $type,
                (int)($_POST['product_id'] ?? 0) ?: null,
                (int)($_POST['category_id'] ?? 0) ?: null,
                $val,
                max(1.0, (float)($_POST['min_qty'] ?? 1)),
                max(1, (int)($_POST['priority'] ?? 10)),
                !empty($_POST['starts_at']) ? $_POST['starts_at'] . ' 00:00:00' : null,
                !empty($_POST['ends_at']) ? $_POST['ends_at'] . ' 23:59:59' : null,
            ]);
            Flash::set('success', "Promotion '{$name}' activated.");
        }
    } elseif ($fa === 'toggle_promo') {
        TenantScope::toggleActive($pdo, 'promotions', (int)($_POST['id'] ?? 0), $tenantId);
        Flash::set('success', 'Promotion status updated.');
    } elseif ($fa === 'add_cust_price') {
        $cid = (int)($_POST['customer_id'] ?? 0);
        $pid = (int)($_POST['product_id'] ?? 0);
        $pr  = (float)($_POST['custom_price'] ?? 0);
        if ($cid > 0 && $pid > 0 && $pr > 0) {
            $pdo->prepare("
                INSERT INTO customer_product_prices (tenant_id, customer_id, product_id, custom_price, valid_until)
                VALUES (?, ?, ?, ?, ?)
                ON DUPLICATE KEY UPDATE custom_price = VALUES(custom_price), valid_until = VALUES(valid_until)
            ")->execute([$tenantId, $cid, $pid, $pr, !empty($_POST['valid_until']) ? $_POST['valid_until'] : null]);
            Flash::set('success', 'Customer-specific contract price saved.');
        }
    }
    redirect('promotions.php');
}

$pSt = $pdo->prepare("SELECT id, name FROM products WHERE is_active = 1 AND tenant_id = ? ORDER BY name ASC");
$pSt->execute([$tenantId]);
$products = $pSt->fetchAll();

$cSt = $pdo->prepare("SELECT id, name FROM categories WHERE is_active = 1 AND tenant_id = ? ORDER BY name ASC");
$cSt->execute([$tenantId]);
$categories = $cSt->fetchAll();

$cuSt = $pdo->prepare("SELECT id, name FROM customers WHERE is_active = 1 AND tenant_id = ? ORDER BY name ASC");
$cuSt->execute([$tenantId]);
$customers = $cuSt->fetchAll();

$prSt = $pdo->prepare("
    SELECT pr.*, p.name AS product_name, c.name AS category_name
    FROM promotions pr
    LEFT JOIN products p ON p.id = pr.product_id
    LEFT JOIN categories c ON c.id = pr.category_id
    WHERE pr.tenant_id = ?
    ORDER BY pr.priority ASC, pr.id DESC
");
$prSt->execute([$tenantId]);
$promos = $prSt->fetchAll();

$cpSt = $pdo->prepare("
    SELECT cpp.*, c.name AS customer_name, p.name AS product_name, p.selling_price AS retail_price
    FROM customer_product_prices cpp
    JOIN customers c ON c.id = cpp.customer_id
    JOIN products p ON p.id = cpp.product_id
    WHERE cpp.tenant_id = ?
    ORDER BY c.name ASC, p.name ASC
");
$cpSt->execute([$tenantId]);
$custPrices = $cpSt->fetchAll();

$pageTitle = page_title('Promotions & Customer Pricing Rules');
include __DIR__ . '/../../includes/header.php';
include __DIR__ . '/../../includes/navbar.php';
?>

<div class="page-head">
    <div>
        <h1 class="page-head__title">Advanced Pricing Engine</h1>
        <p class="page-head__sub">Priority resolution: Customer Contract Price &gt; Time-Limited Promotions &gt; Bulk Tiers &gt; Wholesale / Contractor &gt; Retail</p>
    </div>
    <div class="page-head__actions">
        <a href="bulk_rules.php" class="btn btn-outline-secondary btn-sm">Bulk Volume Tiers</a>
        <a href="<?= BASE_URL ?>/modules/products/index.php" class="btn btn-outline-secondary btn-sm">← Products</a>
    </div>
</div>

<div style="display:grid;grid-template-columns:1fr 1fr;gap:18px;align-items:start;margin-block-end:20px;">
    <section class="card">
        <div class="card-header"><h2 class="card-header__title">Create Time-Limited Promotion / Bundle</h2></div>
        <div class="card-body">
            <form method="post" class="form-grid">
                <?= csrf_field() ?>
                <input type="hidden" name="form_action" value="add_promo">
                <div class="span-2"><label class="form-label" for="pmName">Promotion Name *</label><input id="pmName" type="text" name="name" class="form-control" required placeholder="e.g. Weekend Paint Sale 10% Off"></div>
                <div>
                    <label class="form-label" for="pmType">Rule Type</label>
                    <select id="pmType" name="promo_type" class="form-select">
                        <option value="percent">% Discount</option>
                        <option value="fixed">Fixed Amount Off</option>
                        <option value="bundle">Bundle Unit Price</option>
                    </select>
                </div>
                <div><label class="form-label" for="pmVal">Value (% or <?= CURRENCY ?>) *</label><input id="pmVal" type="number" name="discount_value" class="form-control mono" min="0.01" step="0.01" required></div>
                <div>
                    <label class="form-label" for="pmProd">Specific Product (Optional)</label>
                    <select id="pmProd" name="product_id" class="form-select"><option value="0">— Any Product —</option><?php foreach ($products as $p): ?><option value="<?= (int)$p['id'] ?>"><?= e($p['name']) ?></option><?php endforeach; ?></select>
                </div>
                <div>
                    <label class="form-label" for="pmCat">Or Category (Optional)</label>
                    <select id="pmCat" name="category_id" class="form-select"><option value="0">— All Categories —</option><?php foreach ($categories as $c): ?><option value="<?= (int)$c['id'] ?>"><?= e($c['name']) ?></option><?php endforeach; ?></select>
                </div>
                <div><label class="form-label" for="pmStart">Starts Date</label><input id="pmStart" type="date" name="starts_at" class="form-control" value="<?= date('Y-m-d') ?>"></div>
                <div><label class="form-label" for="pmEnd">Ends Date</label><input id="pmEnd" type="date" name="ends_at" class="form-control" value="<?= date('Y-m-d', strtotime('+14 days')) ?>"></div>
                <div><label class="form-label" for="pmMin">Min Qty</label><input id="pmMin" type="number" name="min_qty" class="form-control mono" min="1" step="1" value="1"></div>
                <div><label class="form-label" for="pmPrio">Priority (1 = Highest)</label><input id="pmPrio" type="number" name="priority" class="form-control mono" min="1" value="10"></div>
                <div class="span-2"><button type="submit" class="btn btn-primary btn-sm">Save Promotion</button></div>
            </form>
        </div>
    </section>

    <section class="card">
        <div class="card-header"><h2 class="card-header__title">Customer-Specific Negotiated Price</h2></div>
        <div class="card-body">
            <form method="post" class="form-grid">
                <?= csrf_field() ?>
                <input type="hidden" name="form_action" value="add_cust_price">
                <div class="span-2">
                    <label class="form-label" for="cpCust">Customer / VIP / Contractor *</label>
                    <select id="cpCust" name="customer_id" class="form-select" required><option value="">— Select Customer —</option><?php foreach ($customers as $c): ?><option value="<?= (int)$c['id'] ?>"><?= e($c['name']) ?></option><?php endforeach; ?></select>
                </div>
                <div class="span-2">
                    <label class="form-label" for="cpProd">Product *</label>
                    <select id="cpProd" name="product_id" class="form-select" required><option value="">— Select Product —</option><?php foreach ($products as $p): ?><option value="<?= (int)$p['id'] ?>"><?= e($p['name']) ?></option><?php endforeach; ?></select>
                </div>
                <div><label class="form-label" for="cpPrice">Contract Unit Price (<?= CURRENCY ?>) *</label><input id="cpPrice" type="number" name="custom_price" class="form-control mono" min="0.01" step="0.01" required></div>
                <div><label class="form-label" for="cpVal">Valid Until (Optional)</label><input id="cpVal" type="date" name="valid_until" class="form-control"></div>
                <div class="span-2"><button type="submit" class="btn btn-dark btn-sm">Save Contract Price</button></div>
            </form>
        </div>
    </section>
</div>

<div style="display:grid;grid-template-columns:1.1fr 1fr;gap:18px;align-items:start;">
    <section class="card">
        <div class="card-header"><h2 class="card-header__title">Promotional Rules</h2><span class="toolbar-meta"><?= count($promos) ?> rules</span></div>
        <div class="table-responsive">
            <table class="table">
                <thead><tr><th>Promo</th><th>Scope</th><th>Discount</th><th>Status</th><th></th></tr></thead>
                <tbody>
                    <?php if (empty($promos)): ?>
                    <tr><td colspan="5" style="text-align:center;color:var(--muted);padding:20px;">No promotions configured.</td></tr>
                    <?php else: foreach ($promos as $pr): ?>
                    <tr>
                        <td><div class="cell-primary"><?= e($pr['name']) ?></div><div class="cell-sub mono">Prio #<?= (int)$pr['priority'] ?> · Min <?= format_qty($pr['min_qty']) ?></div></td>
                        <td><?= e($pr['product_name'] ?: ($pr['category_name'] ?: 'Store-wide')) ?></td>
                        <td class="mono cell-primary"><?= $pr['promo_type'] === 'percent' ? format_qty($pr['discount_value']) . '% off' : format_money($pr['discount_value']) ?></td>
                        <td><?= active_badge($pr['is_active']) ?></td>
                        <td><?= post_action_btn('promotions.php', ['form_action' => 'toggle_promo', 'id' => (int)$pr['id']], 'Toggle', 'btn btn-sm btn-secondary') ?></td>
                    </tr>
                    <?php endforeach; endif; ?>
                </tbody>
            </table>
        </div>
    </section>

    <section class="card">
        <div class="card-header"><h2 class="card-header__title">Customer Contract Prices</h2><span class="toolbar-meta"><?= count($custPrices) ?> overrides</span></div>
        <div class="table-responsive">
            <table class="table">
                <thead><tr><th>Customer</th><th>Product</th><th style="text-align:end;">Contract vs Retail</th></tr></thead>
                <tbody>
                    <?php if (empty($custPrices)): ?>
                    <tr><td colspan="3" style="text-align:center;color:var(--muted);padding:20px;">No customer contract prices set.</td></tr>
                    <?php else: foreach ($custPrices as $cp): ?>
                    <tr>
                        <td class="cell-primary"><?= e($cp['customer_name']) ?></td>
                        <td><?= e($cp['product_name']) ?></td>
                        <td class="cell-num"><strong style="color:var(--primary);"><?= format_money($cp['custom_price']) ?></strong> <span class="cell-sub">vs <?= format_money($cp['retail_price']) ?></span></td>
                    </tr>
                    <?php endforeach; endif; ?>
                </tbody>
            </table>
        </div>
    </section>
</div>

<?php include __DIR__ . '/../../includes/footer.php'; ?>
