<?php
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/helpers.php';

$products   = $pdo->query("SELECT id, name, sku, category_id, selling_price, stock_qty FROM products WHERE is_active = 1 ORDER BY name")->fetchAll();
$categories = $pdo->query("SELECT id, name FROM categories WHERE is_active = 1 ORDER BY name")->fetchAll();
$customers  = $pdo->query("SELECT id, name, phone, outstanding_balance FROM customers WHERE is_active = 1 ORDER BY name")->fetchAll();

$pageTitle = page_title('POS — New Sale');
include __DIR__ . '/../../includes/header.php';
include __DIR__ . '/../../includes/navbar.php';
?>

<style>
/* ── POS Workspace Layout ─────────────────────────────── */
.pos-wrap {
    display: grid;
    grid-template-columns: minmax(0, 1fr) 380px;
    gap: 18px;
    align-items: start;
}

.pos-left {
    display: flex;
    flex-direction: column;
    gap: 16px;
    min-width: 0;
}

/* Search & Category Chips */
.pos-search-bar {
    position: relative;
    margin-block-end: 12px;
}

.pos-search-bar svg {
    position: absolute;
    inset-inline-start: 13px;
    inset-block-start: 50%;
    transform: translateY(-50%);
    width: 17px;
    height: 17px;
    color: var(--muted);
    pointer-events: none;
}

#productSearch {
    padding-inline: 40px 66px;
    height: 44px;
    font-size: 0.94rem;
}

.pos-kbd-hint {
    position: absolute;
    inset-inline-end: 10px;
    inset-block-start: 50%;
    transform: translateY(-50%);
    font-family: var(--font-mono);
    font-size: 0.7rem;
    padding: 2px 7px;
    border-radius: 5px;
    background: var(--bg-2);
    border: 1px solid var(--border);
    color: var(--muted);
    pointer-events: none;
}

.cat-pills {
    display: flex;
    gap: 6px;
    flex-wrap: wrap;
    margin-block-end: 14px;
}

.cat-pill {
    padding: 5px 12px;
    border-radius: var(--radius-pill);
    border: 1.5px solid var(--border);
    background: var(--surface-subtle);
    color: var(--ink-secondary);
    font-size: 0.77rem;
    font-weight: 600;
    cursor: pointer;
    transition: all var(--trans);
}

.cat-pill:hover {
    border-color: var(--primary);
    color: var(--primary);
}

.cat-pill.active {
    background: var(--dark);
    border-color: var(--dark);
    color: #ffffff;
}

/* Product Grid */
.product-grid {
    display: grid;
    grid-template-columns: repeat(auto-fill, minmax(160px, 1fr));
    gap: 10px;
    max-block-size: clamp(260px, 48dvh, 460px);
    overflow-y: auto;
    padding: 2px 4px 4px 2px;
}

.prod-tile {
    background: var(--surface);
    border: 1.5px solid var(--border);
    border-radius: var(--radius);
    padding: 13px 12px;
    cursor: pointer;
    transition: border-color var(--trans), box-shadow var(--trans), transform var(--trans), background var(--trans);
    text-align: start;
    user-select: none;
    position: relative;
    display: flex;
    flex-direction: column;
    gap: 4px;
    font-family: inherit;
    color: inherit;
}

.prod-tile:hover:not(.out-of-stock) {
    border-color: var(--primary);
    box-shadow: var(--shadow-sm);
    transform: translateY(-2px);
    background: var(--primary-light);
}

.prod-tile.in-cart {
    border-color: var(--primary);
    box-shadow: inset 0 0 0 1px var(--primary);
}

.prod-tile.out-of-stock {
    opacity: 0.48;
    cursor: not-allowed;
    background: var(--surface-subtle);
}

.prod-tile__badge {
    position: absolute;
    inset-block-start: -7px;
    inset-inline-end: -7px;
    min-inline-size: 22px;
    block-size: 22px;
    padding-inline: 6px;
    border-radius: var(--radius-pill);
    background: var(--primary);
    color: #fff;
    font-family: var(--font-mono);
    font-size: 0.72rem;
    font-weight: 700;
    display: none;
    align-items: center;
    justify-content: center;
    box-shadow: 0 2px 6px rgba(217, 107, 6, 0.45);
}

.prod-tile.in-cart .prod-tile__badge {
    display: inline-flex;
}

.prod-tile .prod-name {
    font-family: var(--font-display);
    font-size: 0.85rem;
    font-weight: 700;
    color: var(--ink);
    line-height: 1.25;
    display: -webkit-box;
    -webkit-line-clamp: 2;
    -webkit-box-orient: vertical;
    overflow: hidden;
}

