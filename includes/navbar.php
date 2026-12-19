<?php
use App\Core\Auth;
use App\Core\TenantScope;

Auth::requireLogin();
$authUser = Auth::user();

if (!isset($pdo)) {
    require_once __DIR__ . '/../config/database.php';
}

$currentUri = parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH) ?: '';

$navIsActive = static function (array $prefixes) use ($currentUri): bool {
    foreach ($prefixes as $prefix) {
        if (str_contains($currentUri, $prefix)) {
            return true;
        }
    }
    return false;
};

// Live low-stock alert count (tenant-scoped) + active branch name
$lowStockAlertCount = 0;
$activeBranchName = '';
try {
    $navTenantId = TenantScope::id($pdo);
    $lsSt = $pdo->prepare("SELECT COUNT(*) FROM products WHERE tenant_id = ? AND is_active = 1 AND stock_qty <= reorder_level");
    $lsSt->execute([$navTenantId]);
    $lowStockAlertCount = (int)$lsSt->fetchColumn();
    $abId = Auth::activeBranchId($pdo);
    if ($abId > 0) {
        $bSt = $pdo->prepare("SELECT name FROM branches WHERE id = ? AND tenant_id = ?");
        $bSt->execute([$abId, $navTenantId]);
        $activeBranchName = (string)($bSt->fetchColumn() ?: '');
    }
} catch (Throwable $e) {
    $lowStockAlertCount = 0;
}

