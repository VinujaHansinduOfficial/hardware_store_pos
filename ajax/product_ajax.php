<?php
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../config/database.php';

use App\Core\Auth;
use App\Services\UnitService;

header('Content-Type: application/json');

if (!Auth::check()) {
    http_response_code(401);
    echo json_encode(['success' => false, 'message' => 'Unauthorized']);
    exit;
}

$action = $_GET['action'] ?? '';

if ($action === 'lookup') {
    $code = trim($_GET['code'] ?? '');
    if ($code === '') {
        echo json_encode(['success' => false, 'message' => 'Empty code']);
        exit;
    }

    // 0. Check product_variants barcode/SKU first
    $vStmt = $pdo->prepare("
        SELECT v.id AS variant_id, v.product_id, v.variant_name, v.selling_price, v.wholesale_price, v.stock_qty, p.name
        FROM product_variants v
        JOIN products p ON p.id = v.product_id
        WHERE v.is_active = 1 AND p.is_active = 1 AND (v.barcode = ? OR v.sku = ?)
        LIMIT 1
    ");
    $vStmt->execute([$code, $code]);
    $vMatch = $vStmt->fetch();
    if ($vMatch) {
        $pid = (int)$vMatch['product_id'];
        echo json_encode([
            'success'         => true,
            'product_id'      => $pid,
            'variant_id'      => (int)$vMatch['variant_id'],
            'variant_name'    => $vMatch['variant_name'],
            'matched_unit_id' => 0,
            'name'            => $vMatch['name'] . ' — ' . $vMatch['variant_name'],
            'stock_qty'       => (float)$vMatch['stock_qty'],
            'units'           => UnitService::getProductUnits($pdo, $pid),
        ]);
        exit;
    }

    // 1. Check exact product_units barcode first (e.g. Box barcode)
    $puStmt = $pdo->prepare("
        SELECT pu.product_id, pu.unit_id, p.name, p.sku, p.barcode, p.selling_price, p.stock_qty
        FROM product_units pu
        JOIN products p ON p.id = pu.product_id
        WHERE pu.barcode = ? AND p.is_active = 1
        LIMIT 1
    ");
    $puStmt->execute([$code]);
    $puMatch = $puStmt->fetch();

    if ($puMatch) {
        $pid = (int)$puMatch['product_id'];
        echo json_encode([
            'success'         => true,
            'product_id'      => $pid,
            'matched_unit_id' => (int)$puMatch['unit_id'],
            'name'            => $puMatch['name'],
            'stock_qty'       => (float)$puMatch['stock_qty'],
            'units'           => UnitService::getProductUnits($pdo, $pid),
        ]);
        exit;
    }

    // 2. Check product barcode or SKU
    $pStmt = $pdo->prepare("
        SELECT id, name, sku, barcode, unit_id, selling_price, stock_qty
        FROM products
        WHERE is_active = 1 AND (barcode = ? OR sku = ?)
        LIMIT 1
    ");
    $pStmt->execute([$code, $code]);
    $prod = $pStmt->fetch();

    if ($prod) {
        $pid = (int)$prod['id'];
        echo json_encode([
            'success'         => true,
            'product_id'      => $pid,
            'matched_unit_id' => (int)($prod['unit_id'] ?? 0),
            'name'            => $prod['name'],
            'stock_qty'       => (float)$prod['stock_qty'],
            'units'           => UnitService::getProductUnits($pdo, $pid),
        ]);
        exit;
    }

    echo json_encode(['success' => false, 'message' => "No active product matched barcode/SKU '{$code}'."]);
    exit;
}

if ($action === 'list') {
    $rows = $pdo->query("
        SELECT p.id, p.name, p.sku, p.barcode, p.cost_price, p.selling_price, p.stock_qty,
               COALESCE(u.short_name, 'pcs') AS unit_short
        FROM products p
        LEFT JOIN units u ON u.id = p.unit_id
        WHERE p.is_active = 1
        ORDER BY p.name ASC
    ")->fetchAll();
    echo json_encode(['success' => true, 'data' => $rows]);
    exit;
}

echo json_encode(['success' => false, 'message' => 'Unknown action']);
