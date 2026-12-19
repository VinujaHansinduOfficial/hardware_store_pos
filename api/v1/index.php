<?php
/**
 * Hardware Store POS — REST API v1
 *
 * Authentication: Authorization: Bearer <token>
 * Rate Limiting:  60 requests/minute per token (HTTP 429 on breach)
 * Isolation:      All queries strictly scoped to token's tenant_id.
 * Security:       Never exposes cost_price, profit margins, password hashes, or manager PINs.
 */

require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../config/database.php';

use App\Services\ApiTokenService;

header('Content-Type: application/json; charset=utf-8');
header('X-API-Version: 1.0');

$respond = static function (int $status, array $payload): void {
    http_response_code($status);
    echo json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    exit;
};

if (strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
    $respond(405, ['error' => 'Method not allowed. API v1 currently supports read-only GET endpoints.']);
}

// Extract Bearer token
$authHeader = (string)($_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '');
if ($authHeader === '' && function_exists('getallheaders')) {
    foreach (getallheaders() as $k => $v) {
        if (strtolower((string)$k) === 'authorization') {
            $authHeader = (string)$v;
            break;
        }
    }
}

if (stripos($authHeader, 'Bearer ') !== 0) {
    $respond(401, ['error' => 'Missing or malformed Authorization: Bearer <token> header.']);
}
$plainToken = trim(substr($authHeader, 7));

// Resolve requested resource (supports ?resource=products OR /api/v1/index.php/products)
$resource = strtolower(trim((string)($_GET['resource'] ?? '')));
if ($resource === '' && !empty($_SERVER['PATH_INFO'])) {
    $resource = strtolower(trim((string)$_SERVER['PATH_INFO'], '/'));
    $resource = explode('/', $resource)[0] ?? '';
}

$scopeMap = [
    'products'   => 'products:read',
    'inventory'  => 'inventory:read',
    'customers'  => 'customers:read',
    'sales'      => 'sales:read',
    'quotations' => 'quotations:read',
    'deliveries' => 'deliveries:read',
    'purchases'  => 'purchases:read',
];

if (!isset($scopeMap[$resource])) {
    $respond(404, [
        'error'     => 'Unknown API resource.',
        'resources' => array_keys($scopeMap),
    ]);
}

$tokenRow = ApiTokenService::authenticate($pdo, $plainToken, $scopeMap[$resource]);
if (!$tokenRow) {
    $respond(403, ['error' => 'Invalid token, revoked token, or missing required scope (' . $scopeMap[$resource] . ').']);
}

$rl = ApiTokenService::checkRateLimit($pdo, (string)$tokenRow['token_hash']);
header('X-RateLimit-Limit: ' . $rl['limit']);
header('X-RateLimit-Remaining: ' . $rl['remaining']);
if (!$rl['allowed']) {
    $respond(429, ['error' => 'Rate limit exceeded. Maximum ' . $rl['limit'] . ' requests per minute.']);
}

$tenantId = (int)$tokenRow['tenant_id'];
$limit  = max(1, min(100, (int)($_GET['limit'] ?? 50)));
$offset = max(0, (int)($_GET['offset'] ?? 0));
$id     = isset($_GET['id']) ? (int)$_GET['id'] : 0;