$navItems = [
    [
        'label' => 'Dashboard',
        'href'  => BASE_URL . '/modules/dashboard/index.php',
        'match' => ['/modules/dashboard/', '/hardware-store-pos/index.php'],
        'perm'  => 'dashboard.view',
        'icon'  => '<path d="M3 10.5L10 3.5l7 7V17a1 1 0 01-1 1h-4v-5H8v5H4a1 1 0 01-1-1v-6.5z"/>',
        'cta'   => false,
    ],
    [
        'label' => 'Products',
        'href'  => BASE_URL . '/modules/products/index.php',
        'match' => ['/modules/products/', '/modules/categories/', '/modules/subcategories/', '/modules/units/', '/modules/pricing/'],
        'perm'  => 'products.manage',
        'icon'  => '<path d="M4 3a2 2 0 100 4h12a2 2 0 100-4H4z"/><path fill-rule="evenodd" d="M3 8h14v7a2 2 0 01-2 2H5a2 2 0 01-2-2V8zm5 3a1 1 0 011-1h2a1 1 0 110 2H9a1 1 0 01-1-1z" clip-rule="evenodd"/>',
        'cta'   => false,
    ],
    [
        'label' => 'Inventory',
        'href'  => BASE_URL . '/modules/inventory/stock_history.php',
        'match' => ['/modules/inventory/stock_', '/modules/warehouses/', '/modules/branches/'],
        'perm'  => 'inventory.manage',
        'icon'  => '<path fill-rule="evenodd" d="M5 3a2 2 0 00-2 2v10a2 2 0 002 2h10a2 2 0 002-2V5a2 2 0 00-2-2H5zm1 4a1 1 0 011-1h6a1 1 0 110 2H7a1 1 0 01-1-1zm1 3a1 1 0 100 2h6a1 1 0 100-2H7zm-1 4a1 1 0 011-1h4a1 1 0 110 2H7a1 1 0 01-1-1z" clip-rule="evenodd"/>',
        'cta'   => false,
    ],
    [
        'label' => 'Purchases',
        'href'  => BASE_URL . '/modules/purchases/orders.php',
        'match' => ['/modules/purchases/orders.php', '/modules/purchases/purchase_order.php', '/modules/purchases/grn.php'],
        'perm'  => 'purchases.manage',
        'icon'  => '<path d="M8 16.5a1.5 1.5 0 11-3 0 1.5 1.5 0 013 0zM15 16.5a1.5 1.5 0 11-3 0 1.5 1.5 0 013 0z"/><path d="M3 4a1 1 0 00-1 1v10a1 1 0 001 1h1.05a2.5 2.5 0 014.9 0H11a1 1 0 001-1V5a1 1 0 00-1-1H3z"/><path d="M14 7h2l2 5v2h-1.05a2.5 2.5 0 00-4.9 0H11V7h3z"/>',
        'cta'   => false,
    ],
    [
        'label' => 'Deliveries',
        'href'  => BASE_URL . '/modules/deliveries/index.php',
        'match' => ['/modules/deliveries/'],
        'perm'  => 'deliveries.manage',
        'icon'  => '<path d="M3 4a1 1 0 011-1h9a1 1 0 011 1v3h2.586a1 1 0 01.707.293l1.414 1.414A1 1 0 0119 9.414V14a1 1 0 01-1 1h-1a2 2 0 11-4 0H8a2 2 0 11-4 0H3a1 1 0 01-1-1V5a1 1 0 011-1z"/>',
        'cta'   => false,
    ],
    [
        'label' => 'Quotes',
        'href'  => BASE_URL . '/modules/quotations/index.php',
        'match' => ['/modules/quotations/'],
        'perm'  => 'quotations.manage',
        'icon'  => '<path fill-rule="evenodd" d="M4 4a2 2 0 012-2h4.586A2 2 0 0112 2.586L15.414 6A2 2 0 0116 7.414V16a2 2 0 01-2 2H6a2 2 0 01-2-2V4zm2 6a1 1 0 011-1h6a1 1 0 110 2H7a1 1 0 01-1-1zm1 3a1 1 0 100 2h4a1 1 0 100-2H7z" clip-rule="evenodd"/>',
        'cta'   => false,
    ],
    [
        'label' => 'Expenses',
        'href'  => BASE_URL . '/modules/expenses/index.php',
        'match' => ['/modules/expenses/', '/modules/sales/closing_report.php'],
        'perm'  => 'expenses.manage',
        'icon'  => '<path d="M4 4a2 2 0 00-2 2v1h16V6a2 2 0 00-2-2H4z"/><path fill-rule="evenodd" d="M18 9H2v5a2 2 0 002 2h12a2 2 0 002-2V9zM5 12a1 1 0 011-1h2a1 1 0 110 2H6a1 1 0 01-1-1z" clip-rule="evenodd"/>',
        'cta'   => false,
    ],
    [
        'label' => 'Reports',
        'href'  => BASE_URL . '/modules/reports/profit_loss.php',
        'match' => ['/modules/reports/', '/modules/sales/daily_summary.php', '/modules/purchases/history.php'],
        'perm'  => 'reports.view',
        'icon'  => '<path d="M2 11a1 1 0 011-1h2a1 1 0 011 1v5a1 1 0 01-1 1H3a1 1 0 01-1-1v-5zM8 7a1 1 0 011-1h2a1 1 0 011 1v9a1 1 0 01-1 1H9a1 1 0 01-1-1V7zm6-4a1 1 0 011-1h2a1 1 0 011 1v13a1 1 0 01-1 1h-2a1 1 0 01-1-1V3z"/>',
        'cta'   => false,
    ],
    [
        'label' => 'Contacts',
        'href'  => BASE_URL . '/modules/customers/index.php',
        'match' => ['/modules/customers/', '/modules/suppliers/', '/modules/contractors/'],
        'perm'  => 'customers.manage',
        'icon'  => '<path d="M13 6a3 3 0 11-6 0 3 3 0 016 0zM18 8a2 2 0 11-4 0 2 2 0 014 0zM14 15a4 4 0 00-8 0v1h8v-1zM6 8a2 2 0 11-4 0 2 2 0 014 0z"/>',
        'cta'   => false,
    ],
    [
        'label' => 'SaaS',
        'href'  => BASE_URL . '/modules/saas/tenants.php',
        'match' => ['/modules/saas/', '/modules/mobile/'],
        'perm'  => 'saas.manage',
        'icon'  => '<path d="M5.5 16a3.5 3.5 0 01-.369-6.98 4 4 0 117.753-1.977A4.5 4.5 0 1113.5 16h-8z"/>',
        'cta'   => false,
    ],
    [
        'label' => 'Users',
        'href'  => BASE_URL . '/modules/users/index.php',
        'match' => ['/modules/users/', '/modules/admin/'],
        'perm'  => 'users.manage',
        'icon'  => '<path fill-rule="evenodd" d="M10 2a4 4 0 00-4 4v1H5a1 1 0 00-.994.89l-1 9A1 1 0 004 18h12a1 1 0 00.994-1.11l-1-9A1 1 0 0015 7h-1V6a4 4 0 00-4-4zm2 5V6a2 2 0 10-4 0v1h4z" clip-rule="evenodd"/>',
        'cta'   => false,
    ],
    [
        'label' => 'POS',
        'href'  => BASE_URL . '/modules/sales/pos.php',
        'match' => ['/modules/sales/pos.php', '/modules/sales/receipt.php', '/modules/sales/suspended_bills.php', '/modules/sales/refund_return.php', '/modules/sales/shifts.php'],
        'perm'  => 'pos.access',
        'icon'  => '<path d="M4 4a2 2 0 00-2 2v1h16V6a2 2 0 00-2-2H4z"/><path fill-rule="evenodd" d="M18 9H2v5a2 2 0 002 2h12a2 2 0 002-2V9zM4 13a1 1 0 011-1h1a1 1 0 110 2H5a1 1 0 01-1-1zm5-1a1 1 0 100 2h1a1 1 0 100-2H9z" clip-rule="evenodd"/>',
        'cta'   => true,
    ],
];
?>
<header id="siteHeader" class="site-header">
    <div class="header-inner">
        <a class="site-brand" href="<?= BASE_URL ?>/modules/dashboard/index.php">
            <span class="site-brand__mark" aria-hidden="true">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round">
                    <path d="M14.7 6.3a1 1 0 000 1.4l1.6 1.6a1 1 0 001.4 0l3.77-3.77a6 6 0 01-7.94 7.94l-6.91 6.91a2.12 2.12 0 01-3-3l6.91-6.91a6 6 0 017.94-7.94l-3.76 3.76z"/>
                </svg>
            </span>
            <span>
                <?= e(APP_NAME) ?>
                <span class="site-brand__sub"><?= e($activeBranchName ?: ($authUser['role_name'] ?? 'Store')) ?> &middot; <?= e($authUser['full_name'] ?? 'Staff') ?></span>
            </span>
        </a>

        <nav class="site-nav" aria-label="Primary">
            <?php if (Auth::can($pdo, 'inventory.manage')): ?>
            <a href="<?= BASE_URL ?>/modules/inventory/low_stock.php"
               class="nav-pill"
               style="width:auto;padding:7px 10px;position:relative;"
               title="<?= $lowStockAlertCount ?> low-stock alert<?= $lowStockAlertCount === 1 ? '' : 's' ?>"
               <?= str_contains($currentUri, '/modules/inventory/low_stock.php') ? 'aria-current="page"' : '' ?>>
                <svg viewBox="0 0 20 20" fill="currentColor" aria-hidden="true"><path d="M10 2a6 6 0 00-6 6v3.586l-.707.707A1 1 0 004 14h12a1 1 0 00.707-1.707L16 11.586V8a6 6 0 00-6-6zM10 18a3 3 0 01-3-3h6a3 3 0 01-3 3z"/></svg>
                <?php if ($lowStockAlertCount > 0): ?>
                <span style="background:#e03e32;color:#fff;font-family:var(--font-mono);font-size:0.65rem;font-weight:700;padding:1px 6px;border-radius:999px;line-height:1.3;"><?= $lowStockAlertCount ?></span>
                <?php endif; ?>
            </a>
            <?php endif; ?>

            <button
                class="menu-button"
                type="button"
                popovertarget="site-menu"
                popovertargetaction="toggle"
                aria-controls="site-menu"
            >
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true">
                    <path d="M4 6h16M4 12h16M4 18h16"/>
                </svg>
                <span>Menu</span>
            </button>

            <ul id="site-menu" class="site-menu" popover="auto">
                <?php foreach ($navItems as $item):
                    if (!empty($item['perm']) && !Auth::can($pdo, $item['perm'])) continue;
                    $active = $navIsActive($item['match']);
                    $classes = 'nav-pill' . ($item['cta'] ? ' nav-pill--cta' : '');
                ?>
                <li>
                    <a class="<?= $classes ?>"
                       href="<?= $item['href'] ?>"
                       <?= $active ? 'aria-current="page"' : '' ?>>
                        <svg viewBox="0 0 20 20" fill="currentColor" aria-hidden="true"><?= $item['icon'] ?></svg>
                        <span><?= e($item['label']) ?></span>
                    </a>
                </li>
                <?php endforeach; ?>
                <li>
                    <a class="nav-pill" href="<?= BASE_URL ?>/modules/auth/change_password.php" title="Change Password & Manager PIN">
                        <svg viewBox="0 0 20 20" fill="currentColor" aria-hidden="true"><path fill-rule="evenodd" d="M5 9V7a5 5 0 0110 0v2a2 2 0 012 2v5a2 2 0 01-2 2H5a2 2 0 01-2-2v-5a2 2 0 012-2zm8-2v2H7V7a3 3 0 016 0z" clip-rule="evenodd"/></svg>
                        <span>Security</span>
                    </a>
                </li>
                <li>
                    <a class="nav-pill" href="<?= BASE_URL ?>/modules/auth/logout.php" title="Sign out">
                        <svg viewBox="0 0 20 20" fill="currentColor" aria-hidden="true"><path fill-rule="evenodd" d="M3 3a1 1 0 00-1 1v12a1 1 0 102 0V4a1 1 0 00-1-1zm10.293 9.293a1 1 0 001.414 1.414l3-3a1 1 0 000-1.414l-3-3a1 1 0 10-1.414 1.414L14.586 9H7a1 1 0 100 2h7.586l-1.293 1.293z" clip-rule="evenodd"/></svg>
                        <span>Logout</span>
                    </a>
                </li>
            </ul>
        </nav>
    </div>
</header>

<main id="main-content" class="app-main">
    <div class="app-container">
        <?php render_flashes(); ?>