.prod-tile .prod-sku {
    font-family: var(--font-mono);
    font-size: 0.69rem;
    color: var(--muted);
}

.prod-tile__foot {
    margin-block-start: auto;
    padding-block-start: 6px;
    display: flex;
    align-items: baseline;
    justify-content: space-between;
    gap: 6px;
    border-block-start: 1px dashed var(--border);
}

.prod-tile .prod-price {
    font-family: var(--font-mono);
    font-size: 0.88rem;
    font-weight: 700;
    color: var(--primary-dark);
}

.prod-tile .prod-stock {
    font-family: var(--font-mono);
    font-size: 0.68rem;
    color: var(--muted);
    white-space: nowrap;
}

.prod-tile .prod-stock.low {
    color: var(--danger);
    font-weight: 700;
}

/* Order Table */
.order-items-wrap { min-block-size: 130px; }

.order-table { width: 100%; font-size: 0.85rem; border-collapse: collapse; }
.order-table th {
    font-size: 0.69rem;
    font-weight: 700;
    letter-spacing: 0.07em;
    text-transform: uppercase;
    color: var(--muted);
    padding: 9px 10px;
    border-block-end: 1.5px solid var(--border);
    background: var(--surface-subtle);
    text-align: start;
    white-space: nowrap;
}

.order-table td {
    padding: 9px 10px;
    border-block-end: 1px solid rgba(20, 23, 31, 0.06);
    vertical-align: middle;
}

.order-table tbody tr:last-child td { border-block-end: none; }

.qty-control {
    display: inline-flex;
    align-items: center;
    gap: 4px;
}

.qty-btn {
    width: 28px;
    height: 28px;
    border: 1.5px solid var(--border-strong);
    border-radius: 6px;
    background: var(--surface-subtle);
    cursor: pointer;
    font-size: 0.95rem;
    font-weight: 700;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    transition: all var(--trans);
    flex-shrink: 0;
    color: var(--ink);
}

.qty-btn:hover {
    background: var(--primary);
    border-color: var(--primary);
    color: #fff;
}

.qty-input {
    width: 48px;
    height: 28px;
    text-align: center;
    border: 1.5px solid var(--border-strong);
    border-radius: 6px;
    font-family: var(--font-mono);
    font-size: 0.83rem;
    padding: 0 4px;
    color: var(--ink);
    background: var(--surface);
}

.qty-input:focus { border-color: var(--primary); outline: none; }

.item-discount-input {
    width: 68px;
    height: 28px;
    text-align: end;
    border: 1.5px solid var(--border-strong);
    border-radius: 6px;
    font-family: var(--font-mono);
    font-size: 0.82rem;
    padding: 0 6px;
    color: var(--ink);
    background: var(--surface);
}

.item-discount-input:focus { border-color: var(--primary); outline: none; }

.remove-btn {
    background: none;
    border: none;
    color: var(--danger);
    cursor: pointer;
    width: 28px;
    height: 28px;
    border-radius: 6px;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    transition: background var(--trans);
    font-size: 0.95rem;
}

.remove-btn:hover { background: var(--danger-bg); }

/* Billing Panel */
.billing-panel {
    position: sticky;
    inset-block-start: calc(var(--nav-height) + 16px);
}

.bill-section-title {
    font-size: 0.7rem;
    font-weight: 700;
    letter-spacing: 0.08em;
    text-transform: uppercase;
    color: var(--muted);
    margin-block-end: 8px;
}

/* Customer Selector */
.customer-select-wrap { position: relative; }

.customer-dropdown {
    position: absolute;
    inset-block-start: calc(100% + 4px);
    inset-inline: 0;
    background: var(--surface);
    border: 1.5px solid var(--border-strong);
    border-radius: var(--radius);
    box-shadow: var(--shadow);
    z-index: 200;
    max-block-size: 210px;
    overflow-y: auto;
    display: none;
}

.customer-dropdown.open { display: block; }

.customer-option {
    padding: 9px 12px;
    cursor: pointer;
    transition: background var(--trans);
    border-block-end: 1px solid rgba(20, 23, 31, 0.06);
}

.customer-option:last-child { border-block-end: none; }
.customer-option:hover { background: var(--primary-light); }
.customer-option .c-name { font-weight: 600; font-size: 0.86rem; color: var(--ink); }
.customer-option .c-meta { font-size: 0.74rem; color: var(--muted); font-family: var(--font-mono); }
.customer-option .c-outstanding { color: var(--danger); font-weight: 700; }

