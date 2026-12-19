<?php
/**
 * Public-Facing Hardware Store Online Product Catalogue & Ordering.
 * Security: NEVER queries or renders cost_price, profit margins, or internal user data.
 */
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/helpers.php';

use App\Core\CustomerPortalAuth;
use App\Core\Flash;
use App\Services\OnlineOrderService;
use App\Services\QuotationService;

$tenantId = 1; // Default storefront tenant (or resolved via ?store=slug)
if (!empty($_GET['store'])) {
    $tSt = $pdo->prepare("SELECT id FROM tenants WHERE slug = ? AND status IN ('active','trial') LIMIT 1");
    $tSt->execute([trim((string)$_GET['store'])]);
    $foundTid = (int)$tSt->fetchColumn();
    if ($foundTid > 0) $tenantId = $foundTid;
}

$portalUser = CustomerPortalAuth::current();

$bSt = $pdo->prepare("SELECT id, name, code, address, phone FROM branches WHERE tenant_id = ? AND is_active = 1 ORDER BY is_default DESC, name ASC");
$bSt->execute([$tenantId]);
$branches = $bSt->fetchAll();

$branchId = (int)($_GET['branch_id'] ?? $_POST['branch_id'] ?? ($branches[0]['id'] ?? 0));

// Cart stored in session
$_SESSION['store_cart'] ??= [];

if (is_post()) {
    $act = (string)($_POST['action'] ?? '');
    try {
        if ($act === 'add_cart') {
            $pid = (int)($_POST['product_id'] ?? 0);
            $qty = max(1.0, (float)($_POST['qty'] ?? 1));
            if ($pid > 0) {
                $_SESSION['store_cart'][$pid] = ($_SESSION['store_cart'][$pid] ?? 0.0) + $qty;
                Flash::set('success', 'Item added to your order cart.');
            }
        } elseif ($act === 'remove_cart') {
            unset($_SESSION['store_cart'][(int)($_POST['product_id'] ?? 0)]);
        } elseif ($act === 'clear_cart') {
            $_SESSION['store_cart'] = [];
        } elseif ($act === 'place_order') {
            $items = [];
            foreach ($_SESSION['store_cart'] as $pid => $qty) {
                $items[] = ['product_id' => (int)$pid, 'qty' => (float)$qty];
            }
            $res = OnlineOrderService::createOrder($pdo, [
                'branch_id'        => $branchId,
                'customer_id'      => $portalUser['customer_id'] ?? null,
                'customer_name'    => trim((string)($_POST['customer_name'] ?? ($portalUser['name'] ?? ''))),
                'customer_phone'   => trim((string)($_POST['customer_phone'] ?? '')),
                'customer_email'   => trim((string)($_POST['customer_email'] ?? ($portalUser['email'] ?? ''))),
                'fulfillment_type' => (string)($_POST['fulfillment_type'] ?? 'collection'),
                'delivery_address' => trim((string)($_POST['delivery_address'] ?? '')),
                'payment_policy'   => (string)($_POST['payment_policy'] ?? 'Pay on Delivery / Collection'),
                'notes'            => trim((string)($_POST['notes'] ?? '')),
                'items'            => $items,
            ], $tenantId);
            $_SESSION['store_cart'] = [];
            Flash::set('success', "Order {$res['order_number']} submitted! Status: Pending Store Confirmation.");
        } elseif ($act === 'request_quote') {
            $items = [];
            foreach ($_SESSION['store_cart'] as $pid => $qty) {
                $pSt = $pdo->prepare("SELECT selling_price FROM products WHERE id = ? AND tenant_id = ? AND is_public = 1");
                $pSt->execute([(int)$pid, $tenantId]);
                $up = (float)$pSt->fetchColumn();
                if ($up > 0) {
                    $items[] = ['product_id' => (int)$pid, 'qty' => (float)$qty, 'unit_price' => $up];
                }
            }
            if (empty($items)) {
                throw new RuntimeException('Add products to your cart before requesting a Quotation / BOQ.');
            }
            $qRes = QuotationService::create($pdo, [
                'customer_id'    => $portalUser['customer_id'] ?? null,
                'customer_name'  => trim((string)($_POST['customer_name'] ?? ($portalUser['name'] ?? 'Online Visitor'))),
                'customer_phone' => trim((string)($_POST['customer_phone'] ?? '')),
                'valid_until'    => date('Y-m-d', strtotime('+14 days')),
                'status'         => 'pending',
                'notes'          => 'Online Quotation Request: ' . trim((string)($_POST['notes'] ?? '')),
                'items'          => $items,
            ], 0, $tenantId);
            $_SESSION['store_cart'] = [];
            Flash::set('success', "Quotation request {$qRes['quote_number']} submitted! Our sales desk will review and respond.");
        }
    } catch (Throwable $e) {
        Flash::set('danger', $e->getMessage());
    }
    redirect('index.php?branch_id=' . $branchId);
}

