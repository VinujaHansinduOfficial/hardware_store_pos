<?php
namespace App\Services;

use App\Core\TenantScope;
use PDO;
use RuntimeException;

/**
 * Signed ERP Webhook Subscriptions & Outbound Delivery Queue.
 * Signs every payload with HMAC-SHA256 (`X-HWPOS-Signature`) so external ERPs
 * (Xero, QuickBooks, SAP, custom warehouses) can verify authenticity.
 */
class WebhookService
{
    public const SUPPORTED_EVENTS = [
        'sale.completed',
        'purchase.received',
        'online_order.created',
        'stock.low',
        'journal.posted',
    ];

    public static function subscribe(
        PDO $pdo,
        int $tenantId,
        string $name,
        string $targetUrl,
        array $events,
        ?int $userId = null
    ): array {
        $name = trim($name);
        $targetUrl = trim($targetUrl);
        if ($name === '' || !filter_var($targetUrl, FILTER_VALIDATE_URL) || !str_starts_with($targetUrl, 'https://')) {
            throw new RuntimeException('Webhook name and valid https:// target URL are required.');
        }

        $cleanEvents = array_values(array_intersect($events, self::SUPPORTED_EVENTS));
        if (empty($cleanEvents)) {
            $cleanEvents = self::SUPPORTED_EVENTS;
        }

        $secret = 'whsec_' . bin2hex(random_bytes(24));
        $pdo->prepare("
            INSERT INTO webhook_subscriptions (tenant_id, name, target_url, secret_key, events, is_active, created_by)
            VALUES (?, ?, ?, ?, ?, 1, ?)
        ")->execute([$tenantId, $name, $targetUrl, $secret, implode(',', $cleanEvents), $userId]);
        $id = (int)$pdo->lastInsertId();

        AuditService::log($pdo, 'webhook.subscribe', 'webhook_subscription', $id, [
            'name'   => $name,
            'url'    => $targetUrl,
            'events' => $cleanEvents,
        ], $userId, $tenantId);

        return ['id' => $id, 'name' => $name, 'secret_key' => $secret, 'events' => $cleanEvents];
    }

    public static function signPayload(string $payloadJson, string $secretKey): string
    {
        return hash_hmac('sha256', $payloadJson, $secretKey);
    }

    public static function verifySignature(string $payloadJson, string $secretKey, string $providedSignature): bool
    {
        $expected = self::signPayload($payloadJson, $secretKey);
        return hash_equals($expected, trim($providedSignature));
    }

    /**
     * Queues signed webhook deliveries for every active tenant subscription listening to $eventName.
     */
    public static function dispatchEvent(PDO $pdo, int $tenantId, string $eventName, array $data): int
    {
        try {
            $st = $pdo->prepare("SELECT * FROM webhook_subscriptions WHERE tenant_id = ? AND is_active = 1");
            $st->execute([$tenantId]);
            $subs = $st->fetchAll();
            if (empty($subs)) {
                return 0;
            }

            $envelope = json_encode([
                'event'      => $eventName,
                'tenant_id'  => $tenantId,
                'timestamp'  => gmdate('c'),
                'data'       => $data,
            ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

            $ins = $pdo->prepare("
                INSERT INTO webhook_deliveries (tenant_id, subscription_id, event_name, payload_json, signature, status)
                VALUES (?, ?, ?, ?, ?, 'queued')
            ");

            $queued = 0;
            foreach ($subs as $sub) {
                $evList = array_map('trim', explode(',', (string)$sub['events']));
                if (!in_array($eventName, $evList, true)) {
                    continue;
                }
                $sig = self::signPayload((string)$envelope, (string)$sub['secret_key']);
                $ins->execute([$tenantId, (int)$sub['id'], $eventName, $envelope, $sig]);
                $queued++;
            }
            return $queued;
        } catch (\Throwable $e) {
            return 0;
        }
    }

    /**
     * Transmits queued signed webhooks (called by scripts/process_jobs.php).
     */
    public static function processDeliveries(PDO $pdo, int $tenantId, int $limit = 25): array
    {
        $st = $pdo->prepare("
            SELECT d.*, s.target_url
            FROM webhook_deliveries d
            JOIN webhook_subscriptions s ON s.id = d.subscription_id
            WHERE d.tenant_id = ? AND d.status = 'queued' AND s.is_active = 1
            ORDER BY d.id ASC
            LIMIT ?
        ");
        $st->bindValue(1, $tenantId, PDO::PARAM_INT);
        $st->bindValue(2, $limit, PDO::PARAM_INT);
        $st->execute();
        $rows = $st->fetchAll();

        $delivered = 0;
        $failed = 0;
        foreach ($rows as $row) {
            $did = (int)$row['id'];
            $ctx = stream_context_create([
                'http' => [
                    'method'        => 'POST',
                    'header'        => "Content-Type: application/json\r\nX-HWPOS-Event: {$row['event_name']}\r\nX-HWPOS-Signature: {$row['signature']}\r\n",
                    'content'       => (string)$row['payload_json'],
                    'timeout'       => 5,
                    'ignore_errors' => true,
                ],
            ]);
            $res = @file_get_contents((string)$row['target_url'], false, $ctx);
            $code = 0;
            if (!empty($http_response_header[0]) && preg_match('/\s(\d{3})\s/', $http_response_header[0], $m)) {
                $code = (int)$m[1];
            }

            if ($res !== false && $code >= 200 && $code < 300) {
                $pdo->prepare("UPDATE webhook_deliveries SET status = 'delivered', http_status = ?, attempts = attempts + 1, delivered_at = NOW() WHERE id = ?")
                    ->execute([$code, $did]);
                $delivered++;
            } else {
                $err = $code > 0 ? "HTTP {$code}" : 'Connection failed';
                $pdo->prepare("UPDATE webhook_deliveries SET status = 'failed', http_status = ?, attempts = attempts + 1, last_error = ? WHERE id = ?")
                    ->execute([$code ?: null, $err, $did]);
                $failed++;
            }
        }

        return ['processed' => count($rows), 'delivered' => $delivered, 'failed' => $failed];
    }

    public static function toggle(PDO $pdo, int $subId, int $tenantId, ?int $userId = null): void
    {
        TenantScope::assertOwns($pdo, 'webhook_subscriptions', $subId, $tenantId);
        $pdo->prepare("UPDATE webhook_subscriptions SET is_active = IF(is_active = 1, 0, 1) WHERE id = ? AND tenant_id = ?")
            ->execute([$subId, $tenantId]);
        AuditService::log($pdo, 'webhook.toggle', 'webhook_subscription', $subId, [], $userId, $tenantId);
    }
}