try {
    switch ($resource) {
        case 'products':
            $sql = "
                SELECT p.id, p.name, p.sku, p.barcode, p.selling_price, p.wholesale_price,
                       p.contractor_price, p.stock_qty, p.reorder_level, p.dimensions,
                       p.specifications, p.is_active,
                       c.name AS category_name, b.name AS brand_name, u.short_name AS unit_short
                FROM products p
                LEFT JOIN categories c ON c.id = p.category_id
                LEFT JOIN brands b ON b.id = p.brand_id
                LEFT JOIN units u ON u.id = p.unit_id
                WHERE p.tenant_id = ?
            ";
            $params = [$tenantId];
            if ($id > 0) {
                $sql .= " AND p.id = ?";
                $params[] = $id;
            }
            $sql .= " ORDER BY p.id DESC LIMIT {$limit} OFFSET {$offset}";
            $st = $pdo->prepare($sql);
            $st->execute($params);
            $respond(200, ['resource' => 'products', 'count' => $st->rowCount(), 'data' => $st->fetchAll()]);

        case 'inventory':
            $sql = "
                SELECT ws.warehouse_id, w.code AS warehouse_code, w.name AS warehouse_name,
                       ws.product_id, p.sku, p.name AS product_name, ws.stock_qty,
                       wl.aisle, wl.rack, wl.bin_code
                FROM warehouse_stock ws
                JOIN warehouses w ON w.id = ws.warehouse_id
                JOIN products p ON p.id = ws.product_id
                LEFT JOIN warehouse_locations wl ON wl.id = ws.location_id
                WHERE w.tenant_id = ? AND p.tenant_id = ?
            ";
            $params = [$tenantId, $tenantId];
            if (!empty($_GET['warehouse_id'])) {
                $sql .= " AND ws.warehouse_id = ?";
                $params[] = (int)$_GET['warehouse_id'];
            }
            if ($id > 0) {
                $sql .= " AND ws.product_id = ?";
                $params[] = $id;
            }
            $sql .= " ORDER BY ws.warehouse_id ASC, p.name ASC LIMIT {$limit} OFFSET {$offset}";
            $st = $pdo->prepare($sql);
            $st->execute($params);
            $respond(200, ['resource' => 'inventory', 'count' => $st->rowCount(), 'data' => $st->fetchAll()]);

        case 'customers':
            $sql = "
                SELECT id, name, company_name, phone, email, address, customer_type,
                       credit_limit, outstanding_balance, credit_days, is_active, created_at
                FROM customers
                WHERE tenant_id = ?
            ";
            $params = [$tenantId];
            if ($id > 0) {
                $sql .= " AND id = ?";
                $params[] = $id;
            }
            $sql .= " ORDER BY id DESC LIMIT {$limit} OFFSET {$offset}";
            $st = $pdo->prepare($sql);
            $st->execute($params);
            $respond(200, ['resource' => 'customers', 'count' => $st->rowCount(), 'data' => $st->fetchAll()]);

        case 'sales':
            $sql = "
                SELECT id, invoice_number, customer_id, branch_id, sale_date, total_amount, bill_discount,
                       tax_amount, net_amount, paid_amount, balance_due, payment_method, status
                FROM sales
                WHERE tenant_id = ?
            ";
            $params = [$tenantId];
            if ($id > 0) {
                $sql .= " AND id = ?";
                $params[] = $id;
            }
            $sql .= " ORDER BY sale_date DESC, id DESC LIMIT {$limit} OFFSET {$offset}";
            $st = $pdo->prepare($sql);
            $st->execute($params);
            $respond(200, ['resource' => 'sales', 'count' => $st->rowCount(), 'data' => $st->fetchAll()]);

        case 'quotations':
            $sql = "
                SELECT id, quote_number, customer_id, customer_name, quote_date, valid_until,
                       subtotal, discount, transport_charge, tax_amount, total_amount, status, converted_sale_id
                FROM quotations
                WHERE tenant_id = ?
            ";
            $params = [$tenantId];
            if ($id > 0) {
                $sql .= " AND id = ?";
                $params[] = $id;
            }
            $sql .= " ORDER BY id DESC LIMIT {$limit} OFFSET {$offset}";
            $st = $pdo->prepare($sql);
            $st->execute($params);
            $respond(200, ['resource' => 'quotations', 'count' => $st->rowCount(), 'data' => $st->fetchAll()]);

        case 'deliveries':
            $sql = "
                SELECT id, delivery_number, sale_id, customer_id, customer_name, customer_phone,
                       delivery_address, driver_name, vehicle_no, scheduled_date, delivery_fee,
                       status, received_by_name, delivered_at
                FROM deliveries
                WHERE tenant_id = ?
            ";
            $params = [$tenantId];
            if ($id > 0) {
                $sql .= " AND id = ?";
                $params[] = $id;
            }
            $sql .= " ORDER BY id DESC LIMIT {$limit} OFFSET {$offset}";
            $st = $pdo->prepare($sql);
            $st->execute($params);
            $respond(200, ['resource' => 'deliveries', 'count' => $st->rowCount(), 'data' => $st->fetchAll()]);

        case 'purchases':
            $sql = "
                SELECT p.id, p.po_number, p.supplier_id, s.name AS supplier_name,
                       p.purchase_date, p.total_amount, p.paid_amount, p.status, p.approval_status
                FROM purchases p
                JOIN suppliers s ON s.id = p.supplier_id
                WHERE p.tenant_id = ?
            ";
            $params = [$tenantId];
            if ($id > 0) {
                $sql .= " AND p.id = ?";
                $params[] = $id;
            }
            $sql .= " ORDER BY p.id DESC LIMIT {$limit} OFFSET {$offset}";
            $st = $pdo->prepare($sql);
            $st->execute($params);
            $respond(200, ['resource' => 'purchases', 'count' => $st->rowCount(), 'data' => $st->fetchAll()]);
    }
} catch (Throwable $e) {
    $respond(500, ['error' => 'Internal API error.']);
}