.selected-customer {
    background: var(--primary-light);
    border: 1.5px solid var(--primary);
    border-radius: var(--radius-sm);
    padding: 9px 12px;
    display: none;
    align-items: center;
    justify-content: space-between;
    gap: 8px;
    margin-block-start: 8px;
}

.selected-customer.show { display: flex; }
.selected-customer .sc-name { font-weight: 700; font-size: 0.86rem; color: var(--ink); }
.selected-customer .sc-outstanding { font-family: var(--font-mono); font-size: 0.76rem; color: var(--danger); font-weight: 600; }
.selected-customer .sc-clear {
    background: none;
    border: none;
    cursor: pointer;
    color: var(--muted);
    font-size: 0.95rem;
    padding: 4px;
    border-radius: 4px;
    line-height: 1;
}
.selected-customer .sc-clear:hover { color: var(--danger); background: var(--danger-bg); }

/* Outstanding Toggle */
.outstanding-toggle {
    display: flex;
    align-items: center;
    gap: 10px;
    padding: 10px 12px;
    background: var(--surface-subtle);
    border-radius: var(--radius-sm);
    border: 1.5px solid var(--border);
    cursor: pointer;
    transition: all var(--trans);
    margin-block-start: 8px;
}

.outstanding-toggle:hover { border-color: var(--primary); }
.outstanding-toggle input[type="checkbox"] { width: 17px; height: 17px; accent-color: var(--danger); cursor: pointer; }
.outstanding-toggle label { font-size: 0.84rem; font-weight: 700; color: var(--ink); cursor: pointer; margin: 0; }
.outstanding-toggle .ot-sub { font-size: 0.74rem; color: var(--muted); }
.outstanding-toggle.active { background: var(--danger-bg); border-color: var(--danger); }
.outstanding-toggle.active label { color: var(--danger); }

/* Payment Methods */
.pay-methods {
    display: grid;
    grid-template-columns: repeat(2, 1fr);
    gap: 6px;
}

.pay-pill {
    padding: 8px 10px;
    border: 1.5px solid var(--border-strong);
    border-radius: var(--radius-sm);
    background: var(--surface);
    cursor: pointer;
    font-family: var(--font-body);
    font-size: 0.8rem;
    font-weight: 600;
    color: var(--ink-secondary);
    text-align: center;
    transition: all var(--trans);
    display: inline-flex;
    align-items: center;
    justify-content: center;
    gap: 6px;
}

.pay-pill:hover { border-color: var(--primary); color: var(--primary); }
.pay-pill.selected {
    background: var(--dark);
    border-color: var(--dark);
    color: #ffffff;
}

/* Bill Discount */
.bill-discount-wrap { position: relative; }
.bill-discount-wrap .currency-symbol {
    position: absolute;
    inset-inline-start: 12px;
    inset-block-start: 50%;
    transform: translateY(-50%);
    font-family: var(--font-mono);
    font-size: 0.8rem;
    font-weight: 600;
    color: var(--muted);
    pointer-events: none;
}
.bill-discount-wrap input { padding-inline-start: 46px; font-family: var(--font-mono); }

/* Totals Box */
.totals-box {
    background: var(--surface-subtle);
    border: 1px solid var(--border);
    border-radius: var(--radius);
    padding: 14px 16px;
}

.total-row {
    display: flex;
    justify-content: space-between;
    align-items: center;
    padding: 4px 0;
    font-size: 0.85rem;
}

.total-row .tl { color: var(--muted); }
.total-row .tv { font-family: var(--font-mono); font-weight: 600; color: var(--ink); }
.total-row .tv.discount { color: var(--danger); }
.total-row.grand {
    padding-block-start: 12px;
    margin-block-start: 8px;
    border-block-start: 1.5px solid var(--border);
}
.total-row.grand .tl { font-family: var(--font-display); font-size: 0.96rem; font-weight: 700; color: var(--ink); }
.total-row.grand .tv { font-family: var(--font-display); font-size: 1.4rem; font-weight: 800; color: var(--primary); }

#saveSaleBtn {
    width: 100%;
    padding: 13px 18px;
    font-size: 0.98rem;
    font-family: var(--font-display);
    font-weight: 700;
}

#holdBillBtn {
    width: 100%;
}

@media (max-width: 1080px) {
    .pos-wrap { grid-template-columns: minmax(0, 1fr) 330px; }
}

