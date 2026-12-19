<?php
$currentUri = parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH) ?: '';

$navIsActive = static function (array $prefixes) use ($currentUri): bool {
    foreach ($prefixes as $prefix) {
        if (str_contains($currentUri, $prefix)) {
            return true;
        }
    }
    return false;
};

$navItems = [
    [
        'label' => 'Dashboard',
        'href'  => BASE_URL . '/modules/dashboard/index.php',
        'match' => ['/modules/dashboard/', '/hardware-store-pos/index.php'],
        'icon'  => '<path d="M3 10.5L10 3.5l7 7V17a1 1 0 01-1 1h-4v-5H8v5H4a1 1 0 01-1-1v-6.5z"/>',
        'cta'   => false,
    ],
    [
        'label' => 'Products',
        'href'  => BASE_URL . '/modules/products/index.php',
        'match' => ['/modules/products/', '/modules/inventory/'],
        'icon'  => '<path d="M4 3a2 2 0 100 4h12a2 2 0 100-4H4z"/><path fill-rule="evenodd" d="M3 8h14v7a2 2 0 01-2 2H5a2 2 0 01-2-2V8zm5 3a1 1 0 011-1h2a1 1 0 110 2H9a1 1 0 01-1-1z" clip-rule="evenodd"/>',
        'cta'   => false,
    ],
    [
        'label' => 'Categories',
        'href'  => BASE_URL . '/modules/categories/index.php',
        'match' => ['/modules/categories/'],
        'icon'  => '<path d="M5 3a2 2 0 00-2 2v2a2 2 0 002 2h2a2 2 0 002-2V5a2 2 0 00-2-2H5zm0 8a2 2 0 00-2 2v2a2 2 0 002 2h2a2 2 0 002-2v-2a2 2 0 00-2-2H5zm6-6a2 2 0 012-2h2a2 2 0 012 2v2a2 2 0 01-2 2h-2a2 2 0 01-2-2V5zm0 8a2 2 0 012-2h2a2 2 0 012 2v2a2 2 0 01-2 2h-2a2 2 0 01-2-2v-2z"/>',
        'cta'   => false,
    ],
    [
        'label' => 'Subcategories',
        'href'  => BASE_URL . '/modules/subcategories/index.php',
        'match' => ['/modules/subcategories/'],
        'icon'  => '<path fill-rule="evenodd" d="M3 4a1 1 0 000 2h12a1 1 0 100-2H3zm0 5a1 1 0 000 2h8a1 1 0 100-2H3zm0 5a1 1 0 100 2h10a1 1 0 100-2H3z" clip-rule="evenodd"/>',
        'cta'   => false,
    ],
    [
        'label' => 'Suppliers',
        'href'  => BASE_URL . '/modules/suppliers/index.php',
        'match' => ['/modules/suppliers/'],
        'icon'  => '<path d="M8 16.5a1.5 1.5 0 11-3 0 1.5 1.5 0 013 0zM15 16.5a1.5 1.5 0 11-3 0 1.5 1.5 0 013 0z"/><path d="M3 4a1 1 0 00-1 1v10a1 1 0 001 1h1.05a2.5 2.5 0 014.9 0H11a1 1 0 001-1V5a1 1 0 00-1-1H3z"/><path d="M14 7h2l2 5v2h-1.05a2.5 2.5 0 00-4.9 0H11V7h3z"/>',
        'cta'   => false,
    ],
    [
        'label' => 'Customers',
        'href'  => BASE_URL . '/modules/customers/index.php',
        'match' => ['/modules/customers/'],
        'icon'  => '<path d="M13 6a3 3 0 11-6 0 3 3 0 016 0zM18 8a2 2 0 11-4 0 2 2 0 014 0zM14 15a4 4 0 00-8 0v1h8v-1zM6 8a2 2 0 11-4 0 2 2 0 014 0z"/>',
        'cta'   => false,
    ],
    [
        'label' => 'Sales History',
        'href'  => BASE_URL . '/modules/purchases/history.php',
        'match' => ['/modules/purchases/'],
        'icon'  => '<path fill-rule="evenodd" d="M6 2a2 2 0 00-2 2v12a2 2 0 002 2h8a2 2 0 002-2V7.414A2 2 0 0015.414 6L12 2.586A2 2 0 0010.586 2H6zm2 6a1 1 0 000 2h4a1 1 0 100-2H8zm0 4a1 1 0 100 2h4a1 1 0 100-2H8z" clip-rule="evenodd"/>',
        'cta'   => false,
    ],
    [
        'label' => 'Reports',
        'href'  => BASE_URL . '/modules/sales/daily_summary.php',
        'match' => ['/modules/sales/daily_summary.php', '/modules/reports/'],
        'icon'  => '<path d="M2 11a1 1 0 011-1h2a1 1 0 011 1v5a1 1 0 01-1 1H3a1 1 0 01-1-1v-5zM8 7a1 1 0 011-1h2a1 1 0 011 1v9a1 1 0 01-1 1H9a1 1 0 01-1-1V7zm6-4a1 1 0 011-1h2a1 1 0 011 1v13a1 1 0 01-1 1h-2a1 1 0 01-1-1V3z"/>',
        'cta'   => false,
    ],
    [
        'label' => 'Open POS',
        'href'  => BASE_URL . '/modules/sales/pos.php',
        'match' => ['/modules/sales/pos.php', '/modules/sales/receipt.php', '/modules/sales/suspended_bills.php'],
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
                <span class="site-brand__sub">Retail &amp; Inventory</span>
            </span>
        </a>

        <nav class="site-nav" aria-label="Primary">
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
            </ul>
        </nav>
    </div>
</header>

<main id="main-content" class="app-main">
    <div class="app-container">
