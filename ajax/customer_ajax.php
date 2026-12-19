<?php
require_once __DIR__ . '/_auth.php';
$tenantId = require_ajax_auth($pdo, 'customers.manage');

$st = $pdo->prepare("SELECT id, name, phone, customer_type, outstanding_balance, credit_limit FROM customers WHERE is_active = 1 AND tenant_id = ? ORDER BY name ASC LIMIT 200");
$st->execute([$tenantId]);
echo json_encode(['success' => true, 'data' => $st->fetchAll()]);
