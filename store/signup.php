<?php
/**
 * Commercial SaaS Self-Service Hardware Store Onboarding (14-Day Free Trial).
 */
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/helpers.php';

use App\Core\Flash;
use App\Core\Tenant;
use App\Services\AuditService;

$plans = $pdo->query("SELECT * FROM subscription_plans WHERE is_active = 1 ORDER BY monthly_price ASC")->fetchAll();
$createdInfo = null;

if (is_post()) {
    try {
        $pass = (string)($_POST['admin_password'] ?? '');
        if (strlen($pass) < 8) {
            throw new RuntimeException('Admin password must be at least 8 characters long.');
        }
        $tid = Tenant::provision(
            $pdo,
            trim((string)($_POST['business_name'] ?? '')),
            trim((string)($_POST['slug'] ?? '')),
            trim((string)($_POST['owner_email'] ?? '')),
            trim((string)($_POST['phone'] ?? '')),
            (int)($_POST['plan_id'] ?? ($plans[0]['id'] ?? 1)),
            trim((string)($_POST['admin_username'] ?? '')),
            $pass
        );
        AuditService::log($pdo, 'tenant.self_signup', 'tenant', $tid, ['slug' => trim((string)($_POST['slug'] ?? ''))], null, $tid);
        $createdInfo = [
            'tenant_id' => $tid,
            'business'  => trim((string)($_POST['business_name'] ?? '')),
            'username'  => trim((string)($_POST['admin_username'] ?? '')),
        ];
        Flash::set('success', "Your store workspace (#{$tid}) is ready with a 14-day free trial! Sign in below.");
    } catch (RuntimeException $e) {
        Flash::set('danger', $e->getMessage());
    } catch (Throwable $e) {
        Flash::set('danger', 'Could not create store workspace. The store slug or username may already be in use.');
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= e(APP_NAME) ?> — Start Your 14-Day Free Trial</title>
    <link rel="stylesheet" href="<?= BASE_URL ?>/assets/css/bootstrap.min.css">
    <link rel="stylesheet" href="<?= BASE_URL ?>/assets/css/style.css?v=2">
</head>
<body style="background:var(--bg);color:var(--text);">
<header class="site-header">
    <div class="header-inner">
        <a class="site-brand" href="index.php"><span><?= e(APP_NAME) ?><span class="site-brand__sub">Commercial SaaS Onboarding</span></span></a>
        <div style="display:flex;gap:8px;">
            <a href="<?= BASE_URL ?>/modules/auth/login.php" class="btn btn-sm btn-primary">Sign In</a>
        </div>
    </div>
</header>

<main class="app-main">
    <div class="app-container" style="max-width:640px;">
        <?php render_flashes(); ?>

        <?php if ($createdInfo): ?>
        <section class="card" style="margin-top:24px;">
            <div class="card-header"><h1 class="card-header__title">Workspace Provisioned</h1></div>
            <div class="card-body">
                <p><strong><?= e($createdInfo['business']) ?></strong> is now active on a 14-day trial with its own isolated database scope, default branch, and main warehouse.</p>
                <p>Admin Username: <code class="mono"><?= e($createdInfo['username']) ?></code></p>
                <a href="<?= BASE_URL ?>/modules/auth/login.php" class="btn btn-primary">Go to POS Login &rarr;</a>
            </div>
        </section>
        <?php else: ?>
        <section class="card" style="margin-top:24px;">
            <div class="card-header">
                <h1 class="card-header__title">Create Your Hardware Store POS Account</h1>
                <span class="status-badge status-badge--info">14-Day Free Trial</span>
            </div>
            <div class="card-body">
                <form method="post">
                    <?= csrf_field() ?>
                    <div class="mb-3">
                        <label class="form-label">Hardware Store / Company Name *</label>
                        <input type="text" name="business_name" class="form-control" required placeholder="e.g. Metro Hardware & Timber">
                    </div>
                    <div style="display:grid;grid-template-columns:1fr 1fr;gap:12px;" class="mb-3">
                        <div>
                            <label class="form-label">Workspace Slug *</label>
                            <input type="text" name="slug" class="form-control mono" required placeholder="metro-hardware">
                        </div>
                        <div>
                            <label class="form-label">Select Plan *</label>
                            <select name="plan_id" class="form-select" required>
                                <?php foreach ($plans as $pl): ?>
                                <option value="<?= (int)$pl['id'] ?>"><?= e($pl['name']) ?> (<?= format_money($pl['monthly_price']) ?>/mo)</option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                    </div>
                    <div style="display:grid;grid-template-columns:1fr 1fr;gap:12px;" class="mb-3">
                        <div>
                            <label class="form-label">Owner Email *</label>
                            <input type="email" name="owner_email" class="form-control" required>
                        </div>
                        <div>
                            <label class="form-label">Phone</label>
                            <input type="tel" name="phone" class="form-control mono">
                        </div>
                    </div>
                    <div style="display:grid;grid-template-columns:1fr 1fr;gap:12px;" class="mb-3">
                        <div>
                            <label class="form-label">Admin Username *</label>
                            <input type="text" name="admin_username" class="form-control mono" required>
                        </div>
                        <div>
                            <label class="form-label">Password (8+ chars) *</label>
                            <input type="password" name="admin_password" class="form-control" minlength="8" required>
                        </div>
                    </div>
                    <button type="submit" class="btn btn-primary" style="width:100%;">Launch Hardware Store POS</button>
                </form>
            </div>
        </section>
        <?php endif; ?>
    </div>
</main>
</body>
</html>