@media (max-width: 900px) {
    .pos-wrap { grid-template-columns: 1fr; }
    .billing-panel { position: static; }
    .product-grid { max-block-size: 320px; }
}

@media (max-width: 576px) {
    .product-grid { grid-template-columns: repeat(2, 1fr); gap: 8px; }
    .order-table th, .order-table td { padding: 6px 5px; font-size: 0.78rem; }
    .qty-input { width: 38px; }
    .item-discount-input { width: 52px; }
}
</style>

<!-- Page Header -->
<div class="page-head">
    <div>
        <h1 class="page-head__title">Point of Sale</h1>
        <p class="page-head__sub">Click products to add to bill &middot; Press <kbd>/</kbd> to search by name or SKU</p>
    </div>
    <div class="page-head__actions">
        <a href="suspended_bills.php" class="btn btn-outline-secondary btn-sm">Suspended Bills</a>
        <a href="daily_summary.php" class="btn btn-outline-secondary btn-sm">Daily Summary</a>
    </div>
</div>

<!-- POS Workspace -->
<div class="pos-wrap">

    <!-- LEFT: Product Catalog + Active Cart -->
    <div class="pos-left">
        <!-- Product Catalog Card -->
        <section class="card" aria-labelledby="catalogHeading">
            <div class="card-header">
                <h2 class="card-header__title" id="catalogHeading">Product Catalog</h2>
                <span class="toolbar-meta" id="productCount"><?= count($products) ?> items</span>
            </div>
            <div class="card-body">
                <div class="pos-search-bar">
                    <svg viewBox="0 0 20 20" fill="currentColor" aria-hidden="true"><path fill-rule="evenodd" d="M8 4a4 4 0 100 8 4 4 0 000-8zM2 8a6 6 0 1110.89 3.476l4.817 4.817a1 1 0 01-1.414 1.414l-4.816-4.816A6 6 0 012 8z" clip-rule="evenodd"/></svg>
                    <input type="search" id="productSearch" class="form-control" placeholder="Search by product name or SKU…" autocomplete="off" aria-label="Search products">
                    <span class="pos-kbd-hint">/</span>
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
                    <?php foreach ($products as $p): ?>
                    <button type="button"
                         class="prod-tile <?= $p['stock_qty'] <= 0 ? 'out-of-stock' : '' ?>"
                         data-id="<?= (int)$p['id'] ?>"
                         data-cat="<?= (int)($p['category_id'] ?? 0) ?>"
                         data-name="<?= e($p['name']) ?>"
                         data-sku="<?= e($p['sku'] ?? '') ?>"
                         data-price="<?= (float)$p['selling_price'] ?>"
                         data-stock="<?= (float)$p['stock_qty'] ?>"
                         onclick="addToOrder(this)"
                         <?= $p['stock_qty'] <= 0 ? 'disabled' : '' ?>>
                        <span class="prod-tile__badge" data-badge-for="<?= (int)$p['id'] ?>">0</span>
                        <div class="prod-name" title="<?= e($p['name']) ?>"><?= e($p['name']) ?></div>
                        <?php if ($p['sku']): ?>
                        <div class="prod-sku"><?= e($p['sku']) ?></div>
                        <?php endif; ?>
                        <div class="prod-tile__foot">
                            <span class="prod-price"><?= CURRENCY ?> <?= number_format($p['selling_price'], 2) ?></span>
                            <span class="prod-stock <?= $p['stock_qty'] <= 5 ? 'low' : '' ?>">
                                <?= $p['stock_qty'] <= 0 ? 'Out' : 'Qty ' . number_format($p['stock_qty'], 0) ?>
                            </span>
                        </div>
                    </button>
                    <?php endforeach; ?>
                </div>
            </div>
        </section>

        <!-- Current Order Card -->
        <section class="card" aria-labelledby="cartHeading">
            <div class="card-header">
                <h2 class="card-header__title" id="cartHeading">Order Items <span class="toolbar-meta" id="cartItemCount" style="margin-inline-start:6px;">(0)</span></h2>
                <button type="button" onclick="clearOrder()" class="btn btn-sm btn-outline-secondary" title="Clear all items">Clear Cart</button>
            </div>
            <div class="order-items-wrap">
                <div class="empty-state" id="emptyOrder" style="padding:36px 20px;">
                    <div class="empty-state__icon" aria-hidden="true">
                        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="9" cy="21" r="1"/><circle cx="20" cy="21" r="1"/><path d="M1 1h4l2.68 13.39a2 2 0 002 1.61h9.72a2 2 0 002-1.61L23 6H6"/></svg>
                    </div>
                    <div class="empty-state__title">Cart is empty</div>
                    <div class="empty-state__desc" style="margin-bottom:0;">Select any product tile above to start building an order.</div>
                </div>

                <div class="table-responsive" id="orderTableWrap" style="display:none;">
                    <table class="order-table" id="orderTable">
                        <thead>
                            <tr>
                                <th style="width:36%;">Product</th>
                                <th style="width:20%;">Qty</th>
                                <th style="width:14%;text-align:end;">Unit</th>
                                <th style="width:14%;text-align:end;">Discount</th>
                                <th style="width:12%;text-align:end;">Total</th>
                                <th style="width:4%;"></th>
                            </tr>
                        </thead>
                        <tbody id="orderBody"></tbody>
                    </table>
                </div>
            </div>
        </section>
    </div>

    <!-- RIGHT: Billing & Checkout Panel -->
    <aside class="billing-panel" aria-label="Checkout summary">
        <div class="card">
            <div class="card-header">
                <h2 class="card-header__title">Checkout</h2>
                <span class="toolbar-meta"><?= CURRENCY ?></span>
            </div>
            <div class="card-body" style="display:flex;flex-direction:column;gap:16px;">

                <!-- Customer -->
                <div>
                    <div class="bill-section-title">Customer</div>
                    <div class="customer-select-wrap">
                        <input type="text" class="form-control" id="customerSearch"
                               placeholder="Search customer or leave Walk-in…" autocomplete="off" aria-label="Search customer">
                        <div class="customer-dropdown" id="customerDropdown">
                            <div class="customer-option" data-id="0" data-name="Walk-in Customer" data-outstanding="0" onclick="selectCustomer(this)">
                                <div class="c-name">Walk-in Customer</div>
                                <div class="c-meta">Standard counter sale</div>
                            </div>
                            <?php foreach ($customers as $c): ?>
                            <div class="customer-option"
                                 data-id="<?= (int)$c['id'] ?>"
                                 data-name="<?= e($c['name']) ?>"
                                 data-phone="<?= e($c['phone'] ?? '') ?>"
                                 data-outstanding="<?= (float)$c['outstanding_balance'] ?>"
                                 onclick="selectCustomer(this)">
                                <div class="c-name"><?= e($c['name']) ?></div>
                                <div class="c-meta">
                                    <?= $c['phone'] ? e($c['phone']) . ' · ' : '' ?>
                                    <?php if ($c['outstanding_balance'] > 0): ?>
                                    <span class="c-outstanding">Due: <?= CURRENCY ?> <?= number_format($c['outstanding_balance'], 2) ?></span>
                                    <?php else: ?>
                                    Clear account
                                    <?php endif; ?>
                                </div>
                            </div>
                            <?php endforeach; ?>
                        </div>
                        <div class="selected-customer" id="selectedCustomer">
                            <div>
                                <div class="sc-name" id="scName"></div>
                                <div class="sc-outstanding" id="scOutstanding" style="display:none;"></div>
                            </div>
                            <button type="button" class="sc-clear" onclick="clearCustomer()" title="Change customer" aria-label="Clear selected customer">✕</button>
                        </div>
                    </div>

                    <!-- Outstanding toggle -->
                    <div class="outstanding-toggle" id="outstandingToggle" style="display:none;" onclick="document.getElementById('isOutstanding').click()">
                        <input type="checkbox" id="isOutstanding" onclick="event.stopPropagation();" onchange="toggleOutstanding()">
                        <div>
                            <label for="isOutstanding">Mark as Credit / Outstanding</label>
                            <div class="ot-sub">Add invoice amount to customer balance</div>
                        </div>
                    </div>
                </div>

                <!-- Payment Method -->
                <div>
                    <div class="bill-section-title">Payment Method</div>
                    <div class="pay-methods" role="group" aria-label="Payment method">
                        <button type="button" class="pay-pill selected" data-method="Cash" onclick="selectPayment(this)">Cash</button>
                        <button type="button" class="pay-pill" data-method="Card" onclick="selectPayment(this)">Card</button>
                        <button type="button" class="pay-pill" data-method="Bank Transfer" onclick="selectPayment(this)">Bank Transfer</button>
                        <button type="button" class="pay-pill" data-method="Cheque" onclick="selectPayment(this)">Cheque</button>
                    </div>
                </div>

                <!-- Bill Discount -->
                <div>
                    <label for="billDiscount" class="bill-section-title" style="display:block;">Bill Discount</label>
                    <div class="bill-discount-wrap">
                        <span class="currency-symbol"><?= CURRENCY ?></span>
                        <input type="number" id="billDiscount" class="form-control" value="0" min="0" step="0.01"
                               oninput="recalc()" placeholder="0.00">
                    </div>
                </div>

                <!-- Totals -->
                <div class="totals-box">
                    <div class="total-row">
                        <span class="tl">Subtotal</span>
                        <span class="tv" id="tSubtotal"><?= CURRENCY ?> 0.00</span>
                    </div>
                    <div class="total-row">
                        <span class="tl">Item Discounts</span>
                        <span class="tv discount" id="tItemDiscount">− <?= CURRENCY ?> 0.00</span>
                    </div>
                    <div class="total-row">
                        <span class="tl">Bill Discount</span>
                        <span class="tv discount" id="tBillDiscount">− <?= CURRENCY ?> 0.00</span>
                    </div>
                    <div class="total-row grand">
                        <span class="tl">Grand Total</span>
                        <span class="tv" id="tGrand"><?= CURRENCY ?> 0.00</span>
                    </div>
                </div>

                <!-- Actions -->
                <div style="display:flex;flex-direction:column;gap:8px;">
                    <button type="button" id="saveSaleBtn" class="btn btn-primary" onclick="submitSale()" disabled>
                        Complete Sale
                    </button>
                    <button type="button" id="holdBillBtn" class="btn btn-outline-secondary" onclick="holdBill()">
                        Hold / Suspend Bill
                    </button>
                </div>

            </div>
        </div>
    </aside>

