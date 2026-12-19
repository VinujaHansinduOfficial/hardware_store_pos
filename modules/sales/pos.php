<?php
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/helpers.php';

use App\Core\Auth;
use App\Core\TenantScope;
use App\Services\PricingService;
use App\Services\QuotationService;
use App\Services\SaleService;
use App\Services\UnitService;
use App\Services\WarehouseService;

Auth::requirePermission($pdo, 'pos.access');
$tenantId       = TenantScope::id($pdo);
$activeBranchId = Auth::activeBranchId($pdo);
$defaultWhId    = WarehouseService::getDefaultWarehouseId($pdo, $activeBranchId);
$storeTaxRate   = SaleService::getStoreTaxRate($pdo, $tenantId);
$maxDiscPct     = Auth::maxDiscountPercent($pdo);

$whStmt = $pdo->prepare("
    SELECT w.id, w.name, b.name AS branch_name
    FROM warehouses w
    JOIN branches b ON b.id = w.branch_id
    WHERE w.is_active = 1 AND w.tenant_id = ?
    ORDER BY (w.id = ?) DESC, w.name ASC
");
$whStmt->execute([$tenantId, $defaultWhId]);
$warehouses = $whStmt->fetchAll();

$pStmt = $pdo->prepare("
    SELECT p.id, p.name, p.sku, p.barcode, p.category_id, p.unit_id,
           p.selling_price, p.wholesale_price, p.contractor_price, p.min_selling_price, p.wholesale_min_qty,
           p.stock_qty, p.reorder_level, p.tax_rate,
           COALESCE(b.name, '') AS brand_name,
           COALESCE(u.short_name, 'pcs') AS unit_short
    FROM products p
    LEFT JOIN brands b ON b.id = p.brand_id
    LEFT JOIN units u  ON u.id = p.unit_id
    WHERE p.is_active = 1 AND p.tenant_id = ?
    ORDER BY p.name ASC
");
$pStmt->execute([$tenantId]);
$products = $pStmt->fetchAll();

$cStmt = $pdo->prepare("SELECT id, name FROM categories WHERE is_active = 1 AND tenant_id = ? ORDER BY name");
$cStmt->execute([$tenantId]);
$categories = $cStmt->fetchAll();

$cuStmt = $pdo->prepare("SELECT id, name, customer_type, company_name, phone, outstanding_balance, credit_limit, contractor_discount_pct FROM customers WHERE is_active = 1 AND tenant_id = ? ORDER BY name");
$cuStmt->execute([$tenantId]);
$customers = $cuStmt->fetchAll();

$prStmt = $pdo->prepare("SELECT cp.id, cp.customer_id, cp.project_name FROM contractor_projects cp JOIN customers c ON c.id = cp.customer_id WHERE cp.status = 'active' AND c.tenant_id = ? ORDER BY cp.project_name ASC");
$prStmt->execute([$tenantId]);
$projects = $prStmt->fetchAll();

$productUnitsMap = UnitService::getAllProductUnitsMap($pdo, $tenantId);
$bulkRulesMap    = PricingService::getAllBulkRulesMap($pdo, $tenantId);
$variantsMap     = PricingService::getAllVariantsMap($pdo, $tenantId);

$hcStmt = $pdo->prepare("SELECT COUNT(*) FROM held_bills WHERE tenant_id = ?");
$hcStmt->execute([$tenantId]);
$heldCount = (int)$hcStmt->fetchColumn();

// Check open cashier shift
$openShift = null;
try {
    $osStmt = $pdo->prepare("SELECT id, opening_float, opened_at FROM shifts WHERE tenant_id = ? AND user_id = ? AND status = 'open' ORDER BY id DESC LIMIT 1");
    $osStmt->execute([$tenantId, Auth::id()]);
    $openShift = $osStmt->fetch() ?: null;
} catch (\Throwable $e) {}

// Resume held bill OR convert quotation OR preselect contractor/project
$resumedBill  = null;
$resumeId     = (int)($_GET['resume_id'] ?? 0);
$quoteId      = (int)($_GET['quote_id'] ?? 0);
$exchangeOfId = (int)($_GET['exchange_of'] ?? 0);
$preCustId    = (int)($_GET['customer_id'] ?? 0);
$preProjId    = (int)($_GET['project_id'] ?? 0);

if ($resumeId > 0) {
    $hStmt = $pdo->prepare("SELECT * FROM held_bills WHERE id = ? AND tenant_id = ?");
    $hStmt->execute([$resumeId, $tenantId]);
    $hb = $hStmt->fetch();
    if ($hb) $resumedBill = json_decode($hb['bill_data'], true);
} elseif ($quoteId > 0) {
    $qt = QuotationService::getWithItems($pdo, $quoteId);
    if ($qt && $qt['status'] !== 'converted') {
        $qCust = ['id' => 0, 'name' => $qt['customer_name'], 'outstanding' => 0, 'type' => 'retail', 'discPct' => 0];
        if (!empty($qt['customer_id'])) {
            foreach ($customers as $c) {
                if ((int)$c['id'] === (int)$qt['customer_id']) {
                    $qCust = [
                        'id'          => (int)$c['id'],
                        'name'        => $c['name'],
                        'outstanding' => (float)$c['outstanding_balance'],
                        'type'        => $c['customer_type'] ?? 'retail',
                        'discPct'     => (float)($c['contractor_discount_pct'] ?? 0),
                    ];
                    break;
                }
            }
        }
        $resumedBill = [
            'fromQuote'    => $qt['quote_number'],
            'customer'     => $qCust,
            'billDiscount' => (float)$qt['discount'],
            'items'        => array_map(fn($it) => [
                'id'           => (int)$it['product_id'],
                'name'         => $it['product_name'],
                'variantId'    => 0,
                'variantName'  => '',
                'unitId'       => (int)($it['unit_id'] ?? 0),
                'unitLabel'    => $it['unit_label'] ?: 'pcs',
                'factor'       => 1,
                'basePrice'    => (float)$it['unit_price'],
                'price'        => (float)$it['unit_price'],
                'qty'          => (float)$it['qty'],
                'itemDiscount' => (float)$it['item_discount'],
                'stock'        => (float)$it['stock_qty'],
            ], $qt['items']),
        ];
    }
}

$pageTitle = page_title('POS — New Sale');
include __DIR__ . '/../../includes/header.php';
include __DIR__ . '/../../includes/navbar.php';
?>

<style>
.pos-wrap { display: grid; grid-template-columns: minmax(0, 1fr) 390px; gap: 18px; align-items: start; }
.pos-left { display: flex; flex-direction: column; gap: 16px; min-width: 0; }

.tier-switch {
    display: inline-flex;
    background: var(--bg-2);
    border: 1.5px solid var(--border);
    border-radius: var(--radius-pill);
    padding: 2px;
}
.tier-btn {
    border: none;
    background: transparent;
    padding: 5px 13px;
    border-radius: var(--radius-pill);
    font-size: 0.78rem;
    font-weight: 700;
    color: var(--ink-secondary);
    cursor: pointer;
    transition: all var(--trans);
}
.tier-btn.active { background: var(--dark); color: #fff; }
.tier-btn.active.wholesale { background: var(--primary); color: #fff; }

.pos-search-row { display: flex; gap: 8px; margin-block-end: 12px; }
.pos-search-bar { position: relative; flex: 1; }
.pos-search-bar svg { position: absolute; inset-inline-start: 13px; inset-block-start: 50%; transform: translateY(-50%); width: 17px; height: 17px; color: var(--muted); pointer-events: none; }
#productSearch { padding-inline: 40px 68px; height: 44px; font-size: 0.94rem; }
.pos-kbd-hint { position: absolute; inset-inline-end: 10px; inset-block-start: 50%; transform: translateY(-50%); font-family: var(--font-mono); font-size: 0.68rem; padding: 2px 7px; border-radius: 5px; background: var(--bg-2); border: 1px solid var(--border); color: var(--muted); pointer-events: none; }

.cat-pills { display: flex; gap: 6px; flex-wrap: wrap; margin-block-end: 14px; }
.cat-pill { padding: 5px 12px; border-radius: var(--radius-pill); border: 1.5px solid var(--border); background: var(--surface-subtle); color: var(--ink-secondary); font-size: 0.77rem; font-weight: 600; cursor: pointer; }
.cat-pill:hover { border-color: var(--primary); color: var(--primary); }
.cat-pill.active { background: var(--dark); border-color: var(--dark); color: #fff; }

.product-grid { display: grid; grid-template-columns: repeat(auto-fill, minmax(162px, 1fr)); gap: 10px; max-block-size: clamp(250px, 46dvh, 440px); overflow-y: auto; padding: 4px 4px 6px 2px; }

.prod-tile {
    background: var(--surface); border: 1.5px solid var(--border); border-radius: var(--radius);
    padding: 12px; cursor: pointer; transition: all var(--trans); text-align: start;
    user-select: none; position: relative; display: flex; flex-direction: column; gap: 4px;
    font-family: inherit; color: inherit;
}
.prod-tile:hover:not(.out-of-stock) { border-color: var(--primary); box-shadow: var(--shadow-sm); transform: translateY(-2px); background: var(--primary-light); }
.prod-tile.in-cart { border-color: var(--primary); box-shadow: inset 0 0 0 1px var(--primary); }
.prod-tile.out-of-stock { opacity: 0.48; cursor: not-allowed; background: var(--surface-subtle); }
.prod-tile__badge {
    position: absolute; inset-block-start: -7px; inset-inline-end: -7px; min-inline-size: 22px; block-size: 22px;
    padding-inline: 6px; border-radius: var(--radius-pill); background: var(--primary); color: #fff;
    font-family: var(--font-mono); font-size: 0.72rem; font-weight: 700; display: none; align-items: center; justify-content: center;
}
.prod-tile.in-cart .prod-tile__badge { display: inline-flex; }
.prod-tile .prod-name { font-family: var(--font-display); font-size: 0.84rem; font-weight: 700; color: var(--ink); line-height: 1.25; display: -webkit-box; -webkit-line-clamp: 2; -webkit-box-orient: vertical; overflow: hidden; }
.prod-tile .prod-sku { font-family: var(--font-mono); font-size: 0.68rem; color: var(--muted); display: flex; gap: 4px; flex-wrap: wrap; }
.prod-tile__foot { margin-block-start: auto; padding-block-start: 6px; display: flex; align-items: baseline; justify-content: space-between; gap: 6px; border-block-start: 1px dashed var(--border); }
.prod-tile .prod-price { font-family: var(--font-mono); font-size: 0.86rem; font-weight: 700; color: var(--primary-dark); }
.prod-tile .prod-stock { font-family: var(--font-mono); font-size: 0.67rem; color: var(--muted); white-space: nowrap; }
.prod-tile .prod-stock.low { color: var(--danger); font-weight: 700; }

.order-items-wrap { min-block-size: 130px; }
.order-table { width: 100%; font-size: 0.84rem; border-collapse: collapse; }
.order-table th { font-size: 0.68rem; font-weight: 700; letter-spacing: 0.07em; text-transform: uppercase; color: var(--muted); padding: 9px 8px; border-block-end: 1.5px solid var(--border); background: var(--surface-subtle); text-align: start; white-space: nowrap; }
.order-table td { padding: 8px; border-block-end: 1px solid rgba(20, 23, 31, 0.06); vertical-align: middle; }

.qty-control { display: inline-flex; align-items: center; gap: 3px; }
.qty-btn { width: 26px; height: 26px; border: 1.5px solid var(--border-strong); border-radius: 6px; background: var(--surface-subtle); cursor: pointer; font-weight: 700; color: var(--ink); display: inline-flex; align-items: center; justify-content: center; }
.qty-btn:hover { background: var(--primary); border-color: var(--primary); color: #fff; }
.qty-input { width: 52px; height: 26px; text-align: center; border: 1.5px solid var(--border-strong); border-radius: 6px; font-family: var(--font-mono); font-size: 0.8rem; }
.unit-select { height: 26px; font-size: 0.76rem; padding: 0 6px; border: 1.5px solid var(--border-strong); border-radius: 6px; background: var(--surface); font-family: var(--font-mono); }
.item-discount-input { width: 64px; height: 26px; text-align: end; border: 1.5px solid var(--border-strong); border-radius: 6px; font-family: var(--font-mono); font-size: 0.8rem; padding: 0 5px; }
.remove-btn { background: none; border: none; color: var(--danger); cursor: pointer; width: 26px; height: 26px; border-radius: 6px; }
.remove-btn:hover { background: var(--danger-bg); }
.tier-tag { display: inline-block; font-size: 0.64rem; font-weight: 700; padding: 1px 6px; border-radius: 4px; background: var(--info-bg); color: var(--info); font-family: var(--font-mono); }

.billing-panel { position: sticky; inset-block-start: calc(var(--nav-height) + 16px); }
.bill-section-title { font-size: 0.7rem; font-weight: 700; letter-spacing: 0.08em; text-transform: uppercase; color: var(--muted); margin-block-end: 6px; display: block; }

.customer-select-wrap { position: relative; }
.customer-dropdown { position: absolute; inset-block-start: calc(100% + 4px); inset-inline: 0; background: var(--surface); border: 1.5px solid var(--border-strong); border-radius: var(--radius); box-shadow: var(--shadow); z-index: 200; max-block-size: 200px; overflow-y: auto; display: none; }
.customer-dropdown.open { display: block; }
.customer-option { padding: 9px 12px; cursor: pointer; border-block-end: 1px solid rgba(20,23,31,0.06); }
.customer-option:hover { background: var(--primary-light); }
.customer-option .c-name { font-weight: 600; font-size: 0.86rem; }
.customer-option .c-meta { font-size: 0.73rem; color: var(--muted); font-family: var(--font-mono); }
.customer-option .c-outstanding { color: var(--danger); font-weight: 700; }

.selected-customer { background: var(--primary-light); border: 1.5px solid var(--primary); border-radius: var(--radius-sm); padding: 8px 12px; display: none; align-items: center; justify-content: space-between; gap: 8px; margin-block-start: 8px; }
.selected-customer.show { display: flex; }
.selected-customer .sc-name { font-weight: 700; font-size: 0.86rem; }
.selected-customer .sc-outstanding { font-family: var(--font-mono); font-size: 0.75rem; color: var(--danger); font-weight: 600; }
.selected-customer .sc-clear { background: none; border: none; cursor: pointer; color: var(--muted); font-size: 0.95rem; }

.outstanding-toggle { display: flex; align-items: center; gap: 10px; padding: 9px 12px; background: var(--surface-subtle); border-radius: var(--radius-sm); border: 1.5px solid var(--border); cursor: pointer; margin-block-start: 8px; }
.outstanding-toggle.active { background: var(--danger-bg); border-color: var(--danger); }
.outstanding-toggle input { width: 16px; height: 16px; accent-color: var(--danger); }
.outstanding-toggle label { font-size: 0.83rem; font-weight: 700; margin: 0; cursor: pointer; }
.outstanding-toggle .ot-sub { font-size: 0.73rem; color: var(--muted); }

.pay-methods { display: grid; grid-template-columns: repeat(2, 1fr); gap: 6px; }
.pay-pill { padding: 8px; border: 1.5px solid var(--border-strong); border-radius: var(--radius-sm); background: var(--surface); cursor: pointer; font-size: 0.8rem; font-weight: 600; color: var(--ink-secondary); }
.pay-pill:hover { border-color: var(--primary); color: var(--primary); }
.pay-pill.selected { background: var(--dark); border-color: var(--dark); color: #fff; }

.currency-input-wrap { position: relative; }
.currency-input-wrap .currency-symbol { position: absolute; inset-inline-start: 11px; inset-block-start: 50%; transform: translateY(-50%); font-family: var(--font-mono); font-size: 0.78rem; font-weight: 600; color: var(--muted); pointer-events: none; }
.currency-input-wrap input { padding-inline-start: 44px; font-family: var(--font-mono); }

.totals-box { background: var(--surface-subtle); border: 1px solid var(--border); border-radius: var(--radius); padding: 13px 15px; }
.total-row { display: flex; justify-content: space-between; align-items: center; padding: 3px 0; font-size: 0.84rem; }
.total-row .tl { color: var(--muted); }
.total-row .tv { font-family: var(--font-mono); font-weight: 600; color: var(--ink); }
.total-row .tv.discount { color: var(--danger); }
.total-row.grand { padding-block-start: 10px; margin-block-start: 6px; border-block-start: 1.5px solid var(--border); }
.total-row.grand .tl { font-family: var(--font-display); font-size: 0.95rem; font-weight: 700; color: var(--ink); }
.total-row.grand .tv { font-family: var(--font-display); font-size: 1.38rem; font-weight: 800; color: var(--primary); }
.change-banner { margin-block-start: 8px; padding: 8px 12px; border-radius: var(--radius-sm); display: flex; justify-content: space-between; font-family: var(--font-mono); font-size: 0.84rem; font-weight: 700; }

.quick-cash-row { display: flex; gap: 5px; flex-wrap: wrap; margin-top: 6px; }
.quick-cash-btn { flex: 1; min-width: 52px; padding: 4px 6px; border: 1px solid var(--border); border-radius: var(--radius-sm); background: var(--surface-subtle); font-family: var(--font-mono); font-size: 0.72rem; font-weight: 700; color: var(--ink); cursor: pointer; }
.quick-cash-btn:hover { border-color: var(--primary); background: var(--primary-light); color: var(--primary-dark); }

.split-box { background: var(--surface-subtle); border: 1.5px solid var(--border); border-radius: var(--radius); padding: 10px 11px; display: flex; flex-direction: column; gap: 8px; }
.split-row { display: grid; grid-template-columns: 112px minmax(0, 1fr) 76px 26px; gap: 6px; align-items: center; }
.split-row select, .split-row input { height: 32px; font-size: 0.8rem; padding: 4px 7px; }
.split-status { display: flex; justify-content: space-between; font-family: var(--font-mono); font-size: 0.78rem; font-weight: 700; padding-top: 6px; border-top: 1px dashed var(--border); }

dialog.pos-dialog { margin: auto; padding: 0; border: 1px solid var(--border); border-radius: var(--radius-lg); box-shadow: var(--shadow-lg); max-inline-size: min(480px, 94dvw); width: 100%; background: var(--surface); }
dialog.pos-dialog::backdrop { background: rgba(10, 12, 18, 0.55); backdrop-filter: blur(2px); }
.scanner-video { width: 100%; border-radius: var(--radius-sm); background: #000; aspect-ratio: 4/3; object-fit: cover; }
.variant-choice { width: 100%; text-align: start; padding: 11px 14px; border: 1.5px solid var(--border); border-radius: var(--radius-sm); background: var(--surface); cursor: pointer; display: flex; justify-content: space-between; align-items: center; gap: 10px; margin-bottom: 8px; }
.variant-choice:hover:not(:disabled) { border-color: var(--primary); background: var(--primary-light); }
.variant-choice:disabled { opacity: 0.45; cursor: not-allowed; }

@media (max-width: 1080px) { .pos-wrap { grid-template-columns: minmax(0, 1fr) 340px; } }
@media (max-width: 900px) { .pos-wrap { grid-template-columns: 1fr; } .billing-panel { position: static; } }
@media (max-width: 576px) { .product-grid { grid-template-columns: repeat(2, 1fr); gap: 8px; } }
</style>

<!-- Page Header -->
<div class="page-head">
    <div>
        <h1 class="page-head__title">Point of Sale</h1>
        <p class="page-head__sub">Retail, Wholesale &amp; Split-Tender billing &middot; <kbd>F2</kbd> Scan &middot; <kbd>F4</kbd> Hold &middot; <kbd>F8</kbd> Split Pay &middot; <kbd>F9</kbd> Complete</p>
    </div>
    <div class="page-head__actions">
        <span data-offline-pill class="status-badge status-badge--success" style="cursor:pointer;" onclick="window.HwPosOffline && window.HwPosOffline.syncNow(BASE_URL)" title="Connectivity & Offline Sync status">ONLINE</span>
        <div class="tier-switch" role="group" aria-label="Pricing mode">
            <button type="button" class="tier-btn active" id="btnRetail" onclick="setPriceTier('retail')">Retail</button>
            <button type="button" class="tier-btn" id="btnWholesale" onclick="setPriceTier('wholesale')">Wholesale</button>
        </div>
        <a href="shifts.php" class="btn btn-outline-secondary btn-sm"><?= $openShift ? 'Shift Open' : 'Open Shift' ?></a>
        <a href="refund_return.php" class="btn btn-outline-secondary btn-sm">Returns</a>
        <a href="suspended_bills.php" class="btn btn-outline-secondary btn-sm">Held<?= $heldCount > 0 ? " ({$heldCount})" : '' ?></a>
        <a href="<?= BASE_URL ?>/modules/quotations/index.php" class="btn btn-outline-secondary btn-sm">Quotes</a>
    </div>
</div>

<?php if (!empty($_GET['error'])): ?>
<div class="alert alert-danger">Checkout failed: <?= e($_GET['msg'] ?? $_GET['error']) ?></div>
<?php endif; ?>

<?php if ($exchangeOfId > 0): ?>
<div class="alert alert-info">
    <strong>Product Exchange Mode:</strong> This sale will be linked as an exchange replacement for Sale #<?= str_pad((string)$exchangeOfId, 5, '0', STR_PAD_LEFT) ?>.
</div>
<?php endif; ?>

<div class="pos-wrap">
    <!-- LEFT: Catalog & Cart -->
    <div class="pos-left">
        <section class="card">
            <div class="card-header">
                <h2 class="card-header__title">Product Catalog</h2>
                <span class="toolbar-meta" id="productCount"><?= count($products) ?> items</span>
            </div>
            <div class="card-body">
                <div class="pos-search-row">
                    <div class="pos-search-bar">
                        <svg viewBox="0 0 20 20" fill="currentColor" aria-hidden="true"><path fill-rule="evenodd" d="M8 4a4 4 0 100 8 4 4 0 000-8zM2 8a6 6 0 1110.89 3.476l4.817 4.817a1 1 0 01-1.414 1.414l-4.816-4.816A6 6 0 012 8z" clip-rule="evenodd"/></svg>
                        <input type="search" id="productSearch" class="form-control" placeholder="Scan barcode or search name, brand, or SKU (Enter to scan)…" autocomplete="off">
                        <span class="pos-kbd-hint">/ · Enter</span>
                    </div>
                    <button type="button" class="btn btn-dark" onclick="openCameraScanner()">Scan</button>
                </div>

                <?php if (!empty($categories)): ?>
                <div class="cat-pills" role="group" aria-label="Filter by category">
                    <button type="button" class="cat-pill active" data-cat="" onclick="filterCategory(this)">All</button>
                    <?php foreach ($categories as $cat): ?>
                    <button type="button" class="cat-pill" data-cat="<?= (int)$cat['id'] ?>" onclick="filterCategory(this)"><?= e($cat['name']) ?></button>
                    <?php endforeach; ?>
                </div>
                <?php endif; ?>

                <div class="product-grid" id="productGrid">
                    <?php foreach ($products as $p):
                        $pid = (int)$p['id'];
                        $vCnt = count($variantsMap[$pid] ?? []);
                        $isLow = (float)$p['stock_qty'] <= (float)($p['reorder_level'] ?? 5);
                        $hasBulk = !empty($bulkRulesMap[$pid]);
                    ?>
                    <button type="button"
                         class="prod-tile <?= ($p['stock_qty'] <= 0 && $vCnt === 0) ? 'out-of-stock' : '' ?>"
                         data-id="<?= $pid ?>"
                         data-cat="<?= (int)($p['category_id'] ?? 0) ?>"
                         data-name="<?= e($p['name'] . ($p['brand_name'] ? ' ' . $p['brand_name'] : '')) ?>"
                         data-sku="<?= e($p['sku'] ?? '') ?>"
                         data-barcode="<?= e($p['barcode'] ?? '') ?>"
                         data-retail="<?= (float)$p['selling_price'] ?>"
                         data-wholesale="<?= (float)($p['wholesale_price'] ?? 0) ?>"
                         onclick="onProductTileClick(<?= $pid ?>)"
                         <?= ($p['stock_qty'] <= 0 && $vCnt === 0) ? 'disabled' : '' ?>>
                        <span class="prod-tile__badge" data-badge-for="<?= $pid ?>">0</span>
                        <div class="prod-name" title="<?= e($p['name']) ?>"><?= e($p['name']) ?></div>
                        <div class="prod-sku">
                            <?php if (!empty($p['brand_name'])): ?><span class="tier-tag" style="background:var(--info-bg);color:var(--info);"><?= e($p['brand_name']) ?></span><?php endif; ?>
                            <?php if ($p['sku']): ?><span><?= e($p['sku']) ?></span><?php endif; ?>
                            <?php if ($vCnt > 0): ?><span class="tier-tag"><?= $vCnt ?> variants</span><?php endif; ?>
                            <?php if ($hasBulk): ?><span class="tier-tag">Bulk</span><?php endif; ?>
                        </div>
                        <div class="prod-tile__foot">
                            <span class="prod-price" data-price-el="<?= $pid ?>"><?= CURRENCY ?> <?= number_format($p['selling_price'], 2) ?></span>
                            <span class="prod-stock <?= $isLow ? 'low' : '' ?>">
                                <?= $p['stock_qty'] <= 0 && $vCnt === 0 ? 'Out' : format_qty($p['stock_qty']) . ' ' . e($p['unit_short']) ?>
                            </span>
                        </div>
                    </button>
                    <?php endforeach; ?>
                </div>
            </div>
        </section>

        <!-- Cart Card -->
        <section class="card">
            <div class="card-header">
                <h2 class="card-header__title">Order Items <span class="toolbar-meta" id="cartItemCount">(0)</span></h2>
                <button type="button" onclick="clearOrder()" class="btn btn-sm btn-outline-secondary">Clear Cart</button>
            </div>
            <div class="order-items-wrap">
                <div class="empty-state" id="emptyOrder" style="padding:34px 16px;">
                    <div class="empty-state__title">Cart is empty</div>
                    <div class="empty-state__desc" style="margin-bottom:0;">Scan a barcode or click any product above to start a sale.</div>
                </div>
                <div class="table-responsive" id="orderTableWrap" style="display:none;">
                    <table class="order-table">
                        <thead>
                            <tr>
                                <th style="width:30%;">Product</th>
                                <th style="width:15%;">Unit</th>
                                <th style="width:18%;">Qty</th>
                                <th style="width:13%;text-align:end;">Unit Price</th>
                                <th style="width:11%;text-align:end;">Disc.</th>
                                <th style="width:10%;text-align:end;">Total</th>
                                <th style="width:3%;"></th>
                            </tr>
                        </thead>
                        <tbody id="orderBody"></tbody>
                    </table>
                </div>
            </div>
        </section>
    </div>

    <!-- RIGHT: Checkout Panel -->
    <aside class="billing-panel">
        <div class="card">
            <div class="card-header">
                <h2 class="card-header__title">Checkout</h2>
                <span class="sku-chip" id="tierBadge">RETAIL</span>
            </div>
            <div class="card-body" style="display:flex;flex-direction:column;gap:13px;">
                <!-- Dispatch Warehouse -->
                <?php if (count($warehouses) > 1): ?>
                <div>
                    <label for="posWh" class="bill-section-title">Stock Warehouse</label>
                    <select id="posWh" class="form-select" style="height:36px;padding:4px 10px;font-size:0.84rem;">
                        <?php foreach ($warehouses as $w): ?>
                        <option value="<?= (int)$w['id'] ?>" <?= (int)$w['id'] === $defaultWhId ? 'selected' : '' ?>>
                            <?= e($w['name']) ?> (<?= e($w['branch_name']) ?>)
                        </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <?php else: ?>
                <input type="hidden" id="posWh" value="<?= (int)$defaultWhId ?>">
                <?php endif; ?>

                <!-- Customer -->
                <div>
                    <span class="bill-section-title">Customer / Contractor</span>
                    <div class="customer-select-wrap">
                        <input type="text" class="form-control" id="customerSearch" placeholder="Search customer, contractor, or phone…" autocomplete="off">
                        <div class="customer-dropdown" id="customerDropdown">
                            <div class="customer-option" data-id="0" data-name="Walk-in Customer" data-type="retail" data-outstanding="0" data-limit="0" data-disc="0" onclick="selectCustomer(this)">
                                <div class="c-name">Walk-in Customer</div>
                                <div class="c-meta">Standard retail sale</div>
                            </div>
                            <?php foreach ($customers as $c): ?>
                            <div class="customer-option"
                                 data-id="<?= (int)$c['id'] ?>"
                                 data-name="<?= e($c['name']) ?>"
                                 data-type="<?= e($c['customer_type'] ?? 'retail') ?>"
                                 data-phone="<?= e($c['phone'] ?? '') ?>"
                                 data-outstanding="<?= (float)$c['outstanding_balance'] ?>"
                                 data-limit="<?= (float)($c['credit_limit'] ?? 0) ?>"
                                 data-disc="<?= (float)($c['contractor_discount_pct'] ?? 0) ?>"
                                 onclick="selectCustomer(this)">
                                <div class="c-name">
                                    <?= e($c['name']) ?>
                                    <?php if (($c['customer_type'] ?? 'retail') !== 'retail'): ?>
                                    <span class="tier-tag"><?= strtoupper(e($c['customer_type'])) ?></span>
                                    <?php endif; ?>
                                </div>
                                <div class="c-meta">
                                    <?= $c['phone'] ? e($c['phone']) . ' · ' : '' ?>
                                    <?= $c['outstanding_balance'] > 0 ? '<span class="c-outstanding">Due: ' . format_money($c['outstanding_balance']) . '</span>' : 'Clear' ?>
                                    <?= (float)($c['credit_limit'] ?? 0) > 0 ? ' · Lim: ' . format_money($c['credit_limit']) : '' ?>
                                </div>
                            </div>
                            <?php endforeach; ?>
                        </div>
                        <div class="selected-customer" id="selectedCustomer">
                            <div>
                                <div class="sc-name" id="scName"></div>
                                <div class="sc-outstanding" id="scOutstanding" style="display:none;"></div>
                            </div>
                            <button type="button" class="sc-clear" onclick="clearCustomer()" aria-label="Clear customer">✕</button>
                        </div>
                    </div>

                    <!-- Contractor Project / Site Selector -->
                    <div id="projectWrap" style="display:none;margin-block-start:8px;">
                        <label for="posProject" class="bill-section-title">Contractor Job Site / Project</label>
                        <select id="posProject" class="form-select" style="height:36px;padding:4px 10px;font-size:0.84rem;"></select>
                    </div>

                    <div class="outstanding-toggle" id="outstandingToggle" style="display:none;" onclick="document.getElementById('isOutstanding').click()">
                        <input type="checkbox" id="isOutstanding" onclick="event.stopPropagation();" onchange="toggleOutstanding()">
                        <div>
                            <label for="isOutstanding">Credit / Outstanding Sale</label>
                            <div class="ot-sub">Charge invoice to customer account</div>
                        </div>
                    </div>
                </div>

                <!-- Payment Method (Single or Split Tender) -->
                <div>
                    <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:6px;">
                        <span class="bill-section-title" style="margin:0;">Payment Method</span>
                        <button type="button" id="splitToggleBtn" class="btn btn-sm btn-outline-secondary" style="height:26px;padding:0 9px;font-size:0.74rem;" onclick="toggleSplitMode()">Split Payment (F8)</button>
                    </div>
                    <div class="pay-methods" id="singlePayMethods">
                        <button type="button" class="pay-pill selected" data-method="Cash" onclick="selectPayment(this)">Cash</button>
                        <button type="button" class="pay-pill" data-method="Card" onclick="selectPayment(this)">Card</button>
                        <button type="button" class="pay-pill" data-method="Bank Transfer" onclick="selectPayment(this)">Bank Transfer</button>
                        <button type="button" class="pay-pill" data-method="Cheque" onclick="selectPayment(this)">Cheque</button>
                    </div>

                    <!-- Multi-tender Split Payment Builder -->
                    <div id="splitPayPanel" class="split-box" style="display:none;">
                        <div id="splitRows"></div>
                        <div style="display:flex;gap:6px;">
                            <button type="button" class="btn btn-sm btn-secondary" style="flex:1;height:28px;font-size:0.75rem;" onclick="addSplitRow()">+ Add Tender</button>
                            <button type="button" class="btn btn-sm btn-outline-secondary" style="height:28px;font-size:0.75rem;" onclick="fillSplitRemainder()">Fill Remainder</button>
                        </div>
                        <div class="split-status" id="splitStatusRow">
                            <span>Allocated: <span id="splitAlloc"><?= CURRENCY ?> 0.00</span></span>
                            <span id="splitRemainLabel">Remaining: <?= CURRENCY ?> 0.00</span>
                        </div>
                    </div>
                </div>

                <!-- Bill Discount & Cash Received -->
                <div style="display:grid;grid-template-columns:1fr 1fr;gap:10px;">
                    <div>
                        <label for="billDiscount" class="bill-section-title">Bill Discount</label>
                        <div class="currency-input-wrap">
                            <span class="currency-symbol"><?= CURRENCY ?></span>
                            <input type="number" id="billDiscount" class="form-control" value="0" min="0" step="0.01" oninput="recalc()">
                        </div>
                    </div>
                    <div id="cashTenderedWrap">
                        <label for="cashTendered" class="bill-section-title">Cash Received</label>
                        <div class="currency-input-wrap">
                            <span class="currency-symbol"><?= CURRENCY ?></span>
                            <input type="number" id="cashTendered" class="form-control" value="" min="0" step="0.01" placeholder="0.00" oninput="recalc()">
                        </div>
                        <div class="quick-cash-row">
                            <button type="button" class="quick-cash-btn" onclick="quickCash('exact')">Exact</button>
                            <button type="button" class="quick-cash-btn" onclick="quickCash(500)">+500</button>
                            <button type="button" class="quick-cash-btn" onclick="quickCash(1000)">+1k</button>
                            <button type="button" class="quick-cash-btn" onclick="quickCash(5000)">+5k</button>
                        </div>
                    </div>
                </div>

                <!-- Manager Override PIN (shown automatically if discount exceeds role cap) -->
                <div id="managerPinWrap" style="display:none;background:var(--warning-bg);border:1px solid var(--warning-border);border-radius:var(--radius-sm);padding:10px 12px;">
                    <label for="posManagerPin" class="bill-section-title" style="color:#854d0e;">Manager PIN Required (Discount &gt; <?= (int)$maxDiscPct ?>%)</label>
                    <input type="password" id="posManagerPin" class="form-control mono" inputmode="numeric" maxlength="10" placeholder="Enter 4-6 digit Manager PIN" autocomplete="off">
                </div>

                <!-- Totals -->
                <div class="totals-box">
                    <div class="total-row"><span class="tl">Subtotal</span><span class="tv" id="tSubtotal"><?= CURRENCY ?> 0.00</span></div>
                    <div class="total-row"><span class="tl">Item Discounts</span><span class="tv discount" id="tItemDiscount">− <?= CURRENCY ?> 0.00</span></div>
                    <div class="total-row"><span class="tl">Bill Discount</span><span class="tv discount" id="tBillDiscount">− <?= CURRENCY ?> 0.00</span></div>
                    <div class="total-row" id="taxRow" style="<?= $storeTaxRate > 0 ? '' : 'display:none;' ?>"><span class="tl">VAT / Tax (<?= format_qty($storeTaxRate) ?>%)</span><span class="tv" id="tTax"><?= CURRENCY ?> 0.00</span></div>
                    <div class="total-row grand"><span class="tl">Grand Total</span><span class="tv" id="tGrand"><?= CURRENCY ?> 0.00</span></div>
                    <div class="change-banner" id="changeBanner" style="display:none;">
                        <span>Change Due</span>
                        <span id="tChange"><?= CURRENCY ?> 0.00</span>
                    </div>
                </div>

                <div style="display:flex;flex-direction:column;gap:8px;">
                    <button type="button" id="saveSaleBtn" class="btn btn-primary btn-lg" onclick="submitSale()" disabled>Complete Sale</button>
                    <button type="button" id="holdBillBtn" class="btn btn-outline-secondary" onclick="holdBill()">Hold / Suspend Bill</button>
                </div>
            </div>
        </div>
    </aside>
</div>

<!-- Variant Picker Modal -->
<dialog id="variantDialog" class="pos-dialog">
    <div class="card-header">
        <h2 class="card-header__title" id="varDialogTitle">Select Variant</h2>
        <button type="button" class="btn btn-sm btn-secondary" onclick="document.getElementById('variantDialog').close()">Cancel</button>
    </div>
    <div class="card-body" id="varDialogBody"></div>
</dialog>

<!-- Camera Barcode Scanner Modal -->
<dialog id="scannerDialog" class="pos-dialog">
    <div class="card-header">
        <h2 class="card-header__title">Camera Barcode Scanner</h2>
        <button type="button" class="btn btn-sm btn-secondary" onclick="closeCameraScanner()">Close</button>
    </div>
    <div class="card-body">
        <video id="scannerVideo" class="scanner-video" autoplay playsinline muted></video>
        <p id="scannerStatus" style="font-size:0.82rem;color:var(--muted);margin:10px 0 0;text-align:center;">Point camera at barcode…</p>
    </div>
</dialog>

<!-- Hidden Sale Submission Form -->
<form id="saleForm" method="POST" action="<?= BASE_URL ?>/ajax/sales_ajax.php" style="display:none;">
    <?= csrf_field() ?>
    <input type="hidden" name="customer_id" id="fCustomerId" value="0">
    <input type="hidden" name="payment_method" id="fPaymentMethod" value="Cash">
    <input type="hidden" name="price_tier" id="fPriceTier" value="retail">
    <input type="hidden" name="warehouse_id" id="fWarehouseId" value="<?= (int)$defaultWhId ?>">
    <input type="hidden" name="project_id" id="fProjectId" value="0">
    <input type="hidden" name="bill_discount" id="fBillDiscount" value="0">
    <input type="hidden" name="is_outstanding" id="fIsOutstanding" value="0">
    <input type="hidden" name="amount_tendered" id="fAmountTendered" value="">
    <input type="hidden" name="manager_pin" id="fManagerPin" value="">
    <input type="hidden" name="payments_json" id="fPaymentsJson" value="[]">
    <input type="hidden" name="held_bill_id" id="fHeldBillId" value="<?= ($resumedBill && $resumeId > 0) ? $resumeId : 0 ?>">
    <input type="hidden" name="quotation_id" id="fQuotationId" value="<?= ($resumedBill && $quoteId > 0) ? $quoteId : 0 ?>">
    <input type="hidden" name="exchange_of_sale_id" id="fExchangeOfId" value="<?= $exchangeOfId ?>">
    <input type="hidden" name="items_json" id="fItemsJson" value="[]">
</form>

<script>
const CURR           = <?= json_encode(CURRENCY) ?>;
const BASE_URL       = <?= json_encode(BASE_URL) ?>;
const STORE_TAX_RATE = <?= json_encode((float)$storeTaxRate) ?>;
const MAX_DISC_PCT   = <?= json_encode((float)$maxDiscPct) ?>;
const PRODUCT_UNITS = <?= json_encode($productUnitsMap) ?>;
const BULK_RULES    = <?= json_encode($bulkRulesMap) ?>;
const VARIANTS_MAP  = <?= json_encode($variantsMap) ?>;
const PROJECTS      = <?= json_encode($projects) ?>;
const PRODUCT_META  = <?= json_encode(array_reduce($products, function ($acc, $p) {
    $acc[(int)$p['id']] = [
        'id'            => (int)$p['id'],
        'name'          => $p['name'],
        'sku'           => $p['sku'] ?? '',
        'barcode'       => $p['barcode'] ?? '',
        'price'         => (float)$p['selling_price'],
        'wholesale'     => (float)($p['wholesale_price'] ?? 0),
        'wholesaleMin'  => (float)($p['wholesale_min_qty'] ?? 10),
        'stock'         => (float)$p['stock_qty'],
    ];
    return $acc;
}, [])) ?>;
const RESUMED_BILL  = <?= json_encode($resumedBill) ?>;
const PRE_CUST_ID   = <?= (int)$preCustId ?>;
const PRE_PROJ_ID   = <?= (int)$preProjId ?>;

let orderItems    = [];
let selectedCust  = { id: 0, name: 'Walk-in Customer', type: 'retail', outstanding: 0, discPct: 0 };
let paymentMethod = 'Cash';
let priceTier     = 'retail';
let isOutstanding = false;
let activeCat     = '';

// ── Price Tier (Retail / Wholesale / Contractor) ────────
function setPriceTier(tier) {
    priceTier = tier;
    document.getElementById('btnRetail').className = 'tier-btn' + (tier === 'retail' ? ' active' : '');
    document.getElementById('btnWholesale').className = 'tier-btn' + (tier !== 'retail' ? ' active wholesale' : '');
    document.getElementById('tierBadge').textContent = tier.toUpperCase();

    // Update catalog tile displayed prices
    document.querySelectorAll('.prod-tile').forEach(tile => {
        const pid = parseInt(tile.dataset.id, 10);
        const r = parseFloat(tile.dataset.retail || 0);
        const w = parseFloat(tile.dataset.wholesale || 0);
        const show = (tier !== 'retail' && w > 0) ? w : r;
        const el = tile.querySelector(`[data-price-el="${pid}"]`);
        if (el) el.textContent = CURR + ' ' + fmt(show);
    });

    // Re-evaluate all cart items for new pricing tier
    orderItems.forEach(item => applyDynamicPricing(item));
    renderOrder();
}

function applyDynamicPricing(item) {
    const meta = PRODUCT_META[item.id] || {};
    let baseUnitPrice = item.basePrice;
    let tag = '';

    // 1. Wholesale pricing (if wholesale/contractor mode OR qty >= wholesaleMin on base unit)
    const wPrice = item.variantWholesale > 0 ? item.variantWholesale : (meta.wholesale || 0);
    if (wPrice > 0 && item.factor === 1 && (priceTier !== 'retail' || item.qty >= (meta.wholesaleMin || 10))) {
        baseUnitPrice = wPrice;
        tag = priceTier === 'contractor' ? 'Contractor' : 'Wholesale';
    }

    // 2. Bulk volume pricing tiers (highest qualifying min_qty wins)
    const tiers = BULK_RULES[item.id] || [];
    const baseQty = item.qty * item.factor;
    for (const t of tiers) {
        if (baseQty >= t.min_qty) {
            if (t.unit_price !== null) {
                const candidate = t.unit_price * item.factor;
                if (candidate < baseUnitPrice) {
                    baseUnitPrice = candidate;
                    tag = t.label;
                }
            } else if (t.discount_percent !== null) {
                const candidate = Math.round(baseUnitPrice * (1 - t.discount_percent / 100) * 100) / 100;
                if (candidate < baseUnitPrice) {
                    baseUnitPrice = candidate;
                    tag = t.label + ' (-' + t.discount_percent + '%)';
                }
            }
            break;
        }
    }

    // 3. Contractor extra trade discount %
    if (selectedCust.type === 'contractor' && selectedCust.discPct > 0) {
        baseUnitPrice = Math.round(baseUnitPrice * (1 - selectedCust.discPct / 100) * 100) / 100;
        tag = (tag ? tag + ' · ' : '') + `-${selectedCust.discPct}%`;
    }

    item.price = baseUnitPrice;
    item.priceTag = tag;
}

// ── Tile Click (Variant Picker or Direct Add) ───────────
function onProductTileClick(pid) {
    const variants = VARIANTS_MAP[pid] || [];
    if (variants.length > 0) {
        openVariantPicker(pid, variants);
        return;
    }
    addProductById(pid);
}

function openVariantPicker(pid, variants) {
    const meta = PRODUCT_META[pid];
    document.getElementById('varDialogTitle').textContent = `${meta.name} — Choose Variant`;
    const body = document.getElementById('varDialogBody');
    body.innerHTML = variants.map(v => {
        const displayPrice = (priceTier !== 'retail' && v.wholesale_price > 0) ? v.wholesale_price : v.selling_price;
        return `
        <button type="button" class="variant-choice" ${v.stock_qty <= 0 ? 'disabled' : ''} onclick="pickVariant(${pid}, ${v.id})">
            <div>
                <div class="cell-primary">${escHtml(v.variant_name)}</div>
                <div class="cell-sub mono">${v.sku ? escHtml(v.sku) + ' · ' : ''}Stock: ${v.stock_qty}</div>
            </div>
            <div class="mono cell-primary" style="color:var(--primary);">${CURR} ${fmt(displayPrice)}</div>
        </button>`;
    }).join('');
    document.getElementById('variantDialog').showModal();
}

function pickVariant(pid, variantId) {
    document.getElementById('variantDialog').close();
    addProductById(pid, null, variantId);
}

// ── Add product/variant to cart ─────────────────────────
function addProductById(pid, preferredUnitId = null, variantId = 0) {
    const meta = PRODUCT_META[pid];
    if (!meta) return;

    let variant = null;
    if (variantId > 0) {
        variant = (VARIANTS_MAP[pid] || []).find(v => v.id === variantId) || null;
    }

    const availStock = variant ? variant.stock_qty : meta.stock;
    if (availStock <= 0) {
        window.showToast('This item is out of stock.', 'warning');
        return;
    }

    const units = PRODUCT_UNITS[pid] || [{ unit_id: 0, short_name: 'pcs', conversion_factor: 1, selling_price: meta.price }];
    const chosen = (preferredUnitId ? units.find(u => u.unit_id === preferredUnitId) : null) || units[0];
    const basePrice = variant ? variant.selling_price : chosen.selling_price;
    const varWhol   = variant ? variant.wholesale_price : 0;

    const existing = orderItems.find(i => i.id === pid && i.variantId === (variant ? variant.id : 0) && i.unitId === chosen.unit_id);
    if (existing) {
        if ((existing.qty + 1) * existing.factor > availStock + 0.0001) {
            window.showToast(`Insufficient stock (Available: ${availStock}).`, 'warning');
            return;
        }
        existing.qty = roundQty(existing.qty + 1);
        applyDynamicPricing(existing);
    } else {
        const newItem = {
            id: pid,
            name: meta.name,
            variantId: variant ? variant.id : 0,
            variantName: variant ? variant.variant_name : '',
            variantWholesale: varWhol,
            unitId: chosen.unit_id,
            unitLabel: chosen.short_name,
            factor: variant ? 1 : chosen.conversion_factor,
            basePrice: basePrice,
            price: basePrice,
            priceTag: '',
            qty: 1,
            itemDiscount: 0,
            stock: availStock
        };
        applyDynamicPricing(newItem);
        orderItems.push(newItem);
    }
    renderOrder();
}

// ── Scanner Beep & USB/Keyboard Barcode Capture ─────────
function playBeep(ok = true) {
    try {
        const ctx = new (window.AudioContext || window.webkitAudioContext)();
        const osc = ctx.createOscillator();
        const gain = ctx.createGain();
        osc.frequency.value = ok ? 980 : 280;
        gain.gain.value = 0.08;
        osc.connect(gain); gain.connect(ctx.destination);
        osc.start(); osc.stop(ctx.currentTime + (ok ? 0.08 : 0.18));
    } catch (_) {}
}

let scanBuf = ''; let scanLastTs = 0;
document.addEventListener('keydown', (e) => {
    const tag = document.activeElement.tagName;
    if (e.key === '/' && tag !== 'INPUT' && tag !== 'TEXTAREA' && tag !== 'SELECT') {
        e.preventDefault();
        document.getElementById('productSearch').focus();
        return;
    }
    if (tag !== 'INPUT' && tag !== 'TEXTAREA' && tag !== 'SELECT') {
        const now = Date.now();
        if (now - scanLastTs > 90) scanBuf = '';
        scanLastTs = now;
        if (e.key === 'Enter' && scanBuf.length >= 3) {
            e.preventDefault();
            const code = scanBuf; scanBuf = '';
            lookupBarcode(code);
        } else if (e.key.length === 1) {
            scanBuf += e.key;
        }
    }
});

document.getElementById('productSearch').addEventListener('keydown', (e) => {
    if (e.key === 'Enter' && e.target.value.trim().length >= 2) {
        e.preventDefault();
        lookupBarcode(e.target.value.trim(), true);
    }
});

async function lookupBarcode(code, clearSearch = false) {
    try {
        const res = await fetch(`${BASE_URL}/ajax/product_ajax.php?action=lookup&code=${encodeURIComponent(code)}`);
        const data = await res.json();
        if (data.success) {
            if (!PRODUCT_UNITS[data.product_id]) PRODUCT_UNITS[data.product_id] = data.units;
            addProductById(data.product_id, data.matched_unit_id || null, data.variant_id || 0);
            playBeep(true);
            if (clearSearch) { document.getElementById('productSearch').value = ''; applyProductFilters(); }
            window.showToast(`Scanned: ${data.name}`, 'success', 2000);
        } else {
            playBeep(false);
            window.showToast(data.message || `Barcode "${code}" not found.`, 'warning');
        }
    } catch (_) { window.showToast('Barcode lookup failed.', 'danger'); }
}

// ── Camera Scanner ──────────────────────────────────────
let camStream = null; let camRaf = null;
async function openCameraScanner() {
    const dlg = document.getElementById('scannerDialog');
    const status = document.getElementById('scannerStatus');
    dlg.showModal();
    if (!('BarcodeDetector' in window)) {
        status.textContent = 'Camera BarcodeDetector is supported in Chrome/Edge. USB/Bluetooth barcode scanners work automatically anywhere on this screen!';
        return;
    }
    try {
        const detector = new BarcodeDetector({ formats: ['ean_13', 'ean_8', 'code_128', 'code_39', 'upc_a', 'qr_code'] });
        camStream = await navigator.mediaDevices.getUserMedia({ video: { facingMode: 'environment' } });
        const video = document.getElementById('scannerVideo');
        video.srcObject = camStream;
        status.textContent = 'Scanning… hold barcode steady in frame.';
        let cooldown = false;
        const tick = async () => {
            if (!camStream) return;
            if (!cooldown && video.readyState === 4) {
                try {
                    const codes = await detector.detect(video);
                    if (codes.length > 0) {
                        cooldown = true;
                        await lookupBarcode(codes[0].rawValue);
                        setTimeout(() => { cooldown = false; }, 1200);
                    }
                } catch (_) {}
            }
            camRaf = requestAnimationFrame(tick);
        };
        camRaf = requestAnimationFrame(tick);
    } catch (err) { status.textContent = 'Camera unavailable: ' + err.message; }
}
function closeCameraScanner() {
    if (camRaf) cancelAnimationFrame(camRaf);
    if (camStream) { camStream.getTracks().forEach(t => t.stop()); camStream = null; }
    document.getElementById('scannerDialog').close();
}

// ── Filters ─────────────────────────────────────────────
function filterCategory(btn) {
    document.querySelectorAll('.cat-pill').forEach(b => b.classList.remove('active'));
    btn.classList.add('active');
    activeCat = btn.dataset.cat || '';
    applyProductFilters();
}
function applyProductFilters() {
    const q = document.getElementById('productSearch').value.trim().toLowerCase();
    let visible = 0;
    document.querySelectorAll('.prod-tile').forEach(t => {
        const mText = !q || t.dataset.name.toLowerCase().includes(q) || (t.dataset.sku || '').toLowerCase().includes(q) || (t.dataset.barcode || '').toLowerCase().includes(q);
        const mCat = !activeCat || t.dataset.cat === activeCat;
        const show = mText && mCat;
        t.style.display = show ? '' : 'none';
        if (show) visible++;
    });
    document.getElementById('productCount').textContent = visible + ' item' + (visible === 1 ? '' : 's');
}
document.getElementById('productSearch').addEventListener('input', applyProductFilters);

// ── Cart Rendering & Qty Controls ───────────────────────
function changeItemUnit(idx, newUnitId) {
    const item = orderItems[idx];
    const target = (PRODUCT_UNITS[item.id] || []).find(u => String(u.unit_id) === String(newUnitId));
    if (!target) return;
    item.unitId = target.unit_id;
    item.unitLabel = target.short_name;
    item.factor = target.conversion_factor;
    item.basePrice = target.selling_price;
    applyDynamicPricing(item);
    renderOrder();
}

function syncTileBadges() {
    const byId = new Map();
    orderItems.forEach(i => byId.set(i.id, (byId.get(i.id) || 0) + i.qty));
    document.querySelectorAll('.prod-tile').forEach(tile => {
        const id = parseInt(tile.dataset.id, 10);
        const q = byId.get(id) || 0;
        tile.classList.toggle('in-cart', q > 0);
        const badge = tile.querySelector('.prod-tile__badge');
        if (badge) badge.textContent = roundQty(q);
    });
}

function renderOrder() {
    const tbody = document.getElementById('orderBody');
    const wrap  = document.getElementById('orderTableWrap');
    const empty = document.getElementById('emptyOrder');
    document.getElementById('cartItemCount').textContent = `(${orderItems.length})`;
    syncTileBadges();

    if (orderItems.length === 0) {
        wrap.style.display = 'none';
        empty.style.display = 'block';
        recalc();
        return;
    }

    wrap.style.display = 'block';
    empty.style.display = 'none';

    tbody.innerHTML = orderItems.map((item, idx) => {
        const units = item.variantId ? [] : (PRODUCT_UNITS[item.id] || []);
        const unitCell = units.length > 1
            ? `<select class="unit-select" onchange="changeItemUnit(${idx}, this.value)">
                ${units.map(u => `<option value="${u.unit_id}" ${u.unit_id === item.unitId ? 'selected' : ''}>${escHtml(u.short_name)} (×${u.conversion_factor})</option>`).join('')}
               </select>`
            : `<span class="sku-chip">${escHtml(item.unitLabel)}</span>`;

        return `
        <tr>
            <td>
                <div class="cell-primary" style="font-size:0.83rem;">
                    ${escHtml(item.name)}
                    ${item.variantName ? `<span class="sku-chip" style="margin-left:4px;">${escHtml(item.variantName)}</span>` : ''}
                </div>
                <div class="cell-sub mono">
                    ${item.priceTag ? `<span class="tier-tag">${escHtml(item.priceTag)}</span> ` : ''}Stock: ${item.stock}
                </div>
            </td>
            <td>${unitCell}</td>
            <td>
                <div class="qty-control">
                    <button type="button" class="qty-btn" onclick="changeQty(${idx}, -1)">−</button>
                    <input class="qty-input" type="number" min="0.01" step="any" value="${item.qty}" onchange="setQty(${idx}, this.value)">
                    <button type="button" class="qty-btn" onclick="changeQty(${idx}, 1)">+</button>
                </div>
            </td>
            <td style="text-align:end;"><input class="item-discount-input" type="number" min="0" step="0.01" value="${item.price.toFixed(2)}" title="Manager-approved price override" onchange="setOverridePrice(${idx}, this.value)"></td>
            <td style="text-align:end;"><input class="item-discount-input" type="number" min="0" step="0.01" value="${item.itemDiscount}" onchange="setItemDiscount(${idx}, this.value)"></td>
            <td class="cell-num cell-primary">${fmt(lineTotal(item))}</td>
            <td style="text-align:end;"><button type="button" class="remove-btn" onclick="removeItem(${idx})">✕</button></td>
        </tr>`;
    }).join('');
    recalc();
}

function lineTotal(item) { return Math.max(0, (item.price * item.qty) - item.itemDiscount); }
function roundQty(n) { return Math.round(n * 1000) / 1000; }

function changeQty(idx, delta) {
    const item = orderItems[idx];
    const next = roundQty(item.qty + delta);
    if (next <= 0) { removeItem(idx); return; }
    if (next * item.factor > item.stock + 0.0001) { window.showToast(`Only ${item.stock} available.`, 'warning'); return; }
    item.qty = next;
    applyDynamicPricing(item);
    renderOrder();
}
function setQty(idx, val) {
    const item = orderItems[idx];
    const maxQ = Math.max(0.01, Math.floor((item.stock / item.factor) * 100) / 100);
    item.qty = Math.max(0.01, Math.min(parseFloat(val) || 1, maxQ));
    applyDynamicPricing(item);
    renderOrder();
}
function setItemDiscount(idx, val) { orderItems[idx].itemDiscount = Math.max(0, parseFloat(val) || 0); renderOrder(); }
function setOverridePrice(idx, val) {
    const p = Math.max(0, parseFloat(val) || 0);
    orderItems[idx].price = p;
    orderItems[idx].overridePrice = p;
    orderItems[idx].priceTag = 'Override (PIN)';
    renderOrder();
}
function removeItem(idx) { orderItems.splice(idx, 1); renderOrder(); }
function clearOrder() { if (!orderItems.length) return; orderItems = []; renderOrder(); window.showToast('Cart cleared.', 'info'); }

function recalc() {
    const subtotal = orderItems.reduce((s, i) => s + i.price * i.qty, 0);
    const itemDisc = orderItems.reduce((s, i) => s + i.itemDiscount, 0);
    const billDisc = Math.max(0, parseFloat(document.getElementById('billDiscount').value) || 0);
    const taxable  = Math.max(0, subtotal - itemDisc - billDisc);
    const taxAmt   = STORE_TAX_RATE > 0 ? Math.round(taxable * (STORE_TAX_RATE / 100) * 100) / 100 : 0;
    const grand    = taxable + taxAmt;

    document.getElementById('tSubtotal').textContent     = CURR + ' ' + fmt(subtotal);
    document.getElementById('tItemDiscount').textContent = '− ' + CURR + ' ' + fmt(itemDisc);
    document.getElementById('tBillDiscount').textContent = '− ' + CURR + ' ' + fmt(billDisc);
    const tTaxEl = document.getElementById('tTax');
    if (tTaxEl) tTaxEl.textContent = CURR + ' ' + fmt(taxAmt);
    document.getElementById('tGrand').textContent        = CURR + ' ' + fmt(grand);

    const discPct = subtotal > 0 ? ((itemDisc + billDisc) / subtotal) * 100 : 0;
    const hasPriceOverride = orderItems.some(i => i.overridePrice !== undefined && i.overridePrice !== null);
    const pinWrap = document.getElementById('managerPinWrap');
    if (pinWrap) pinWrap.style.display = (discPct > MAX_DISC_PCT + 0.01 || hasPriceOverride) ? 'block' : 'none';

    currentGrandTotal = grand;
    let canSubmit = orderItems.length > 0;

    if (splitMode) {
        const alloc = splitLegs.reduce((s, l) => s + (parseFloat(l.amount) || 0), 0);
        const diff  = alloc - grand;
        document.getElementById('splitAlloc').textContent = CURR + ' ' + fmt(alloc);
        const remEl = document.getElementById('splitRemainLabel');
        if (diff < -0.009) {
            remEl.textContent = 'Short: ' + CURR + ' ' + fmt(Math.abs(diff));
            remEl.style.color = 'var(--danger)';
            canSubmit = false;
        } else if (diff > 0.009) {
            remEl.textContent = 'Change: ' + CURR + ' ' + fmt(diff);
            remEl.style.color = 'var(--success)';
        } else {
            remEl.textContent = 'Balanced ✓';
            remEl.style.color = 'var(--success)';
        }
        document.getElementById('changeBanner').style.display = 'none';
    } else {
        const tenderedVal = document.getElementById('cashTendered').value;
        const banner = document.getElementById('changeBanner');
        if (tenderedVal !== '' && !isOutstanding && grand > 0) {
            const diff = (parseFloat(tenderedVal) || 0) - grand;
            banner.style.display = 'flex';
            document.getElementById('tChange').textContent = diff >= 0 ? CURR + ' ' + fmt(diff) : 'Short ' + CURR + ' ' + fmt(Math.abs(diff));
            banner.style.background = diff >= 0 ? 'var(--success-bg)' : 'var(--danger-bg)';
            banner.style.borderColor = diff >= 0 ? 'var(--success-border)' : 'var(--danger-border)';
            banner.style.color = diff >= 0 ? '#106039' : '#9e241b';
        } else {
            banner.style.display = 'none';
        }
    }
    document.getElementById('saveSaleBtn').disabled = !canSubmit;
}

// ── Customer & Contractor Project Selection ─────────────
document.getElementById('customerSearch').addEventListener('input', function () {
    const q = this.value.toLowerCase();
    const dd = document.getElementById('customerDropdown');
    dd.classList.add('open');
    dd.querySelectorAll('.customer-option').forEach(opt => {
        const name = (opt.dataset.name || '').toLowerCase();
        const phone = (opt.dataset.phone || '').toLowerCase();
        opt.style.display = (name.includes(q) || phone.includes(q)) ? '' : 'none';
    });
});
document.getElementById('customerSearch').addEventListener('focus', () => document.getElementById('customerDropdown').classList.add('open'));
document.addEventListener('click', (e) => {
    if (!e.target.closest('.customer-select-wrap')) document.getElementById('customerDropdown').classList.remove('open');
});

function selectCustomer(opt) {
    applyCustomer({
        id: parseInt(opt.dataset.id, 10),
        name: opt.dataset.name,
        type: opt.dataset.type || 'retail',
        outstanding: parseFloat(opt.dataset.outstanding) || 0,
        discPct: parseFloat(opt.dataset.disc) || 0
    });
}

function applyCustomer(cust, preProjectId = 0) {
    selectedCust = cust;
    document.getElementById('customerSearch').value = '';
    document.getElementById('customerDropdown').classList.remove('open');
    document.getElementById('scName').textContent = cust.name + (cust.type !== 'retail' ? ` (${cust.type.toUpperCase()})` : '');

    const scOut = document.getElementById('scOutstanding');
    if (cust.outstanding > 0) {
        scOut.textContent = 'Outstanding: ' + CURR + ' ' + fmt(cust.outstanding);
        scOut.style.display = '';
    } else { scOut.style.display = 'none'; }
    document.getElementById('selectedCustomer').classList.add('show');

    const toggle = document.getElementById('outstandingToggle');
    toggle.style.display = cust.id > 0 ? 'flex' : 'none';
    isOutstanding = false;
    document.getElementById('isOutstanding').checked = false;
    toggle.classList.remove('active');

    // Show contractor job sites if any
    const custProjects = PROJECTS.filter(p => Number(p.customer_id) === cust.id);
    const pWrap = document.getElementById('projectWrap');
    const pSel  = document.getElementById('posProject');
    if (custProjects.length > 0) {
        pWrap.style.display = 'block';
        pSel.innerHTML = '<option value="0">— General Account —</option>' + custProjects.map(p =>
            `<option value="${p.id}" ${Number(p.id) === preProjectId ? 'selected' : ''}>${escHtml(p.project_name)}</option>`
        ).join('');
    } else {
        pWrap.style.display = 'none';
        pSel.innerHTML = '';
    }

    // Auto-switch to Wholesale/Contractor pricing if applicable
    if (cust.type === 'contractor' || cust.type === 'wholesale') {
        setPriceTier(cust.type);
    } else {
        setPriceTier('retail');
    }
    if (splitMode) renderSplitRows();
}

function clearCustomer() {
    selectedCust = { id: 0, name: 'Walk-in Customer', type: 'retail', outstanding: 0, discPct: 0 };
    document.getElementById('selectedCustomer').classList.remove('show');
    document.getElementById('outstandingToggle').style.display = 'none';
    document.getElementById('projectWrap').style.display = 'none';
    isOutstanding = false;
    setPriceTier('retail');
    if (splitMode) renderSplitRows();
}

function toggleOutstanding() {
    isOutstanding = document.getElementById('isOutstanding').checked;
    document.getElementById('outstandingToggle').classList.toggle('active', isOutstanding);
    if (isOutstanding) {
        paymentMethod = 'Outstanding';
        document.querySelectorAll('.pay-pill').forEach(p => p.classList.remove('selected'));
    } else {
        paymentMethod = 'Cash';
        document.querySelector('.pay-pill[data-method="Cash"]').classList.add('selected');
    }
    recalc();
}

let currentGrandTotal = 0;
let splitMode = false;
let splitLegs = [];

function quickCash(mode) {
    const inp = document.getElementById('cashTendered');
    if (mode === 'exact') {
        inp.value = currentGrandTotal.toFixed(2);
    } else {
        const cur = parseFloat(inp.value) || 0;
        inp.value = (cur + mode).toFixed(2);
    }
    recalc();
}

function toggleSplitMode() {
    splitMode = !splitMode;
    document.getElementById('singlePayMethods').style.display = splitMode ? 'none' : '';
    document.getElementById('splitPayPanel').style.display = splitMode ? 'flex' : 'none';
    document.getElementById('cashTenderedWrap').style.opacity = splitMode ? '0.45' : '1';
    const btn = document.getElementById('splitToggleBtn');
    btn.classList.toggle('btn-dark', splitMode);
    btn.classList.toggle('btn-outline-secondary', !splitMode);
    btn.textContent = splitMode ? 'Single Tender (F8)' : 'Split Payment (F8)';

    if (splitMode) {
        isOutstanding = false;
        const cb = document.getElementById('isOutstanding');
        if (cb) cb.checked = false;
        document.getElementById('outstandingToggle').classList.remove('active');
        if (splitLegs.length < 2) {
            const half = Math.round((currentGrandTotal / 2) * 100) / 100;
            const rest = Math.max(0, Math.round((currentGrandTotal - half) * 100) / 100);
            splitLegs = [
                { method: 'Cash', amount: half > 0 ? half : '', reference: '' },
                { method: 'Card', amount: rest > 0 ? rest : '', reference: '' }
            ];
        }
        renderSplitRows();
    }
    recalc();
}

function addSplitRow(method = 'Bank Transfer') {
    splitLegs.push({ method, amount: '', reference: '' });
    renderSplitRows();
    recalc();
}

function removeSplitRow(idx) {
    if (splitLegs.length <= 1) return;
    splitLegs.splice(idx, 1);
    renderSplitRows();
    recalc();
}

function fillSplitRemainder() {
    if (!splitLegs.length) return;
    const lastIdx = splitLegs.length - 1;
    const prior = splitLegs.slice(0, lastIdx).reduce((s, l) => s + (parseFloat(l.amount) || 0), 0);
    const rem = Math.max(0, Math.round((currentGrandTotal - prior) * 100) / 100);
    splitLegs[lastIdx].amount = rem.toFixed(2);
    renderSplitRows();
    recalc();
}

function renderSplitRows() {
    const wrap = document.getElementById('splitRows');
    const methods = ['Cash', 'Card', 'Bank Transfer', 'Cheque'];
    if (selectedCust && selectedCust.id > 0) methods.push('Outstanding');
    wrap.innerHTML = splitLegs.map((leg, idx) => {
        if (leg.method === 'Outstanding' && (!selectedCust || selectedCust.id <= 0)) {
            leg.method = 'Cash';
        }
        const opts = methods.map(m =>
            `<option value="${m}" ${leg.method === m ? 'selected' : ''}>${m === 'Outstanding' ? 'Credit / Acct' : m}</option>`
        ).join('');
        return `<div class="split-row">
            <select class="form-select" onchange="splitLegs[${idx}].method=this.value;recalc()">${opts}</select>
            <input type="number" class="form-control mono" min="0" step="0.01" placeholder="Amount" value="${leg.amount}" oninput="splitLegs[${idx}].amount=this.value;recalc()">
            <input type="text" class="form-control mono" placeholder="Ref #" value="${escHtml(leg.reference || '')}" oninput="splitLegs[${idx}].reference=this.value">
            <button type="button" class="remove-btn" onclick="removeSplitRow(${idx})" title="Remove">✕</button>
        </div>`;
    }).join('');
}

// POS Hardware Keyboard Shortcuts (F2 Scan, F4 Hold, F8 Split, F9 Complete)
document.addEventListener('keydown', (e) => {
    if (e.key === 'F2') {
        e.preventDefault();
        const bc = document.getElementById('barcodeInput') || document.getElementById('productSearch');
        if (bc) { bc.focus(); bc.select(); }
    } else if (e.key === 'F4') {
        e.preventDefault();
        holdBill();
    } else if (e.key === 'F8') {
        e.preventDefault();
        toggleSplitMode();
    } else if (e.key === 'F9') {
        e.preventDefault();
        const btn = document.getElementById('saveSaleBtn');
        if (btn && !btn.disabled) submitSale();
    }
});

function selectPayment(btn) {
    if (isOutstanding) return;
    document.querySelectorAll('.pay-pill').forEach(p => p.classList.remove('selected'));
    btn.classList.add('selected');
    paymentMethod = btn.dataset.method;
}

function submitSale() {
    if (orderItems.length === 0) return;
    const serializedItems = orderItems.map(i => ({
        product_id:     i.id,
        variant_id:     i.variantId || 0,
        variant_name:   i.variantName || '',
        unit_id:        i.unitId || 0,
        unit_label:     i.unitLabel || 'pcs',
        qty:            i.qty,
        unit_price:     i.price,
        override_price: (i.overridePrice !== undefined && i.overridePrice !== null) ? i.overridePrice : null,
        item_discount:  i.itemDiscount,
        line_total:     lineTotal(i)
    }));

    const serializedPayments = splitMode
        ? splitLegs
            .map(l => ({ method: l.method, amount: parseFloat(l.amount) || 0, reference: (l.reference || '').trim() }))
            .filter(l => l.amount > 0)
        : [];

    if (splitMode && serializedPayments.length === 0) {
        window.showToast('Enter at least one split payment amount.', 'warning');
        return;
    }

    // Offline POS fallback: queue locally with UUID and sync automatically when online
    if (!navigator.onLine && window.HwPosOffline) {
        const entry = window.HwPosOffline.enqueueSale({
            customer_id:    selectedCust.id,
            payment_method: splitMode ? 'Split' : (isOutstanding ? 'Outstanding' : paymentMethod),
            price_tier:     priceTier,
            warehouse_id:   parseInt(document.getElementById('posWh').value, 10) || 0,
            project_id:     parseInt(document.getElementById('posProject')?.value, 10) || 0,
            bill_discount:  parseFloat(document.getElementById('billDiscount').value) || 0,
            is_outstanding: (!splitMode && isOutstanding) ? 1 : 0,
            payments:       serializedPayments,
            items:          serializedItems
        });
        orderItems = []; renderOrder(); clearCustomer();
        document.getElementById('billDiscount').value = 0;
        document.getElementById('cashTendered').value = '';
        if (splitMode) toggleSplitMode();
        recalc();
        window.showToast(`Offline sale queued (${entry.client_tx_uuid.slice(0,8)}). Will sync automatically when online!`, 'warning', 5000);
        return;
    }

    document.getElementById('fCustomerId').value     = selectedCust.id;
    document.getElementById('fPaymentMethod').value  = splitMode ? 'Split' : (isOutstanding ? 'Outstanding' : paymentMethod);
    document.getElementById('fPriceTier').value      = priceTier;
    document.getElementById('fWarehouseId').value    = document.getElementById('posWh').value || 0;
    document.getElementById('fProjectId').value      = document.getElementById('posProject')?.value || 0;
    document.getElementById('fBillDiscount').value   = document.getElementById('billDiscount').value || 0;
    document.getElementById('fIsOutstanding').value  = (!splitMode && isOutstanding) ? 1 : 0;
    document.getElementById('fAmountTendered').value = splitMode ? '' : document.getElementById('cashTendered').value;
    document.getElementById('fManagerPin').value     = document.getElementById('posManagerPin')?.value || '';
    document.getElementById('fPaymentsJson').value   = JSON.stringify(serializedPayments);
    document.getElementById('fItemsJson').value      = JSON.stringify(serializedItems);
    const btn = document.getElementById('saveSaleBtn');
    btn.disabled = true; btn.textContent = 'Saving Sale…';
    document.getElementById('saleForm').submit();
}

function holdBill() {
    if (orderItems.length === 0) { window.showToast('Add at least one item before holding a bill.', 'warning'); return; }
    fetch(`${BASE_URL}/ajax/sales_ajax.php?action=hold`, {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({
            customer: selectedCust, items: orderItems, paymentMethod, isOutstanding,
            billDiscount: parseFloat(document.getElementById('billDiscount').value) || 0, heldAt: new Date().toISOString()
        })
    }).then(r => r.json()).then(data => {
        if (data.success) {
            orderItems = []; renderOrder(); clearCustomer();
            document.getElementById('billDiscount').value = 0;
            document.getElementById('cashTendered').value = '';
            recalc();
            window.showToast('Bill suspended successfully.', 'success');
        } else { window.showToast(data.message || 'Failed to hold bill.', 'danger'); }
    }).catch(() => window.showToast('Network error holding bill.', 'danger'));
}

function fmt(n) { return parseFloat(n).toFixed(2).replace(/\B(?=(\d{3})+(?!\d))/g, ','); }
function escHtml(s) { return String(s).replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;').replace(/"/g,'&quot;'); }

// Hydrate resumed bill, quotation, or preselected contractor/project
if (RESUMED_BILL && Array.isArray(RESUMED_BILL.items)) {
    orderItems = RESUMED_BILL.items.map(it => {
        const meta = PRODUCT_META[it.id] || {};
        return {
            id: it.id, name: it.name || meta.name || 'Item',
            variantId: it.variantId || 0, variantName: it.variantName || '', variantWholesale: 0,
            unitId: it.unitId || 0, unitLabel: it.unitLabel || 'pcs', factor: it.factor || 1,
            basePrice: parseFloat(it.basePrice || it.price) || 0, price: parseFloat(it.price) || 0, priceTag: '',
            qty: parseFloat(it.qty) || 1, itemDiscount: parseFloat(it.itemDiscount) || 0,
            stock: meta.stock !== undefined ? meta.stock : (it.stock || 999)
        };
    });
    if (RESUMED_BILL.customer && RESUMED_BILL.customer.id > 0) applyCustomer(RESUMED_BILL.customer);
    if (RESUMED_BILL.billDiscount) document.getElementById('billDiscount').value = RESUMED_BILL.billDiscount;
    renderOrder();
    window.showToast(RESUMED_BILL.fromQuote ? `Loaded Quotation ${RESUMED_BILL.fromQuote}` : 'Resumed suspended bill.', 'info');
} else if (PRE_CUST_ID > 0) {
    const opt = document.querySelector(`.customer-option[data-id="${PRE_CUST_ID}"]`);
    if (opt) {
        applyCustomer({
            id: PRE_CUST_ID,
            name: opt.dataset.name,
            type: opt.dataset.type || 'retail',
            outstanding: parseFloat(opt.dataset.outstanding) || 0,
            discPct: parseFloat(opt.dataset.disc) || 0
        }, PRE_PROJ_ID);
    }
    recalc();
} else {
    recalc();
}
</script>

<?php include __DIR__ . '/../../includes/footer.php'; ?>
