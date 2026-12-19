<?php
require_once __DIR__ . '/_auth.php';

use App\Core\Auth;
use App\Core\TenantScope;
use App\Services\DeliveryService;
use App\Services\WarehouseWorkflowService;

ajax_require_permission($pdo, 'mobile.inventory');
$tenantId = TenantScope::id($pdo);

$action = (string)($_GET['action'] ?? $_POST['action'] ?? '');

try {
    if ($action === 'lookup') {
        $q = trim((string)($_GET['q'] ?? ''));
        if ($q === '') {
            echo json_encode(['success' => true, 'products' => []]);
            exit;
        }
        $like = '%' . $q . '%';
        $st = $pdo->prepare("
            SELECT p.id, p.name, p.sku, p.barcode, p.selling_price, p.stock_qty, p.reorder_level, p.image_path,
                   COALESCE(u.short_name, 'pcs') AS unit_short
            FROM products p
            LEFT JOIN units u ON u.id = p.unit_id
            WHERE p.tenant_id = ? AND p.is_active = 1
              AND (p.barcode = ? OR p.sku = ? OR p.name LIKE ? OR p.sku LIKE ? OR p.barcode LIKE ?)
            ORDER BY (p.barcode = ? OR p.sku = ?) DESC, p.name ASC
            LIMIT 20
        ");
        $st->execute([$tenantId, $q, $q, $like, $like, $like, $q, $q]);
        $products = $st->fetchAll();

        foreach ($products as &$p) {
            $ws = $pdo->prepare("
                SELECT w.id AS warehouse_id, w.name AS warehouse_name, ws.stock_qty,
                       wl.aisle, wl.rack, wl.bin_code
                FROM warehouse_stock ws
                JOIN warehouses w ON w.id = ws.warehouse_id
                LEFT JOIN warehouse_locations wl ON wl.id = ws.location_id
                WHERE ws.product_id = ? AND w.tenant_id = ?
                ORDER BY w.is_default DESC, w.name ASC
            ");
            $ws->execute([(int)$p['id'], $tenantId]);
            $p['warehouses'] = $ws->fetchAll();
        }
        unset($p);

        echo json_encode(['success' => true, 'products' => $products]);
        exit;
    }

    if ($action === 'sync_count') {
        $input = json_decode(file_get_contents('php://input') ?: '{}', true) ?: $_POST;
        $whId = (int)($input['warehouse_id'] ?? 0);
        $pid  = (int)($input['product_id'] ?? 0);
        $countedQty = (float)($input['counted_qty'] ?? -1);
        $expectedSystemQty = isset($input['expected_system_qty']) ? (float)$input['expected_system_qty'] : null;
        $force = !empty($input['force']);
        $notes = trim((string)($input['notes'] ?? 'Mobile PWA count'));

        if ($whId <= 0 || $pid <= 0 || $countedQty < 0) {
            throw new RuntimeException('Valid warehouse, product, and non-negative counted quantity are required.');
        }

        // Conflict detection: never silently overwrite if stock changed since offline scan
        $sysSt = $pdo->prepare("SELECT COALESCE(stock_qty, 0) FROM warehouse_stock WHERE warehouse_id = ? AND product_id = ?");
        $sysSt->execute([$whId, $pid]);
        $liveSys = (float)$sysSt->fetchColumn();

        if ($expectedSystemQty !== null && !$force && abs($liveSys - $expectedSystemQty) > 0.0001) {
            http_response_code(409);
            echo json_encode([
                'success'     => false,
                'conflict'    => true,
                'live_system' => $liveSys,
                'expected'    => $expectedSystemQty,
                'message'     => "Conflict detected: server stock changed from {$expectedSystemQty} to {$liveSys} while offline. Review and confirm before applying.",
            ]);
            exit;
        }

        $cntId = WarehouseWorkflowService::createAndReconcileCount($pdo, $whId, [$pid => $countedQty], $notes, Auth::id(), $tenantId);
        echo json_encode(['success' => true, 'count_id' => $cntId, 'new_stock' => $countedQty]);
        exit;
    }

    if ($action === 'request_transfer') {
        $input = json_decode(file_get_contents('php://input') ?: '{}', true) ?: $_POST;
        $trId = WarehouseWorkflowService::requestTransfer(
            $pdo,
            (int)($input['from_warehouse_id'] ?? 0),
            (int)($input['to_warehouse_id'] ?? 0),
            [['product_id' => (int)($input['product_id'] ?? 0), 'qty' => (float)($input['qty'] ?? 0)]],
            trim((string)($input['notes'] ?? 'Mobile transfer request')),
            Auth::id(),
            $tenantId
        );
        echo json_encode(['success' => true, 'transfer_id' => $trId]);
        exit;
    }

    if ($action === 'delivery_status') {
        $input = json_decode(file_get_contents('php://input') ?: '{}', true) ?: $_POST;
        DeliveryService::updateStatus(
            $pdo,
            (int)($input['delivery_id'] ?? 0),
            (string)($input['status'] ?? ''),
            trim((string)($input['received_by_name'] ?? '')) ?: null,
            trim((string)($input['proof_of_delivery'] ?? '')) ?: null,
            $tenantId
        );
        echo json_encode(['success' => true]);
        exit;
    }

    http_response_code(400);
    echo json_encode(['success' => false, 'message' => 'Unknown mobile inventory action.']);
} catch (Throwable $e) {
    http_response_code(400);
    echo json_encode(['success' => false, 'message' => $e->getMessage()]);
}