$search = trim((string)($_GET['q'] ?? ''));
$catId  = (int)($_GET['category_id'] ?? 0);
$brandId = (int)($_GET['brand_id'] ?? 0);

$catSt = $pdo->prepare("SELECT id, name FROM categories WHERE tenant_id = ? AND is_active = 1 ORDER BY name ASC");
$catSt->execute([$tenantId]);
$categories = $catSt->fetchAll();

$brSt = $pdo->prepare("SELECT id, name FROM brands WHERE tenant_id = ? AND is_active = 1 ORDER BY name ASC");
$brSt->execute([$tenantId]);
$brands = $brSt->fetchAll();

$where = "p.tenant_id = ? AND p.is_active = 1 AND p.is_public = 1 AND COALESCE(bpp.is_available, 1) = 1";
$params = [$branchId, $tenantId];
if ($catId > 0) {
    $where .= " AND p.category_id = ?";
    $params[] = $catId;
}
if ($brandId > 0) {
    $where .= " AND p.brand_id = ?";
    $params[] = $brandId;
}
if ($search !== '') {
    $where .= " AND (p.name LIKE ? OR p.sku LIKE ? OR p.specifications LIKE ?)";
    $like = '%' . $search . '%';
    $params[] = $like;
    $params[] = $like;
    $params[] = $like;
}

