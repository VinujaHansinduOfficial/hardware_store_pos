<?php
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../config/database.php';

use App\Core\Auth;
use App\Core\ErrorHandler;
use App\Core\TenantScope;
use App\Services\SaleService;

if (!Auth::check()) {
    if (isset($_GET['action'])) {
        header('Content-Type: application/json');
        http_response_code(401);
        echo json_encode(['success' => false, 'message' => 'Session expired. Please log in again.']);
        exit;
    }
    header('Location: ../modules/auth/login.php');
    exit;
}

if (!Auth::can($pdo, 'pos.access')) {
    if (isset($_GET['action'])) {
        header('Content-Type: application/json');
        http_response_code(403);
        echo json_encode(['success' => false, 'message' => 'Forbidden']);
        exit;
    }
    http_response_code(403);
    exit('Access denied.');
}

$tenantId = TenantScope::id($pdo);

// ── Hold bill (JSON POST) ──────────────────────────────
if (isset($_GET['action']) && $_GET['action'] === 'hold') {
    header('Content-Type: application/json');
    $raw  = file_get_contents('php://input');
    $data = json_decode($raw, true);
    if (!$data || empty($data['items'])) {
        echo json_encode(['success' => false, 'message' => 'Invalid or empty bill data']);
        exit;
    }
    $data['heldBy'] = Auth::user()['full_name'] ?? 'Staff';
    $stmt = $pdo->prepare("INSERT INTO held_bills (tenant_id, bill_data, created_at) VALUES (?, ?, NOW())");
    $ok   = $stmt->execute([$tenantId, json_encode($data)]);
    echo json_encode(['success' => $ok, 'id' => (int)$pdo->lastInsertId()]);
    exit;
}

// ── Save sale (form POST) ──────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $items = json_decode($_POST['items_json'] ?? '[]', true);
    if (empty($items) || !is_array($items)) {
        header('Location: ../modules/sales/pos.php?error=no_items');
        exit;
    }

    $payments = json_decode($_POST['payments_json'] ?? '[]', true);
    $payload = [
        'customer_id'     => (int)($_POST['customer_id'] ?? 0),
        'payment_method'  => trim((string)($_POST['payment_method'] ?? 'Cash')),
        'price_tier'      => (string)($_POST['price_tier'] ?? 'retail'),
        'bill_discount'   => (float)($_POST['bill_discount'] ?? 0),
        'is_outstanding'  => (int)($_POST['is_outstanding'] ?? 0),
        'amount_tendered' => $_POST['amount_tendered'] ?? null,
        'held_bill_id'        => (int)($_POST['held_bill_id'] ?? 0),
        'quotation_id'        => (int)($_POST['quotation_id'] ?? 0),
        'exchange_of_sale_id' => (int)($_POST['exchange_of_sale_id'] ?? 0),
        'project_id'      => (int)($_POST['project_id'] ?? 0),
        'warehouse_id'    => (int)($_POST['warehouse_id'] ?? 0),
        'manager_pin'     => trim((string)($_POST['manager_pin'] ?? '')),
        'payments'        => is_array($payments) ? $payments : [],
        'items'           => $items,
    ];

    try {
        $result = SaleService::createSale(
            $pdo,
            $payload,
            (int)Auth::id(),
            $tenantId,
            Auth::activeBranchId($pdo)
        );
        header('Location: ../modules/sales/receipt.php?sale_id=' . (int)$result['sale_id']);
        exit;
    } catch (RuntimeException $e) {
        header('Location: ../modules/sales/pos.php?error=validation&msg=' . urlencode($e->getMessage()));
        exit;
    } catch (Throwable $e) {
        ErrorHandler::log('SALE_SAVE_ERR', $e->getMessage());
        header('Location: ../modules/sales/pos.php?error=db&msg=' . urlencode('Unable to complete sale. Please try again.'));
        exit;
    }
}

header('Content-Type: application/json');
http_response_code(400);
echo json_encode(['success' => false, 'message' => 'Invalid request']);
