<?php
namespace App\Services;

use PDO;
use RuntimeException;

class DeliveryService
{
    public static function generateNumber(PDO $pdo): string
    {
        $next = (int)$pdo->query("SELECT COALESCE(MAX(id), 0) + 1 FROM deliveries")->fetchColumn();
        return 'DLV-' . date('Ymd') . '-' . str_pad((string)$next, 4, '0', STR_PAD_LEFT);
    }

    public static function create(PDO $pdo, array $data, ?int $userId = null): int
    {
        $name = trim($data['customer_name'] ?? '');
        $addr = trim($data['delivery_address'] ?? '');
        if ($name === '' || $addr === '') {
            throw new RuntimeException('Recipient name and delivery address are required.');
        }

        $num = self::generateNumber($pdo);
        $stmt = $pdo->prepare("
            INSERT INTO deliveries
                (delivery_number, sale_id, customer_id, customer_name, customer_phone, delivery_address,
                 driver_name, vehicle_no, scheduled_date, delivery_fee, status, notes, user_id)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'pending', ?, ?)
        ");
        $stmt->execute([
            $num,
            !empty($data['sale_id']) ? (int)$data['sale_id'] : null,
            !empty($data['customer_id']) ? (int)$data['customer_id'] : null,
            $name,
            trim($data['customer_phone'] ?? '') ?: null,
            $addr,
            trim($data['driver_name'] ?? '') ?: null,
            trim($data['vehicle_no'] ?? '') ?: null,
            $data['scheduled_date'] ?: date('Y-m-d'),
            max(0.0, (float)($data['delivery_fee'] ?? 0)),
            trim($data['notes'] ?? '') ?: null,
            $userId,
        ]);

        return (int)$pdo->lastInsertId();
    }

    public static function updateStatus(PDO $pdo, int $id, string $status): void
    {
        if (!in_array($status, ['pending', 'dispatched', 'in_transit', 'delivered', 'cancelled'], true)) {
            throw new RuntimeException('Invalid delivery status.');
        }
        if ($status === 'delivered') {
            $pdo->prepare("UPDATE deliveries SET status = 'delivered', delivered_at = NOW() WHERE id = ?")->execute([$id]);
        } else {
            $pdo->prepare("UPDATE deliveries SET status = ? WHERE id = ?")->execute([$status, $id]);
        }
    }
}