</div>

<!-- Hidden form for submission -->
<form id="saleForm" method="POST" action="<?= BASE_URL ?>/ajax/sales_ajax.php" style="display:none;">
    <input type="hidden" name="customer_id" id="fCustomerId" value="0">
    <input type="hidden" name="payment_method" id="fPaymentMethod" value="Cash">
    <input type="hidden" name="bill_discount" id="fBillDiscount" value="0">
    <input type="hidden" name="is_outstanding" id="fIsOutstanding" value="0">
    <input type="hidden" name="items_json" id="fItemsJson" value="[]">
</form>

<script>
const CURR = <?= json_encode(CURRENCY) ?>;

let orderItems     = [];
let selectedCust   = { id: 0, name: 'Walk-in Customer', outstanding: 0 };
let paymentMethod  = 'Cash';
let isOutstanding  = false;
let activeCat      = '';

// ── Keyboard shortcut: '/' focuses product search ───────
document.addEventListener('keydown', (e) => {
    if (e.key === '/' && document.activeElement.tagName !== 'INPUT' && document.activeElement.tagName !== 'TEXTAREA') {
        e.preventDefault();
        document.getElementById('productSearch').focus();
    }
});

// ── Category & Search Filter ────────────────────────────
function filterCategory(btn) {
    document.querySelectorAll('.cat-pill').forEach(b => b.classList.remove('active'));
    btn.classList.add('active');
    activeCat = btn.dataset.cat || '';
    applyProductFilters();
}

