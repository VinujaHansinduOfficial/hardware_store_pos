<?php
/**
 * Scheduled Background Job Worker (CLI / Cron).
 * Usage: php scripts/process_jobs.php [--forecasts]
 *
 * 1. Processes queued notification_outbox jobs across all active tenants.
 * 2. Syncs daily operational alerts (low stock, overdue credit).
 * 3. With --forecasts: refreshes 14-day demand forecasts for top active SKUs.
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../config/database.php';

use App\Services\DemandForecastService;
use App\Services\NotificationDispatcherService;
use App\Services\NotificationService;
use App\Services\WebhookService;

$runForecasts = in_array('--forecasts', $argv ?? [], true);

$tenants = $pdo->query("SELECT id, slug FROM tenants WHERE status IN ('active','trial') ORDER BY id ASC")->fetchAll();
foreach ($tenants as $t) {
    $tid = (int)$t['id'];
    $out = NotificationDispatcherService::processOutbox($pdo, $tid, 50);
    $wh  = WebhookService::processDeliveries($pdo, $tid, 25);
    $alerts = NotificationService::syncOperationalAlerts($pdo, $tid);
    echo "[JOBS] Tenant #{$tid} ({$t['slug']}): outbox sent={$out['sent']} skipped={$out['skipped']} failed={$out['failed']} | webhooks ok={$wh['delivered']} fail={$wh['failed']} | new_alerts={$alerts}\n";

    if ($runForecasts) {
        $pSt = $pdo->prepare("SELECT id FROM products WHERE tenant_id = ? AND is_active = 1 ORDER BY id ASC LIMIT 50");
        $pSt->execute([$tid]);
        $cnt = 0;
        foreach ($pSt->fetchAll(PDO::FETCH_COLUMN) as $pid) {
            DemandForecastService::forecastProduct($pdo, $tid, (int)$pid, 14, null, true);
            $cnt++;
        }
        echo "[JOBS] Tenant #{$tid}: refreshed {$cnt} demand forecasts.\n";
    }
}
