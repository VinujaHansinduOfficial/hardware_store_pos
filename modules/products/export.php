<?php
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../config/database.php';

use App\Core\Auth;
use App\Core\TenantScope;

Auth::requirePermission($pdo, 'products.manage');
$tenantId = TenantScope::id($pdo);

$stmt = $pdo->prepare("
    SELECT p.id, p.name, p.sku, p.barcode,
           COALESCE(c.name, '') AS category,
           COALESCE(sc.name, '') AS subcategory,
           COALESCE(b.name, '') AS brand,
           COALESCE(s.name, '') AS supplier,
           COALESCE(u.short_name, 'pcs') AS base_unit,
           p.cost_price, p.selling_price, p.wholesale_price, p.contractor_price, p.min_selling_price,
           p.stock_qty, p.reorder_level, p.max_stock_level, p.dimensions, p.specifications, p.is_active
    FROM products p
    LEFT JOIN categories c     ON c.id = p.category_id
    LEFT JOIN subcategories sc ON sc.id = p.subcategory_id
    LEFT JOIN brands b         ON b.id = p.brand_id
    LEFT JOIN suppliers s      ON s.id = p.supplier_id
    LEFT JOIN units u          ON u.id = p.unit_id
    WHERE p.tenant_id = ?
    ORDER BY p.name ASC
");
$stmt->execute([$tenantId]);
$rows = $stmt->fetchAll();

// UTF-8 BOM makes Excel open CSV with clean encoding
header('Content-Type: text/csv; charset=utf-8');
header('Content-Disposition: attachment; filename="products_catalog_' . date('Y-m-d') . '.csv"');
$out = fopen('php://output', 'w');
fwrite($out, "\xEF\xBB\xBF");
fputcsv($out, [
    'ID', 'Product Name', 'SKU', 'Barcode', 'Category', 'Subcategory', 'Brand', 'Supplier',
    'Base Unit', 'Cost Price', 'Retail Price', 'Wholesale Price', 'Contractor Price', 'Min Selling Price',
    'Stock Qty', 'Reorder Level', 'Max Stock Level', 'Dimensions', 'Specifications', 'Status'
]);
foreach ($rows as $r) {
    fputcsv($out, [
        $r['id'], $r['name'], $r['sku'], $r['barcode'], $r['category'], $r['subcategory'], $r['brand'], $r['supplier'],
        $r['base_unit'], $r['cost_price'], $r['selling_price'], $r['wholesale_price'], $r['contractor_price'], $r['min_selling_price'],
        $r['stock_qty'], $r['reorder_level'], $r['max_stock_level'], $r['dimensions'], $r['specifications'],
        ((int)$r['is_active'] === 1 ? 'Active' : 'Inactive'),
    ]);
}
fclose($out);
exit;
