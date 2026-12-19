<?php
require_once __DIR__ . '/_auth.php';
$tenantId = require_ajax_auth($pdo, 'customers.manage');

$st = $pdo->prepare("SELECT id, customer_id, amount, payment_method, payment_date FROM customer_payments WHERE tenant_id = ? ORDER BY id DESC LIMIT 100");
$st->execute([$tenantId]);
echo json_encode(['success' => true, 'data' => $st->fetchAll()]);
