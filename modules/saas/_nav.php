<?php
$saasLinks = [
    ['href' => BASE_URL . '/modules/saas/tenants.php',           'file' => 'tenants.php',         'label' => 'Tenants'],
    ['href' => BASE_URL . '/modules/saas/subscriptions.php',     'file' => 'subscriptions.php',   'label' => 'Subscriptions'],
    ['href' => BASE_URL . '/modules/saas/backups.php',           'file' => 'backups.php',         'label' => 'Encrypted Backups'],
    ['href' => BASE_URL . '/modules/saas/health.php',            'file' => 'health.php',          'label' => 'Platform Health'],
    ['href' => BASE_URL . '/modules/saas/offline_sync.php',      'file' => 'offline_sync.php',    'label' => 'Offline Sync'],
    ['href' => BASE_URL . '/modules/mobile/owner_dashboard.php', 'file' => 'owner_dashboard.php', 'label' => 'Mobile Owner App'],
];
$curSaas = basename($_SERVER['SCRIPT_NAME'] ?? '');
?>
<nav aria-label="SaaS administration" style="display:flex;gap:6px;flex-wrap:wrap;margin-block-end:18px;">
    <?php foreach ($saasLinks as $sl): ?>
    <a href="<?= $sl['href'] ?>" class="btn btn-sm <?= $curSaas === $sl['file'] ? 'btn-dark' : 'btn-outline-secondary' ?>">
        <?= e($sl['label']) ?>
    </a>
    <?php endforeach; ?>
</nav>
