<?php
require_once __DIR__ . '/_auth.php';

use App\Core\Auth;
use App\Core\ErrorHandler;
use App\Services\SaleService;

$tenantId = require_ajax_auth($pdo, 'pos.access');

$raw   = file_get_contents('php://input');
$body  = json_decode($raw, true);
$batch = $body['sales'] ?? [];

if (!is_array($batch) || empty($batch)) {
    echo json_encode(['success' => false, 'message' => 'No offline sales supplied.']);
    exit;
}

$userId   = (int)Auth::id();
$branchId = Auth::activeBranchId($pdo);
$results  = [];

foreach ($batch as $tx) {
    $uuid = trim((string)($tx['client_tx_uuid'] ?? ''));
    if ($uuid === '') {
        continue;
    }

    try {
        $res = SaleService::createSale($pdo, $tx, $userId, $tenantId, $branchId);
        $results[] = [
            'client_tx_uuid' => $uuid,
            'status'         => $res['status'],
            'sale_id'        => (int)$res['sale_id'],
        ];
    } catch (RuntimeException $e) {
        $results[] = [
            'client_tx_uuid' => $uuid,
            'status'         => 'failed',
            'error'          => $e->getMessage(),
        ];
    } catch (Throwable $e) {
        ErrorHandler::log('SYNC_ERR', $e->getMessage());
        $results[] = [
            'client_tx_uuid' => $uuid,
            'status'         => 'failed',
            'error'          => 'Server error while syncing transaction.',
        ];
    }
}

echo json_encode(['success' => true, 'results' => $results]);