$pSt = $pdo->prepare("
    SELECT p.id, p.name, p.sku, COALESCE(bpp.selling_price, p.selling_price) AS public_price,
           p.stock_qty, p.reorder_level, p.dimensions, p.specifications, p.public_description, p.image_path, p.is_featured,
           c.name AS category_name, b.name AS brand_name, COALESCE(u.short_name, 'pcs') AS unit_short
    FROM products p
    LEFT JOIN branch_product_prices bpp ON bpp.product_id = p.id AND bpp.branch_id = ? AND bpp.tenant_id = p.tenant_id
    LEFT JOIN categories c ON c.id = p.category_id
    LEFT JOIN brands b ON b.id = p.brand_id
    LEFT JOIN units u ON u.id = p.unit_id
    WHERE {$where}
    ORDER BY p.is_featured DESC, p.name ASC
    LIMIT 60
");
$pSt->execute($params);
$products = $pSt->fetchAll();

// Hydrate cart summary
$cartRows = [];
$cartSubtotal = 0.0;
if (!empty($_SESSION['store_cart'])) {
    $cIds = array_map('intval', array_keys($_SESSION['store_cart']));
    $ph = implode(',', array_fill(0, count($cIds), '?'));
    $cs = $pdo->prepare("
        SELECT p.id, p.name, COALESCE(bpp.selling_price, p.selling_price) AS public_price
        FROM products p
        LEFT JOIN branch_product_prices bpp ON bpp.product_id = p.id AND bpp.branch_id = ? AND bpp.tenant_id = p.tenant_id
        WHERE p.tenant_id = ? AND p.id IN ({$ph})
    ");
    $cs->execute(array_merge([$branchId, $tenantId], $cIds));
    foreach ($cs->fetchAll() as $cr) {
        $q = (float)($_SESSION['store_cart'][(int)$cr['id']] ?? 0);
        $lt = $q * (float)$cr['public_price'];
        $cartSubtotal += $lt;
        $cartRows[] = ['id' => (int)$cr['id'], 'name' => $cr['name'], 'qty' => $q, 'price' => (float)$cr['public_price'], 'total' => $lt];
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= e(APP_NAME) ?> — Online Hardware Catalogue</title>
    <link rel="stylesheet" href="<?= BASE_URL ?>/assets/css/bootstrap.min.css">
    <link rel="stylesheet" href="<?= BASE_URL ?>/assets/css/style.css?v=2">
</head>
<body style="background:var(--bg);color:var(--text);">
<header class="site-header">
    <div class="header-inner">
        <a class="site-brand" href="index.php">
            <span><?= e(APP_NAME) ?><span class="site-brand__sub">Online Hardware Catalogue</span></span>
        </a>
        <div style="display:flex;gap:8px;align-items:center;">
            <a href="portal.php" class="btn btn-sm btn-primary"><?= $portalUser ? 'My Portal (' . e($portalUser['name']) . ')' : 'Customer Portal / Sign In' ?></a>
            <a href="<?= BASE_URL ?>/modules/auth/login.php" class="btn btn-sm btn-outline-secondary">Staff Login</a>
        </div>
    </div>
</header>

<main class="app-main">
    <div class="app-container">
        <?php render_flashes(); ?>

        <section class="card" style="margin-block-end:18px;">
            <div class="card-body">
                <form method="get" style="display:flex;gap:10px;flex-wrap:wrap;align-items:end;">
                    <div style="flex:2;min-width:180px;">
                        <label class="form-label">Search Materials</label>
                        <input type="search" name="q" value="<?= e($search) ?>" class="form-control" placeholder="Cement, cables, steel bars, paint...">
                    </div>
                    <div style="min-width:160px;">
                        <label class="form-label">Preferred Branch</label>
                        <select name="branch_id" class="form-select">
                            <?php foreach ($branches as $br): ?>
                            <option value="<?= (int)$br['id'] ?>" <?= (int)$br['id'] === $branchId ? 'selected' : '' ?>><?= e($br['name']) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div style="min-width:150px;">
                        <label class="form-label">Category</label>
                        <select name="category_id" class="form-select">
                            <option value="0">All Categories</option>
                            <?php foreach ($categories as $c): ?>
                            <option value="<?= (int)$c['id'] ?>" <?= (int)$c['id'] === $catId ? 'selected' : '' ?>><?= e($c['name']) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div style="min-width:140px;">
                        <label class="form-label">Brand</label>
                        <select name="brand_id" class="form-select">
                            <option value="0">All Brands</option>
                            <?php foreach ($brands as $b): ?>
                            <option value="<?= (int)$b['id'] ?>" <?= (int)$b['id'] === $brandId ? 'selected' : '' ?>><?= e($b['name']) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <button type="submit" class="btn btn-dark">Filter</button>
                </form>
            </div>
        </section>

        <div style="display:grid;grid-template-columns:minmax(0,1fr) 340px;gap:18px;align-items:start;">
            <!-- Product Grid -->
            <div style="display:grid;grid-template-columns:repeat(auto-fill,minmax(220px,1fr));gap:14px;">
                <?php if (empty($products)): ?>
                <div class="card" style="grid-column:1/-1;"><div class="empty-state"><div class="empty-state__title">No matching products available</div></div></div>
                <?php else: foreach ($products as $p):
                    $inStock = (float)$p['stock_qty'] > 0;
                    $low = $inStock && (float)$p['stock_qty'] <= (float)$p['reorder_level'];
                ?>
                <article class="card" style="display:flex;flex-direction:column;justify-content:space-between;">
                    <div class="card-body">
                        <?php if (!empty($p['image_path'])): ?>
                        <img src="<?= BASE_URL . '/' . e($p['image_path']) ?>" alt="<?= e($p['name']) ?>" style="width:100%;height:130px;object-fit:cover;border-radius:8px;margin-bottom:10px;">
                        <?php endif; ?>
                        <div style="display:flex;justify-content:space-between;gap:6px;margin-bottom:4px;">
                            <span class="sku-chip"><?= e($p['category_name'] ?: 'Hardware') ?></span>
                            <span class="status-badge <?= $inStock ? ($low ? 'status-badge--warning' : 'status-badge--success') : 'status-badge--danger' ?>">
                                <?= $inStock ? ($low ? 'Limited' : 'In Stock') : 'Out of Stock' ?>
                            </span>
                        </div>
                        <h3 style="font-size:0.98rem;margin:6px 0 4px;"><?= e($p['name']) ?></h3>
                        <?php if ($p['brand_name'] || $p['dimensions']): ?>
                        <div class="cell-sub"><?= e(trim(($p['brand_name'] ?? '') . ' ' . ($p['dimensions'] ?? ''))) ?></div>
                        <?php endif; ?>
                        <?php if ($p['public_description'] || $p['specifications']): ?>
                        <div class="cell-sub" style="margin-top:4px;"><?= e(mb_substr((string)($p['public_description'] ?: $p['specifications']), 0, 90)) ?></div>
                        <?php endif; ?>
                        <div class="mono" style="font-size:1.1rem;font-weight:700;color:var(--primary);margin-top:10px;">
                            <?= format_money($p['public_price']) ?> <span style="font-size:0.76rem;color:var(--muted);">/ <?= e($p['unit_short']) ?></span>
                        </div>
                    </div>
                    <div style="padding:0 16px 14px;">
                        <form method="post" style="display:flex;gap:6px;">
                            <?= csrf_field() ?>
                            <input type="hidden" name="action" value="add_cart">
                            <input type="hidden" name="branch_id" value="<?= $branchId ?>">
                            <input type="hidden" name="product_id" value="<?= (int)$p['id'] ?>">
                            <input type="number" name="qty" value="1" min="1" step="1" class="form-control mono" style="width:72px;height:34px;" <?= $inStock ? '' : 'disabled' ?>>
                            <button type="submit" class="btn btn-sm btn-primary" style="flex:1;" <?= $inStock ? '' : 'disabled' ?>>Add to Cart</button>
                        </form>
                    </div>
                </article>
                <?php endforeach; endif; ?>
            </div>

            <!-- Online Cart & Checkout / Quote Request -->
            <aside class="card" style="position:sticky;top:76px;">
                <div class="card-header">
                    <h2 class="card-header__title">Order Cart (<?= count($cartRows) ?>)</h2>
                    <?php if (!empty($cartRows)): ?>
                    <?= post_action_btn('index.php?branch_id=' . $branchId, ['action' => 'clear_cart'], 'Clear', 'btn btn-sm btn-outline-secondary') ?>
                    <?php endif; ?>
                </div>
                <div class="card-body">
                    <?php if (empty($cartRows)): ?>
                    <div class="cell-sub">Add materials from the catalogue to place an online order or request a formal Quotation / BOQ.</div>
                    <?php else: ?>
                    <?php foreach ($cartRows as $cr): ?>
                    <div style="display:flex;justify-content:space-between;align-items:center;padding:6px 0;border-bottom:1px solid var(--border);font-size:0.86rem;">
                        <div>
                            <div><?= e($cr['name']) ?></div>
                            <div class="cell-sub mono"><?= format_qty($cr['qty']) ?> &times; <?= format_money($cr['price']) ?></div>
                        </div>
                        <div style="display:flex;align-items:center;gap:6px;">
                            <strong class="mono"><?= format_money($cr['total']) ?></strong>
                            <?= post_action_btn('index.php?branch_id=' . $branchId, ['action' => 'remove_cart', 'product_id' => $cr['id']], '&times;', 'btn btn-sm btn-outline-secondary') ?>
                        </div>
                    </div>
                    <?php endforeach; ?>
                    <div style="display:flex;justify-content:space-between;font-size:1.05rem;font-weight:700;margin:12px 0;">
                        <span>Estimated Total</span>
                        <span class="mono" style="color:var(--primary);"><?= format_money($cartSubtotal) ?></span>
                    </div>

                    <form method="post">
                        <?= csrf_field() ?>
                        <input type="hidden" name="branch_id" value="<?= $branchId ?>">
                        <div class="mb-2">
                            <label class="form-label">Full Name *</label>
                            <input type="text" name="customer_name" class="form-control" required value="<?= e($portalUser['name'] ?? '') ?>">
                        </div>
                        <div class="mb-2">
                            <label class="form-label">Phone Number *</label>
                            <input type="tel" name="customer_phone" class="form-control mono" required>
                        </div>
                        <div class="mb-2">
                            <label class="form-label">Email</label>
                            <input type="email" name="customer_email" class="form-control" value="<?= e($portalUser['email'] ?? '') ?>">
                        </div>
                        <div class="mb-2">
                            <label class="form-label">Fulfillment</label>
                            <select name="fulfillment_type" class="form-select">
                                <option value="collection">Branch Collection</option>
                                <option value="delivery">Site / Home Delivery</option>
                            </select>
                        </div>
                        <div class="mb-2">
                            <label class="form-label">Delivery Address (if delivery)</label>
                            <input type="text" name="delivery_address" class="form-control" placeholder="Site address">
                        </div>
                        <div class="mb-2">
                            <label class="form-label">Payment Policy</label>
                            <select name="payment_policy" class="form-select">
                                <option value="Pay on Delivery / Collection">Pay on Delivery / Collection</option>
                                <option value="Bank Transfer on Confirmation">Bank Transfer on Confirmation</option>
                                <option value="Approved Credit Account">Approved Credit Account</option>
                            </select>
                        </div>
                        <div class="mb-3">
                            <label class="form-label">Order / BOQ Notes</label>
                            <input type="text" name="notes" class="form-control" placeholder="Preferred date or project ref">
                        </div>
                        <div style="display:flex;flex-direction:column;gap:8px;">
                            <button type="submit" name="action" value="place_order" class="btn btn-primary">Submit Online Order</button>
                            <button type="submit" name="action" value="request_quote" class="btn btn-outline-secondary">Request Quotation Instead</button>
                        </div>
                    </form>
                    <?php endif; ?>
                </div>
            </aside>
        </div>
    </div>
</main>
</body>
</html>
