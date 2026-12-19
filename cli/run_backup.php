<?php
/**
 * CLI Automated Encrypted Backup Script (Cron-ready).
 * Usage: php cli/run_backup.php
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../config/database.php';

use App\Services\BackupService;

try {
    $res = BackupService::createBackup($pdo, true, 'cron', 30);
    echo sprintf(
        "[%s] OK: %s (%d tables, %.1f KB, encrypted=%s, sha256=%s)\n",
        date('Y-m-d H:i:s'),
        $res['filename'],
        $res['tables'],
        $res['size'] / 1024,
        $res['encrypted'] ? 'yes' : 'no',
        substr($res['sha256'], 0, 16)
    );
    exit(0);
} catch (Throwable $e) {
    fwrite(STDERR, '[' . date('Y-m-d H:i:s') . '] BACKUP FAILED: ' . $e->getMessage() . "\n");
    exit(1);
}
