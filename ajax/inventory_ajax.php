<?php
require_once __DIR__ . '/_auth.php';
$tenantId = require_ajax_auth($pdo, 'inventory.manage');

$st = $pdo->prepare("SELECT id, product_id, transaction_type, quantity, created_at FROM inventory_transactions WHERE tenant_id = ? ORDER BY id DESC LIMIT 100");
$st->execute([$tenantId]);
echo json_encode(['success' => true, 'data' => $st->fetchAll()]);
