<?php
require_once __DIR__ . '/_auth.php';
$tenantId = require_ajax_auth($pdo, 'purchases.manage');

$st = $pdo->prepare("SELECT id, invoice_number, supplier_id, total_amount, paid_amount, balance_amount, created_at FROM purchases WHERE tenant_id = ? ORDER BY id DESC LIMIT 100");
$st->execute([$tenantId]);
echo json_encode(['success' => true, 'data' => $st->fetchAll()]);