function applyProductFilters() {
    const q = document.getElementById('productSearch').value.trim().toLowerCase();
    const tiles = document.querySelectorAll('.prod-tile');
    let visible = 0;
    tiles.forEach(t => {
        const matchText = !q || t.dataset.name.toLowerCase().includes(q) || (t.dataset.sku || '').toLowerCase().includes(q);
        const matchCat  = !activeCat || t.dataset.cat === activeCat;
        const show = matchText && matchCat;
        t.style.display = show ? '' : 'none';
        if (show) visible++;
    });
    document.getElementById('productCount').textContent = visible + ' item' + (visible === 1 ? '' : 's');
}

document.getElementById('productSearch').addEventListener('input', applyProductFilters);

// ── Add to order ────────────────────────────────────────
function addToOrder(tile) {
    if (tile.classList.contains('out-of-stock')) return;

    const id    = parseInt(tile.dataset.id, 10);
    const name  = tile.dataset.name;
    const price = parseFloat(tile.dataset.price);
    const stock = parseFloat(tile.dataset.stock);

    const existing = orderItems.find(i => i.id === id);
    if (existing) {
        if (existing.qty >= stock) {
            window.showToast(`Max available stock (${stock}) reached for ${name}.`, 'warning');
            return;
        }
        existing.qty++;
    } else {
        orderItems.push({ id, name, price, qty: 1, itemDiscount: 0, stock });
    }

    renderOrder();
}

