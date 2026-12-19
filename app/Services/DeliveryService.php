<?php
namespace App\Services;

use App\Core\TenantScope;
use PDO;
use RuntimeException;

class DeliveryService
{
    public const STATUSES = [
        'pending',
        'scheduled',
        'picking',
        'packed',
        'dispatched',
        'in_transit',
        'delivered',
        'partially_delivered',
        'failed',
        'cancelled',
    ];

    public static function generateNumber(PDO $pdo): string
    {
        $next = (int)$pdo->query("SELECT COALESCE(MAX(id), 0) + 1 FROM deliveries")->fetchColumn();
        return 'DLV-' . date('Ymd') . '-' . str_pad((string)$next, 4, '0', STR_PAD_LEFT);
    }

    public static function create(PDO $pdo, array $data, ?int $userId = null, ?int $tenantId = null): int
    {
        $tid = $tenantId ?? TenantScope::id($pdo);
        $name = trim((string)($data['customer_name'] ?? ''));
        $addr = trim((string)($data['delivery_address'] ?? ''));
        if ($name === '' || $addr === '') {
            throw new RuntimeException('Recipient name and delivery address are required.');
        }

        $driverId = !empty($data['driver_id']) ? (int)$data['driver_id'] : null;
        $driverName = trim((string)($data['driver_name'] ?? ''));
        if ($driverId && $driverName === '') {
            $d = TenantScope::find($pdo, 'delivery_drivers', $driverId, $tid);
            if ($d) $driverName = $d['name'];
        }

        $vehicleId = !empty($data['vehicle_id']) ? (int)$data['vehicle_id'] : null;
        $vehicleNo = trim((string)($data['vehicle_no'] ?? ''));
        if ($vehicleId && $vehicleNo === '') {
            $v = TenantScope::find($pdo, 'delivery_vehicles', $vehicleId, $tid);
            if ($v) $vehicleNo = $v['vehicle_no'];
        }

        $initStatus = in_array($data['status'] ?? 'pending', self::STATUSES, true) ? (string)$data['status'] : 'pending';
        $num = self::generateNumber($pdo);
        $stmt = $pdo->prepare("
            INSERT INTO deliveries
                (tenant_id, delivery_number, sale_id, customer_id, customer_name, customer_phone, delivery_address,
                 driver_id, driver_name, vehicle_id, vehicle_no, scheduled_date, delivery_fee, status, notes, user_id)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
        ");
        $stmt->execute([
            $tid,
            $num,
            !empty($data['sale_id']) ? (int)$data['sale_id'] : null,
            !empty($data['customer_id']) ? (int)$data['customer_id'] : null,
            $name,
            trim((string)($data['customer_phone'] ?? '')) ?: null,
            $addr,
            $driverId,
            $driverName ?: null,
            $vehicleId,
            $vehicleNo ?: null,
            ($data['scheduled_date'] ?? '') ?: date('Y-m-d'),
            max(0.0, (float)($data['delivery_fee'] ?? 0)),
            $initStatus,
            trim((string)($data['notes'] ?? '')) ?: null,
            $userId,
        ]);

        return (int)$pdo->lastInsertId();
    }

    public static function updateStatus(
        PDO $pdo,
        int $id,
        string $status,
        ?string $receivedByName = null,
        ?string $proofOfDelivery = null,
        ?int $tenantId = null
    ): void {
        if (!in_array($status, self::STATUSES, true)) {
            throw new RuntimeException('Invalid delivery status: ' . $status);
        }
        $tid = $tenantId ?? TenantScope::id($pdo);
        $row = TenantScope::assertOwns($pdo, 'deliveries', $id, $tid);

        if (in_array($status, ['delivered', 'partially_delivered'], true)) {
            $pdo->prepare("
                UPDATE deliveries
                SET status = ?,
                    delivered_at = NOW(),
                    received_by_name = COALESCE(NULLIF(?, ''), received_by_name),
                    proof_of_delivery = COALESCE(NULLIF(?, ''), proof_of_delivery)
                WHERE id = ? AND tenant_id = ?
            ")->execute([$status, trim((string)$receivedByName), trim((string)$proofOfDelivery), $id, $tid]);
        } else {
            $pdo->prepare("UPDATE deliveries SET status = ? WHERE id = ? AND tenant_id = ?")
                ->execute([$status, $id, $tid]);
        }

        NotificationService::emit(
            $pdo,
            'delivery_status',
            "Delivery {$row['delivery_number']} -> " . ucfirst(str_replace('_', ' ', $status)),
            "Recipient: {$row['customer_name']}",
            '/modules/deliveries/index.php',
            $tid
        );
    }
}
