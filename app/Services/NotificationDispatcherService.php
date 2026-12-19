<?php
namespace App\Services;

use PDO;

/**
 * Multi-channel notification template renderer & background outbox queue.
 * Channels: in_app, email, sms, webhook (external credentials are stored in DB config_json
 * or environment variables — never hardcoded).
 */
class NotificationDispatcherService
{
    public static function renderTemplate(string $template, array $vars): string
    {
        $out = $template;
        foreach ($vars as $k => $v) {
            $out = str_replace('{{' . $k . '}}', (string)$v, $out);
        }
        return $out;
    }

    /**
     * Queues outbound notifications for all active templates matching $eventKey.
     */
    public static function enqueueEvent(
        PDO $pdo,
        int $tenantId,
        string $eventKey,
        string $recipient,
        array $vars = []
    ): int {
        $recipient = trim($recipient);
        if ($recipient === '') {
            return 0;
        }

        $tSt = $pdo->prepare("
            SELECT nt.*, COALESCE(nc.is_enabled, 0) AS channel_enabled
            FROM notification_templates nt
            LEFT JOIN notification_channels nc ON nc.tenant_id = nt.tenant_id AND nc.channel = nt.channel
            WHERE nt.tenant_id = ? AND nt.event_key = ? AND nt.is_active = 1
        ");
        $tSt->execute([$tenantId, $eventKey]);
        $templates = $tSt->fetchAll();

        $queued = 0;
        $ins = $pdo->prepare("
            INSERT INTO notification_outbox (tenant_id, channel, recipient, subject, body, status)
            VALUES (?, ?, ?, ?, ?, ?)
        ");
        foreach ($templates as $tpl) {
            $subj = self::renderTemplate((string)$tpl['subject'], $vars);
            $body = self::renderTemplate((string)$tpl['body_template'], $vars);
            $status = ((int)$tpl['channel_enabled'] === 1) ? 'queued' : 'skipped_disabled';
            $ins->execute([$tenantId, $tpl['channel'], $recipient, $subj, $body, $status]);
            $queued++;
        }
        return $queued;
    }

    /**
     * Processes queued outbox jobs (called by scripts/process_jobs.php or admin trigger).
     * External email/SMS/webhook channels only transmit if enabled AND configured.
     */
    public static function processOutbox(PDO $pdo, int $tenantId, int $batchLimit = 25): array
    {
        $st = $pdo->prepare("
            SELECT o.*, nc.is_enabled, nc.config_json
            FROM notification_outbox o
            LEFT JOIN notification_channels nc ON nc.tenant_id = o.tenant_id AND nc.channel = o.channel
            WHERE o.tenant_id = ? AND o.status = 'queued'
            ORDER BY o.id ASC
            LIMIT ?
        ");
        $st->bindValue(1, $tenantId, PDO::PARAM_INT);
        $st->bindValue(2, $batchLimit, PDO::PARAM_INT);
        $st->execute();
        $jobs = $st->fetchAll();

        $sent = 0;
        $skipped = 0;
        $failed = 0;

        foreach ($jobs as $job) {
            $id = (int)$job['id'];
            if ((int)$job['is_enabled'] !== 1) {
                $pdo->prepare("UPDATE notification_outbox SET status = 'skipped_disabled', processed_at = NOW() WHERE id = ?")->execute([$id]);
                $skipped++;
                continue;
            }

            try {
                if ($job['channel'] === 'in_app') {
                    NotificationService::emit($pdo, 'system', $job['subject'], $job['body'], null, $tenantId);
                    $pdo->prepare("UPDATE notification_outbox SET status = 'sent', attempts = attempts + 1, processed_at = NOW() WHERE id = ?")->execute([$id]);
                    $sent++;
                } elseif ($job['channel'] === 'email') {
                    $cfg = json_decode((string)($job['config_json'] ?? '{}'), true) ?: [];
                    $from = trim((string)($cfg['from_email'] ?? ''));
                    if ($from === '') {
                        throw new \RuntimeException('Email channel enabled but from_email is not configured.');
                    }
                    // Safe local transport or configured PHP mail()
                    $ok = @mail((string)$job['recipient'], (string)$job['subject'], (string)$job['body'], "From: {$from}\r\nContent-Type: text/plain; charset=UTF-8");
                    if (!$ok) {
                        throw new \RuntimeException('Mail transport unavailable on host.');
                    }
                    $pdo->prepare("UPDATE notification_outbox SET status = 'sent', attempts = attempts + 1, processed_at = NOW() WHERE id = ?")->execute([$id]);
                    $sent++;
                } else {
                    // SMS / Webhook requires configured HTTPS endpoint_url (no hardcoded credentials)
                    $cfg = json_decode((string)($job['config_json'] ?? '{}'), true) ?: [];
                    $url = trim((string)($cfg['endpoint_url'] ?? ''));
                    if ($url === '' || !str_starts_with($url, 'https://')) {
                        throw new \RuntimeException(strtoupper((string)$job['channel']) . ' requires a valid https:// endpoint_url.');
                    }
                    $ctx = stream_context_create([
                        'http' => [
                            'method'  => 'POST',
                            'header'  => "Content-Type: application/json\r\n",
                            'content' => json_encode([
                                'recipient' => $job['recipient'],
                                'subject'   => $job['subject'],
                                'body'      => $job['body'],
                            ]),
                            'timeout' => 5,
                        ],
                    ]);
                    $res = @file_get_contents($url, false, $ctx);
                    if ($res === false) {
                        throw new \RuntimeException('External provider request failed.');
                    }
                    $pdo->prepare("UPDATE notification_outbox SET status = 'sent', attempts = attempts + 1, processed_at = NOW() WHERE id = ?")->execute([$id]);
                    $sent++;
                }
            } catch (\Throwable $e) {
                $pdo->prepare("UPDATE notification_outbox SET status = 'failed', attempts = attempts + 1, last_error = ?, processed_at = NOW() WHERE id = ?")
                    ->execute([mb_substr($e->getMessage(), 0, 250), $id]);
                $failed++;
            }
        }

        return ['processed' => count($jobs), 'sent' => $sent, 'skipped' => $skipped, 'failed' => $failed];
    }
}