// ── Sync tile badges ────────────────────────────────────
function syncTileBadges() {
    const qtyById = new Map(orderItems.map(i => [i.id, i.qty]));
    document.querySelectorAll('.prod-tile').forEach(tile => {
        const id = parseInt(tile.dataset.id, 10);
        const q = qtyById.get(id) || 0;
        tile.classList.toggle('in-cart', q > 0);
        const badge = tile.querySelector('.prod-tile__badge');
        if (badge) badge.textContent = q;
    });
}

// ── Render order table ──────────────────────────────────
function renderOrder() {
    const tbody = document.getElementById('orderBody');
    const wrap  = document.getElementById('orderTableWrap');
    const empty = document.getElementById('emptyOrder');
    const totalUnits = orderItems.reduce((s, i) => s + i.qty, 0);
    document.getElementById('cartItemCount').textContent = `(${totalUnits})`;

    syncTileBadges();

    if (orderItems.length === 0) {
        wrap.style.display = 'none';
        empty.style.display = 'block';
        recalc();
        return;
    }

    wrap.style.display = 'block';
    empty.style.display = 'none';

    tbody.innerHTML = orderItems.map((item, idx) => `
        <tr>
            <td>
                <div class="cell-primary" style="font-size:0.84rem;line-height:1.25;">${escHtml(item.name)}</div>
                <div class="cell-sub mono">${CURR} ${fmt(item.price)} · Stock: ${item.stock}</div>
            </td>
            <td>
                <div class="qty-control">
                    <button type="button" class="qty-btn" onclick="changeQty(${idx}, -1)" aria-label="Decrease quantity">−</button>
                    <input class="qty-input" type="number" min="1" max="${item.stock}"
                           value="${item.qty}" onchange="setQty(${idx}, this.value)" aria-label="Quantity">
                    <button type="button" class="qty-btn" onclick="changeQty(${idx}, 1)" aria-label="Increase quantity">+</button>
                </div>
            </td>
            <td class="cell-num">${fmt(item.price)}</td>
            <td style="text-align:end;">
                <input class="item-discount-input" type="number" min="0" step="0.01"
                       value="${item.itemDiscount}" placeholder="0"
                       onchange="setItemDiscount(${idx}, this.value)"
                       aria-label="Item discount">
            </td>
            <td class="cell-num cell-primary">${fmt(lineTotal(item))}</td>
            <td style="text-align:end;">
                <button type="button" class="remove-btn" onclick="removeItem(${idx})" title="Remove item" aria-label="Remove item">✕</button>
            </td>
        </tr>
    `).join('');

    recalc();
}

function lineTotal(item) {
    return Math.max(0, (item.price * item.qty) - item.itemDiscount);
}

function changeQty(idx, delta) {
    const item = orderItems[idx];
    const newQty = item.qty + delta;
    if (newQty < 1) { removeItem(idx); return; }
    if (newQty > item.stock) {
        window.showToast(`Only ${item.stock} units in stock.`, 'warning');
        return;
    }
    item.qty = newQty;
    renderOrder();
}

function setQty(idx, val) {
    const q = Math.max(1, Math.min(parseInt(val, 10) || 1, orderItems[idx].stock));
    orderItems[idx].qty = q;
    renderOrder();
}

function setItemDiscount(idx, val) {
    orderItems[idx].itemDiscount = Math.max(0, parseFloat(val) || 0);
    renderOrder();
}

function removeItem(idx) {
    orderItems.splice(idx, 1);
    renderOrder();
}

function clearOrder() {
    if (orderItems.length === 0) return;
    orderItems = [];
    renderOrder();
    window.showToast('Cart cleared.', 'info');
}

function recalc() {
    const subtotal = orderItems.reduce((s, i) => s + i.price * i.qty, 0);
    const itemDisc = orderItems.reduce((s, i) => s + i.itemDiscount, 0);
    const billDisc = Math.max(0, parseFloat(document.getElementById('billDiscount').value) || 0);
    const grand    = Math.max(0, subtotal - itemDisc - billDisc);

    document.getElementById('tSubtotal').textContent     = CURR + ' ' + fmt(subtotal);
    document.getElementById('tItemDiscount').textContent = '− ' + CURR + ' ' + fmt(itemDisc);
    document.getElementById('tBillDiscount').textContent = '− ' + CURR + ' ' + fmt(billDisc);
    document.getElementById('tGrand').textContent        = CURR + ' ' + fmt(grand);

    document.getElementById('saveSaleBtn').disabled = orderItems.length === 0;
}

