<?php
require_once __DIR__ . '/_auth.php';
$tenantId = require_ajax_auth($pdo, 'suppliers.manage');

$st = $pdo->prepare("SELECT id, name, phone, outstanding_balance FROM suppliers WHERE is_active = 1 AND tenant_id = ? ORDER BY name ASC LIMIT 200");
$st->execute([$tenantId]);
echo json_encode(['success' => true, 'data' => $st->fetchAll()]);
