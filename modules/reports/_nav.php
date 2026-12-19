<?php
$reportLinks = [
    ['file' => 'profit_loss.php',                 'label' => 'Profit & Loss'],
    ['file' => 'branch_comparison.php',           'label' => 'HQ Branch Report'],
    ['file' => 'tax_ledger.php',                  'label' => 'Tax & Ledger'],
    ['file' => 'advanced_analytics.php',          'label' => 'Advanced Analytics'],
    ['file' => 'stock_report.php',                'label' => 'Inventory Report'],
    ['file' => 'daily_sales.php',                 'label' => 'Daily Sales'],
    ['file' => 'monthly_sales.php',               'label' => 'Monthly Sales'],
    ['file' => 'sales_by_category.php',           'label' => 'By Category'],
    ['file' => 'sales_by_product.php',            'label' => 'By Product'],
    ['file' => 'purchase_report.php',             'label' => 'Purchases'],
    ['file' => 'customer_outstanding_report.php', 'label' => 'Receivables'],
    ['file' => 'supplier_outstanding_report.php', 'label' => 'Payables'],
];
$curRep = basename($_SERVER['SCRIPT_NAME'] ?? '');
?>
<nav aria-label="Reports navigation" style="display:flex;gap:6px;flex-wrap:wrap;margin-block-end:18px;" class="no-print">
    <?php foreach ($reportLinks as $rl): ?>
    <a href="<?= BASE_URL ?>/modules/reports/<?= $rl['file'] ?>"
       class="btn btn-sm <?= $curRep === $rl['file'] ? 'btn-dark' : 'btn-outline-secondary' ?>">
        <?= e($rl['label']) ?>
    </a>
    <?php endforeach; ?>
</nav>