// ── Customer Selector ───────────────────────────────────
document.getElementById('customerSearch').addEventListener('input', function () {
    const q = this.value.toLowerCase();
    const dd = document.getElementById('customerDropdown');
    dd.classList.add('open');
    dd.querySelectorAll('.customer-option').forEach(opt => {
        const name  = (opt.dataset.name  || '').toLowerCase();
        const phone = (opt.dataset.phone || '').toLowerCase();
        opt.style.display = (name.includes(q) || phone.includes(q)) ? '' : 'none';
    });
});

document.getElementById('customerSearch').addEventListener('focus', function () {
    document.getElementById('customerDropdown').classList.add('open');
});

document.addEventListener('click', function (e) {
    if (!e.target.closest('.customer-select-wrap')) {
        document.getElementById('customerDropdown').classList.remove('open');
    }
});

function selectCustomer(opt) {
    selectedCust = {
        id:          parseInt(opt.dataset.id, 10),
        name:        opt.dataset.name,
        outstanding: parseFloat(opt.dataset.outstanding) || 0
    };

    document.getElementById('customerSearch').value = '';
    document.getElementById('customerDropdown').classList.remove('open');
    document.getElementById('scName').textContent = selectedCust.name;

    const scOut = document.getElementById('scOutstanding');
    if (selectedCust.outstanding > 0) {
        scOut.textContent = 'Outstanding: ' + CURR + ' ' + fmt(selectedCust.outstanding);
        scOut.style.display = '';
    } else {
        scOut.style.display = 'none';
    }

    document.getElementById('selectedCustomer').classList.add('show');

    const toggle = document.getElementById('outstandingToggle');
    toggle.style.display = selectedCust.id > 0 ? 'flex' : 'none';
    isOutstanding = false;
    document.getElementById('isOutstanding').checked = false;
    toggle.classList.remove('active');
}

function clearCustomer() {
    selectedCust = { id: 0, name: 'Walk-in Customer', outstanding: 0 };
    document.getElementById('selectedCustomer').classList.remove('show');
    document.getElementById('customerSearch').value = '';
    document.getElementById('outstandingToggle').style.display = 'none';
    isOutstanding = false;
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
}

function selectPayment(btn) {
    if (isOutstanding) return;
    document.querySelectorAll('.pay-pill').forEach(p => p.classList.remove('selected'));
    btn.classList.add('selected');
    paymentMethod = btn.dataset.method;
}

// ── Submit Sale ─────────────────────────────────────────
function submitSale() {
    if (orderItems.length === 0) return;

    document.getElementById('fCustomerId').value    = selectedCust.id;
    document.getElementById('fPaymentMethod').value = isOutstanding ? 'Outstanding' : paymentMethod;
    document.getElementById('fBillDiscount').value  = document.getElementById('billDiscount').value || 0;
    document.getElementById('fIsOutstanding').value = isOutstanding ? 1 : 0;
    document.getElementById('fItemsJson').value     = JSON.stringify(orderItems.map(i => ({
        product_id:    i.id,
        qty:           i.qty,
        unit_price:    i.price,
        item_discount: i.itemDiscount,
        line_total:    lineTotal(i)
    })));

    const btn = document.getElementById('saveSaleBtn');
    btn.disabled = true;
    btn.textContent = 'Saving Sale…';
    document.getElementById('saleForm').submit();
}

// ── Hold Bill ───────────────────────────────────────────
function holdBill() {
    if (orderItems.length === 0) {
        window.showToast('Add at least one item before holding a bill.', 'warning');
        return;
    }

    const billData = {
        customer: selectedCust,
        items: orderItems,
        paymentMethod,
        isOutstanding,
        billDiscount: parseFloat(document.getElementById('billDiscount').value) || 0,
        heldAt: new Date().toISOString()
    };

    fetch('<?= BASE_URL ?>/ajax/sales_ajax.php?action=hold', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify(billData)
    }).then(r => r.json()).then(data => {
        if (data.success) {
            orderItems = [];
            renderOrder();
            clearCustomer();
            document.getElementById('billDiscount').value = 0;
            recalc();
            window.showToast('Bill suspended successfully.', 'success');
        } else {
            window.showToast('Failed to hold bill: ' + (data.message || 'Unknown error'), 'danger');
        }
    }).catch(() => window.showToast('Network error while holding bill.', 'danger'));
}

function fmt(n) {
    return parseFloat(n).toFixed(2).replace(/\B(?=(\d{3})+(?!\d))/g, ',');
}

function escHtml(s) {
    return String(s).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;');
}

recalc();
</script>

<?php include __DIR__ . '/../../includes/footer.php'; ?>
