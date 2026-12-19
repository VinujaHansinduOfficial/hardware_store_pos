<?php
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../config/database.php';

use App\Core\Auth;
use App\Services\InventoryService;
use App\Services\UnitService;
use App\Services\WarehouseService;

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
    $stmt = $pdo->prepare("INSERT INTO held_bills (bill_data, created_at) VALUES (?, NOW())");
    $ok   = $stmt->execute([json_encode($data)]);
    echo json_encode(['success' => $ok, 'id' => (int)$pdo->lastInsertId()]);
    exit;
}

// ── Save sale (form POST) ──────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $customer_id     = (int)($_POST['customer_id'] ?? 0);
    $payment_method  = trim($_POST['payment_method'] ?? 'Cash');
    $price_tier      = in_array($_POST['price_tier'] ?? 'retail', ['retail', 'wholesale', 'contractor'], true) ? $_POST['price_tier'] : 'retail';
    $bill_discount   = max(0.0, (float)($_POST['bill_discount'] ?? 0));
    $is_outstanding  = (int)($_POST['is_outstanding'] ?? 0);
    $amount_tendered = ($_POST['amount_tendered'] ?? '') !== '' ? (float)$_POST['amount_tendered'] : null;
    $held_bill_id    = (int)($_POST['held_bill_id'] ?? 0);
    $quotation_id    = (int)($_POST['quotation_id'] ?? 0);
    $project_id      = (int)($_POST['project_id'] ?? 0);
    $branch_id       = Auth::activeBranchId($pdo) ?: WarehouseService::getDefaultBranchId($pdo);
    $warehouse_id    = (int)($_POST['warehouse_id'] ?? 0) ?: WarehouseService::getDefaultWarehouseId($pdo, $branch_id);
    $items           = json_decode($_POST['items_json'] ?? '[]', true);

    if (empty($items) || !is_array($items)) {
        header('Location: ../modules/sales/pos.php?error=no_items');
        exit;
    }

    $total_amount = 0.0;
    foreach ($items as $item) {
        $total_amount += max(0.0, (float)($item['line_total'] ?? 0));
    }
    $net_amount = max(0.0, $total_amount - $bill_discount);
    $change_due = ($amount_tendered !== null && !$is_outstanding)
        ? max(0.0, round($amount_tendered - $net_amount, 2))
        : 0.0;

    // Credit limit guard when selling on credit/outstanding
    if ($is_outstanding && $customer_id > 0) {
        $cStmt = $pdo->prepare("SELECT name, outstanding_balance, credit_limit FROM customers WHERE id = ?");
        $cStmt->execute([$customer_id]);
        $custRow = $cStmt->fetch();
        if ($custRow && (float)$custRow['credit_limit'] > 0) {
            $projected = (float)$custRow['outstanding_balance'] + $net_amount;
            if ($projected > (float)$custRow['credit_limit'] + 0.01) {
                $msg = "Credit limit exceeded for {$custRow['name']}. Limit: " . number_format((float)$custRow['credit_limit'], 2) . ", Projected Balance: " . number_format($projected, 2);
                header('Location: ../modules/sales/pos.php?error=credit_limit&msg=' . urlencode($msg));
                exit;
            }
        }
    }

    $status = $is_outstanding ? 'outstanding' : 'completed';
    $userId = Auth::id();

    try {
        $pdo->beginTransaction();

        $stmt = $pdo->prepare("
            INSERT INTO sales
                (customer_id, user_id, branch_id, warehouse_id, quotation_id, project_id,
                 payment_method, price_tier, bill_discount, total_amount, net_amount, amount_tendered, change_due, sale_date, status)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW(), ?)
        ");
        $stmt->execute([
            $customer_id ?: null,
            $userId,
            $branch_id ?: null,
            $warehouse_id ?: null,
            $quotation_id ?: null,
            $project_id ?: null,
            $payment_method,
            $price_tier,
            $bill_discount,
            $total_amount,
            $net_amount,
            $amount_tendered,
            $change_due,
            $status,
        ]);
        $sale_id = (int)$pdo->lastInsertId();

        $itemStmt = $pdo->prepare("
            INSERT INTO sale_items
                (sale_id, product_id, variant_id, variant_name, unit_id, unit_label, qty, base_qty, unit_price, item_discount, line_total)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
        ");

        foreach ($items as $item) {
            $pid         = (int)$item['product_id'];
            $variantId   = !empty($item['variant_id']) ? (int)$item['variant_id'] : null;
            $variantName = !empty($item['variant_name']) ? trim((string)$item['variant_name']) : null;
            $unitId      = !empty($item['unit_id']) ? (int)$item['unit_id'] : null;
            $qty         = max(0.0001, (float)$item['qty']);
            $price       = (float)$item['unit_price'];
            $disc        = max(0.0, (float)($item['item_discount'] ?? 0));
            $line        = max(0.0, (float)$item['line_total']);

            $conv      = UnitService::resolveConversion($pdo, $pid, $unitId);
            $factor    = max(0.0001, (float)$conv['conversion_factor']);
            $baseQty   = round($qty * $factor, 4);
            $unitLabel = $conv['short_name'] ?? 'pcs';

            $itemStmt->execute([
                $sale_id,
                $pid,
                $variantId,
                $variantName,
                $conv['unit_id'] ?: null,
                $unitLabel,
                $qty,
                $baseQty,
                $price,
                $disc,
                $line,
            ]);

            InventoryService::recordMovement(
                $pdo,
                $pid,
                'stock_out',
                $baseQty,
                'sale',
                $sale_id,
                "POS Sale #" . str_pad((string)$sale_id, 5, '0', STR_PAD_LEFT) . ($variantName ? " [{$variantName}]" : '') . " ({$qty} {$unitLabel})",
                $userId,
                $warehouse_id ?: null,
                $variantId
            );
        }

        if ($is_outstanding && $customer_id > 0) {
            $pdo->prepare("UPDATE customers SET outstanding_balance = outstanding_balance + ? WHERE id = ?")
                ->execute([$net_amount, $customer_id]);
        }

        if ($held_bill_id > 0) {
            $pdo->prepare("DELETE FROM held_bills WHERE id = ?")->execute([$held_bill_id]);
        }

        if ($quotation_id > 0) {
            $pdo->prepare("UPDATE quotations SET status = 'converted', converted_sale_id = ? WHERE id = ?")
                ->execute([$sale_id, $quotation_id]);
        }

        $pdo->commit();
        header('Location: ../modules/sales/receipt.php?sale_id=' . $sale_id);
        exit;
    } catch (Throwable $e) {
        $pdo->rollBack();
        header('Location: ../modules/sales/pos.php?error=db&msg=' . urlencode($e->getMessage()));
        exit;
    }
}

header('Content-Type: application/json');
echo json_encode(['success' => false, 'message' => 'Invalid request']);
