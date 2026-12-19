<?php
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../config/database.php';

use App\Core\Auth;
use App\Core\Tenant;
use App\Services\InventoryService;
use App\Services\UnitService;
use App\Services\WarehouseService;

header('Content-Type: application/json');

if (!Auth::check()) {
    http_response_code(401);
    echo json_encode(['success' => false, 'message' => 'Unauthorized']);
    exit;
}

$raw  = file_get_contents('php://input');
$body = json_decode($raw, true);
$batch = $body['sales'] ?? [];

if (!is_array($batch) || empty($batch)) {
    echo json_encode(['success' => false, 'message' => 'No offline sales supplied.']);
    exit;
}

$userId   = Auth::id();
$tenantId = Tenant::activeId($pdo);
$branchId = Auth::activeBranchId($pdo) ?: WarehouseService::getDefaultBranchId($pdo);
$results  = [];

foreach ($batch as $tx) {
    $uuid = trim((string)($tx['client_tx_uuid'] ?? ''));
    if ($uuid === '') continue;

    // Idempotency check
    $dup = $pdo->prepare("SELECT sale_id FROM offline_sync_logs WHERE client_tx_uuid = ? LIMIT 1");
    $dup->execute([$uuid]);
    if ($existing = $dup->fetch()) {
        $results[] = ['client_tx_uuid' => $uuid, 'status' => 'duplicate', 'sale_id' => (int)$existing['sale_id']];
        continue;
    }

    $items = $tx['items'] ?? [];
    if (empty($items)) {
        $results[] = ['client_tx_uuid' => $uuid, 'status' => 'failed', 'error' => 'Empty items'];
        continue;
    }

    try {
        $pdo->beginTransaction();

        $customerId    = (int)($tx['customer_id'] ?? 0);
        $paymentMethod = trim($tx['payment_method'] ?? 'Cash');
        $priceTier     = trim($tx['price_tier'] ?? 'retail');
        $billDiscount  = max(0.0, (float)($tx['bill_discount'] ?? 0));
        $isOutstanding = (int)($tx['is_outstanding'] ?? 0);
        $warehouseId   = (int)($tx['warehouse_id'] ?? 0) ?: WarehouseService::getDefaultWarehouseId($pdo, $branchId);
        $projectId     = (int)($tx['project_id'] ?? 0);

        $total = 0.0;
        foreach ($items as $it) $total += max(0.0, (float)($it['line_total'] ?? 0));
        $net = max(0.0, $total - $billDiscount);
        $status = $isOutstanding ? 'outstanding' : 'completed';

        $pdo->prepare("
            INSERT INTO sales
                (tenant_id, customer_id, user_id, branch_id, warehouse_id, project_id,
                 payment_method, price_tier, bill_discount, total_amount, net_amount, sale_date, status)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW(), ?)
        ")->execute([
            $tenantId, $customerId ?: null, $userId, $branchId ?: null, $warehouseId ?: null,
            $projectId ?: null, $paymentMethod, $priceTier, $billDiscount, $total, $net, $status
        ]);
        $saleId = (int)$pdo->lastInsertId();

        $itStmt = $pdo->prepare("
            INSERT INTO sale_items
                (sale_id, product_id, variant_id, variant_name, unit_id, unit_label, qty, base_qty, unit_price, item_discount, line_total)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
        ");

        foreach ($items as $it) {
            $pid  = (int)$it['product_id'];
            $vid  = !empty($it['variant_id']) ? (int)$it['variant_id'] : null;
            $vnam = !empty($it['variant_name']) ? (string)$it['variant_name'] : null;
            $uid  = !empty($it['unit_id']) ? (int)$it['unit_id'] : null;
            $qty  = max(0.0001, (float)$it['qty']);
            $conv = UnitService::resolveConversion($pdo, $pid, $uid);
            $baseQty = round($qty * max(0.0001, (float)$conv['conversion_factor']), 4);

            $itStmt->execute([
                $saleId, $pid, $vid, $vnam, $conv['unit_id'] ?: null, $conv['short_name'] ?? 'pcs',
                $qty, $baseQty, (float)$it['unit_price'], (float)($it['item_discount'] ?? 0), (float)$it['line_total']
            ]);

            InventoryService::recordMovement(
                $pdo, $pid, 'stock_out', $baseQty, 'sale', $saleId,
                "Offline Synced Sale #{$saleId}", $userId, $warehouseId ?: null, $vid
            );
        }

        if ($isOutstanding && $customerId > 0) {
            $pdo->prepare("UPDATE customers SET outstanding_balance = outstanding_balance + ? WHERE id = ?")
                ->execute([$net, $customerId]);
        }

        $pdo->prepare("
            INSERT INTO offline_sync_logs (client_tx_uuid, tenant_id, sale_id, status, payload_json, synced_at)
            VALUES (?, ?, ?, 'synced', ?, NOW())
        ")->execute([$uuid, $tenantId, $saleId, json_encode($tx)]);

        $pdo->commit();
        $results[] = ['client_tx_uuid' => $uuid, 'status' => 'synced', 'sale_id' => $saleId];
    } catch (Throwable $e) {
        $pdo->rollBack();
        $results[] = ['client_tx_uuid' => $uuid, 'status' => 'failed', 'error' => $e->getMessage()];
    }
}

echo json_encode(['success' => true, 'results' => $results]);
