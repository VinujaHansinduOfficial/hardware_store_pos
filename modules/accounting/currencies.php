<?php
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/helpers.php';

use App\Core\Auth;
use App\Core\Flash;
use App\Core\Money;
use App\Core\TenantScope;
use App\Services\CurrencyService;

Auth::requirePermission($pdo, 'accounting.manage');
$tenantId = TenantScope::id($pdo);

if (is_post()) {
    try {
        CurrencyService::upsertCurrency(
            $pdo,
            $tenantId,
            (string)($_POST['code'] ?? ''),
            (string)($_POST['name'] ?? ''),
            (string)($_POST['symbol'] ?? ''),
            (float)($_POST['exchange_rate'] ?? 0),
            !empty($_POST['is_active'])
        );
        Flash::set('success', 'Currency exchange rate saved.');
    } catch (Throwable $e) {
        Flash::set('danger', $e->getMessage());
    }
    redirect('currencies.php');
}

$currencies = CurrencyService::listCurrencies($pdo, $tenantId);

// Optional quick converter preview
$convOut = null;
if (isset($_GET['amt'], $_GET['from'], $_GET['to']) && (float)$_GET['amt'] > 0) {
    try {
        $inCents = Money::toCents((float)$_GET['amt']);
        $outCents = CurrencyService::convertCents($pdo, $tenantId, $inCents, (string)$_GET['from'], (string)$_GET['to']);
        $convOut = number_format((float)$_GET['amt'], 2) . ' ' . strtoupper((string)$_GET['from']) . ' = ' . Money::formatDecimal($outCents) . ' ' . strtoupper((string)$_GET['to']);
    } catch (Throwable $e) {
        $convOut = $e->getMessage();
    }
}

$pageTitle = page_title('Multi-Currency Exchange Rates');
include __DIR__ . '/../../includes/header.php';
include __DIR__ . '/../../includes/navbar.php';
?>

<div class="page-head">
    <div>
        <h1 class="page-head__title">Multi-Currency &amp; Exchange Rates</h1>
        <p class="page-head__sub">Manage supplier import currencies and exact integer-cent exchange conversions against your base store currency</p>
    </div>
    <div class="page-head__actions">
        <a href="index.php" class="btn btn-outline-secondary btn-sm">&larr; General Ledger</a>
    </div>
</div>

<div style="display:grid;grid-template-columns:360px minmax(0,1fr);gap:18px;align-items:start;">
    <div style="display:flex;flex-direction:column;gap:16px;">
        <section class="card">
            <div class="card-header"><h2 class="card-header__title">Add / Update Currency Rate</h2></div>
            <div class="card-body">
                <form method="post">
                    <?= csrf_field() ?>
                    <div style="display:grid;grid-template-columns:1fr 1fr;gap:10px;" class="mb-3">
                        <div>
                            <label class="form-label">ISO Code *</label>
                            <input type="text" name="code" class="form-control mono" maxlength="3" required placeholder="USD">
                        </div>
                        <div>
                            <label class="form-label">Symbol *</label>
                            <input type="text" name="symbol" class="form-control mono" required placeholder="$">
                        </div>
                    </div>
                    <div class="mb-3">
                        <label class="form-label">Currency Name *</label>
                        <input type="text" name="name" class="form-control" required placeholder="US Dollar">
                    </div>
                    <div class="mb-3">
                        <label class="form-label">Rate (Base units per 1 foreign unit) *</label>
                        <input type="number" name="exchange_rate" step="0.000001" min="0.000001" class="form-control mono" required placeholder="300.000000">
                    </div>
                    <label style="display:flex;align-items:center;gap:8px;margin-bottom:12px;">
                        <input type="checkbox" name="is_active" value="1" checked> Active
                    </label>
                    <button type="submit" class="btn btn-primary" style="width:100%;">Save Exchange Rate</button>
                </form>
            </div>
        </section>

        <section class="card">
            <div class="card-header"><h2 class="card-header__title">Exact Integer-Cent Converter</h2></div>
            <div class="card-body">
                <form method="get" style="display:flex;flex-direction:column;gap:8px;">
                    <input type="number" name="amt" step="0.01" min="0.01" class="form-control mono" placeholder="Amount" value="<?= e($_GET['amt'] ?? '100') ?>" required>
                    <div style="display:grid;grid-template-columns:1fr 1fr;gap:8px;">
                        <select name="from" class="form-select">
                            <?php foreach ($currencies as $c): ?>
                            <option value="<?= e($c['code']) ?>" <?= ($_GET['from'] ?? '') === $c['code'] ? 'selected' : '' ?>><?= e($c['code']) ?></option>
                            <?php endforeach; ?>
                        </select>
                        <select name="to" class="form-select">
                            <?php foreach ($currencies as $c): ?>
                            <option value="<?= e($c['code']) ?>" <?= ($_GET['to'] ?? '') === $c['code'] ? 'selected' : '' ?>><?= e($c['code']) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <button type="submit" class="btn btn-dark btn-sm">Convert</button>
                    <?php if ($convOut): ?>
                    <div class="alert alert-info mono" style="margin:6px 0 0;"><?= e($convOut) ?></div>
                    <?php endif; ?>
                </form>
            </div>
        </section>
    </div>

    <section class="card">
        <div class="card-header"><h2 class="card-header__title">Configured Currencies</h2></div>
        <div class="table-responsive">
            <table class="table table-stack">
                <thead><tr><th>Code</th><th>Name</th><th style="text-align:end;">Exchange Rate</th><th>Status</th></tr></thead>
                <tbody>
                    <?php foreach ($currencies as $c): ?>
                    <tr>
                        <td class="mono cell-primary"><?= e($c['code']) ?> (<?= e($c['symbol']) ?>)<?= $c['is_base'] ? ' <span class="status-badge status-badge--info">BASE</span>' : '' ?></td>
                        <td><?= e($c['name']) ?></td>
                        <td class="cell-num mono"><?= number_format((float)$c['exchange_rate'], 6) ?></td>
                        <td><?= active_badge($c['is_active']) ?></td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </section>
</div>

<?php include __DIR__ . '/../../includes/footer.php'; ?>
