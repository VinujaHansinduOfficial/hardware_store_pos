<?php
/**
 * Secure Customer Self-Service Portal.
 * Strict Customer Isolation: Every query filters by authenticated customer_id + tenant_id.
 */
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/helpers.php';

use App\Core\CustomerPortalAuth;
use App\Core\Flash;

$tenantId = 1;

if (is_post()) {
    $act = (string)($_POST['action'] ?? '');
    try {
        if ($act === 'logout') {
            CustomerPortalAuth::logout();
            Flash::set('info', 'Signed out of Customer Portal.');
            redirect('portal.php');
        } elseif ($act === 'login') {
            $u = CustomerPortalAuth::attempt($pdo, $tenantId, (string)($_POST['email'] ?? ''), (string)($_POST['password'] ?? ''));
            if (!$u) {
                throw new RuntimeException('Invalid email or password.');
            }
            Flash::set('success', 'Welcome back, ' . $u['name'] . '!');
            redirect('portal.php');
        } elseif ($act === 'register') {
            $u = CustomerPortalAuth::register(
                $pdo,
                $tenantId,
                (string)($_POST['name'] ?? ''),
                (string)($_POST['email'] ?? ''),
                (string)($_POST['phone'] ?? ''),
                (string)($_POST['password'] ?? ''),
                (string)($_POST['address'] ?? '')
            );
            Flash::set('success', 'Customer account created! Welcome, ' . $u['name'] . '.');
            redirect('portal.php');
        } elseif ($act === 'support_ticket') {
            $cur = CustomerPortalAuth::current();
            if (!$cur) throw new RuntimeException('Please sign in first.');
            $subj = trim((string)($_POST['subject'] ?? ''));
            $msg  = trim((string)($_POST['message'] ?? ''));
            if ($subj === '' || $msg === '') throw new RuntimeException('Subject and message are required.');
            $pdo->prepare("
                INSERT INTO customer_support_tickets (tenant_id, customer_id, subject, message, status)
                VALUES (?, ?, ?, ?, 'open')
            ")->execute([(int)$cur['tenant_id'], (int)$cur['customer_id'], $subj, $msg]);
            Flash::set('success', 'Support request submitted.');
            redirect('portal.php');
        }
    } catch (Throwable $e) {
        Flash::set('danger', $e->getMessage());
    }
}

$cur = CustomerPortalAuth::current();
$profile = null;
$orders = $sales = $quotes = $deliveries = $tickets = [];

if ($cur) {
    $cid = (int)$cur['customer_id'];
    $tid = (int)$cur['tenant_id'];

    $pSt = $pdo->prepare("SELECT * FROM customers WHERE id = ? AND tenant_id = ? LIMIT 1");
    $pSt->execute([$cid, $tid]);
    $profile = $pSt->fetch();

    $oSt = $pdo->prepare("SELECT * FROM online_orders WHERE customer_id = ? AND tenant_id = ? ORDER BY id DESC LIMIT 30");
    $oSt->execute([$cid, $tid]);
    $orders = $oSt->fetchAll();

    $sSt = $pdo->prepare("SELECT id, invoice_number, sale_date, net_amount, paid_amount, balance_due, status FROM sales WHERE customer_id = ? AND tenant_id = ? ORDER BY sale_date DESC LIMIT 30");
    $sSt->execute([$cid, $tid]);
    $sales = $sSt->fetchAll();

    $qSt = $pdo->prepare("SELECT id, quote_number, quote_date, valid_until, total_amount, status FROM quotations WHERE customer_id = ? AND tenant_id = ? ORDER BY id DESC LIMIT 20");
    $qSt->execute([$cid, $tid]);
    $quotes = $qSt->fetchAll();

    $dSt = $pdo->prepare("SELECT delivery_number, scheduled_date, delivery_address, status, received_by_name, delivered_at FROM deliveries WHERE customer_id = ? AND tenant_id = ? ORDER BY id DESC LIMIT 20");
    $dSt->execute([$cid, $tid]);
    $deliveries = $dSt->fetchAll();

    $tSt = $pdo->prepare("SELECT * FROM customer_support_tickets WHERE customer_id = ? AND tenant_id = ? ORDER BY id DESC LIMIT 15");
    $tSt->execute([$cid, $tid]);
    $tickets = $tSt->fetchAll();
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= e(APP_NAME) ?> — Customer Portal</title>
    <link rel="stylesheet" href="<?= BASE_URL ?>/assets/css/bootstrap.min.css">
    <link rel="stylesheet" href="<?= BASE_URL ?>/assets/css/style.css?v=2">
</head>
<body style="background:var(--bg);color:var(--text);">
<header class="site-header">
    <div class="header-inner">
        <a class="site-brand" href="index.php"><span><?= e(APP_NAME) ?><span class="site-brand__sub">Customer Self-Service Portal</span></span></a>
        <div style="display:flex;gap:8px;align-items:center;">
            <a href="index.php" class="btn btn-sm btn-outline-secondary">Browse Catalogue</a>
            <?php if ($cur): ?>
            <?= post_action_btn('portal.php', ['action' => 'logout'], 'Sign Out', 'btn btn-sm btn-dark') ?>
            <?php endif; ?>
        </div>
    </div>
</header>

<main class="app-main">
    <div class="app-container">
        <?php render_flashes(); ?>

        <?php if (!$cur): ?>
        <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(320px,1fr));gap:20px;max-width:820px;margin:24px auto;">
            <section class="card">
                <div class="card-header"><h2 class="card-header__title">Customer Sign In</h2></div>
                <div class="card-body">
                    <form method="post">
                        <?= csrf_field() ?>
                        <input type="hidden" name="action" value="login">
                        <div class="mb-3"><label class="form-label">Email *</label><input type="email" name="email" class="form-control" required></div>
                        <div class="mb-3"><label class="form-label">Password *</label><input type="password" name="password" class="form-control" required></div>
                        <button type="submit" class="btn btn-primary" style="width:100%;">Sign In</button>
                    </form>
                </div>
            </section>
            <section class="card">
                <div class="card-header"><h2 class="card-header__title">Register Account</h2></div>
                <div class="card-body">
                    <form method="post">
                        <?= csrf_field() ?>
                        <input type="hidden" name="action" value="register">
                        <div class="mb-2"><label class="form-label">Full Name / Company *</label><input type="text" name="name" class="form-control" required></div>
                        <div class="mb-2"><label class="form-label">Email *</label><input type="email" name="email" class="form-control" required></div>
                        <div class="mb-2"><label class="form-label">Phone *</label><input type="tel" name="phone" class="form-control mono" required></div>
                        <div class="mb-2"><label class="form-label">Address</label><input type="text" name="address" class="form-control"></div>
                        <div class="mb-3"><label class="form-label">Password (min 8 chars) *</label><input type="password" name="password" minlength="8" class="form-control" required></div>
                        <button type="submit" class="btn btn-dark" style="width:100%;">Create Portal Account</button>
                    </form>
                </div>
            </section>
        </div>
        <?php else: ?>
        <div class="page-head">
            <div>
                <h1 class="page-head__title">Welcome, <?= e($profile['name'] ?? $cur['name']) ?></h1>
                <p class="page-head__sub"><?= e(ucfirst($profile['customer_type'] ?? 'retail')) ?> Account &middot; <?= e($cur['email']) ?></p>
            </div>
        </div>

        <section class="kpi-grid">
            <div class="kpi-card kpi-card--danger"><div><div class="kpi-card__label">Outstanding Balance</div><div class="kpi-card__value"><?= format_money($profile['outstanding_balance'] ?? 0) ?></div><div class="kpi-card__meta">Credit Limit: <?= format_money($profile['credit_limit'] ?? 0) ?></div></div></div>
            <div class="kpi-card kpi-card--info"><div><div class="kpi-card__label">Online Orders</div><div class="kpi-card__value"><?= count($orders) ?></div><div class="kpi-card__meta">Tracked requests</div></div></div>
            <div class="kpi-card kpi-card--success"><div><div class="kpi-card__label">Invoices</div><div class="kpi-card__value"><?= count($sales) ?></div><div class="kpi-card__meta">Purchase history</div></div></div>
            <div class="kpi-card kpi-card--primary"><div><div class="kpi-card__label">Quotations</div><div class="kpi-card__value"><?= count($quotes) ?></div><div class="kpi-card__meta">Estimates &amp; BOQs</div></div></div>
        </section>

        <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(340px,1fr));gap:18px;">
            <section class="card">
                <div class="card-header"><h2 class="card-header__title">Online Orders &amp; Deliveries</h2></div>
                <div class="table-responsive">
                    <table class="table table-stack">
                        <thead><tr><th>Order #</th><th>Fulfillment</th><th style="text-align:end;">Total</th><th>Status</th></tr></thead>
                        <tbody>
                            <?php if (empty($orders)): ?>
                            <tr><td colspan="4" class="cell-sub">No online orders yet.</td></tr>
                            <?php else: foreach ($orders as $o): ?>
                            <tr>
                                <td class="mono"><?= e($o['order_number']) ?></td>
                                <td><?= ucfirst(e($o['fulfillment_type'])) ?></td>
                                <td class="cell-num mono"><?= format_money($o['total_amount']) ?></td>
                                <td><span class="status-badge status-badge--info"><?= ucfirst(str_replace('_', ' ', e($o['status']))) ?></span></td>
                            </tr>
                            <?php endforeach; endif; ?>
                        </tbody>
                    </table>
                </div>
            </section>

            <section class="card">
                <div class="card-header"><h2 class="card-header__title">Purchase Invoices &amp; Balances</h2></div>
                <div class="table-responsive">
                    <table class="table table-stack">
                        <thead><tr><th>Invoice</th><th>Date</th><th style="text-align:end;">Net</th><th style="text-align:end;">Balance Due</th></tr></thead>
                        <tbody>
                            <?php if (empty($sales)): ?>
                            <tr><td colspan="4" class="cell-sub">No invoices yet.</td></tr>
                            <?php else: foreach ($sales as $s): ?>
                            <tr>
                                <td class="mono"><?= e($s['invoice_number'] ?: ('#' . $s['id'])) ?></td>
                                <td class="mono cell-sub"><?= date('d M Y', strtotime($s['sale_date'])) ?></td>
                                <td class="cell-num mono"><?= format_money($s['net_amount']) ?></td>
                                <td class="cell-num mono" style="color:<?= (float)$s['balance_due'] > 0 ? 'var(--danger)' : 'var(--success)' ?>;"><?= format_money($s['balance_due']) ?></td>
                            </tr>
                            <?php endforeach; endif; ?>
                        </tbody>
                    </table>
                </div>
            </section>

            <section class="card">
                <div class="card-header"><h2 class="card-header__title">Quotations &amp; Deliveries</h2></div>
                <div class="card-body">
                    <h3 style="font-size:0.9rem;margin-bottom:8px;">Quotations</h3>
                    <?php if (empty($quotes)): ?><div class="cell-sub" style="margin-bottom:12px;">No quotations recorded.</div>
                    <?php else: foreach ($quotes as $q): ?>
                    <div style="display:flex;justify-content:space-between;padding:5px 0;border-bottom:1px solid var(--border);font-size:0.85rem;">
                        <span class="mono"><?= e($q['quote_number']) ?></span>
                        <span class="mono"><?= format_money($q['total_amount']) ?> &middot; <?= ucfirst(e($q['status'])) ?></span>
                    </div>
                    <?php endforeach; endif; ?>

                    <h3 style="font-size:0.9rem;margin:14px 0 8px;">Delivery Tracking</h3>
                    <?php if (empty($deliveries)): ?><div class="cell-sub">No scheduled deliveries.</div>
                    <?php else: foreach ($deliveries as $d): ?>
                    <div style="display:flex;justify-content:space-between;padding:5px 0;border-bottom:1px solid var(--border);font-size:0.85rem;">
                        <span class="mono"><?= e($d['delivery_number']) ?></span>
                        <span class="status-badge status-badge--info"><?= ucfirst(str_replace('_', ' ', e($d['status']))) ?></span>
                    </div>
                    <?php endforeach; endif; ?>
                </div>
            </section>

            <section class="card">
                <div class="card-header"><h2 class="card-header__title">Support Requests</h2></div>
                <div class="card-body">
                    <form method="post" style="margin-bottom:14px;">
                        <?= csrf_field() ?>
                        <input type="hidden" name="action" value="support_ticket">
                        <div class="mb-2"><input type="text" name="subject" class="form-control" placeholder="Subject (e.g. Delivery reschedule)" required></div>
                        <div class="mb-2"><textarea name="message" rows="2" class="form-control" placeholder="How can we help?" required></textarea></div>
                        <button type="submit" class="btn btn-sm btn-primary">Send Request</button>
                    </form>
                    <?php foreach ($tickets as $tk): ?>
                    <div style="border-top:1px solid var(--border);padding:8px 0;font-size:0.84rem;">
                        <div style="display:flex;justify-content:space-between;">
                            <strong><?= e($tk['subject']) ?></strong>
                            <span class="status-badge status-badge--info"><?= ucfirst(e($tk['status'])) ?></span>
                        </div>
                        <div class="cell-sub"><?= e($tk['message']) ?></div>
                        <?php if ($tk['staff_reply']): ?><div style="margin-top:4px;color:var(--primary);">Reply: <?= e($tk['staff_reply']) ?></div><?php endif; ?>
                    </div>
                    <?php endforeach; ?>
                </div>
            </section>
        </div>
        <?php endif; ?>
    </div>
</main>
</body>
</html>
