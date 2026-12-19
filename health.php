<?php
/**
 * Production Liveness & Readiness Health Endpoint (/health.php).
 * Safe for Nginx, Docker, Kubernetes, or external uptime monitors.
 * Exposes ZERO credentials, DSNs, or stack traces.
 */
require_once __DIR__ . '/config/config.php';
require_once __DIR__ . '/config/database.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

$t0 = microtime(true);
$dbOk = false;
$dbMs = null;

try {
    $pdo->query('SELECT 1')->fetchColumn();
    $dbOk = true;
    $dbMs = round((microtime(true) - $t0) * 1000, 2);
} catch (Throwable $e) {
    $dbOk = false;
}

$storageDir = __DIR__ . '/storage';
$storageWritable = is_dir($storageDir) ? is_writable($storageDir) : is_writable(__DIR__);
$healthy = $dbOk && $storageWritable;

http_response_code($healthy ? 200 : 503);
echo json_encode([
    'status'           => $healthy ? 'ok' : 'degraded',
    'timestamp_utc'    => gmdate('c'),
    'database'         => $dbOk ? 'connected' : 'unreachable',
    'db_latency_ms'    => $dbMs,
    'storage_writable' => $storageWritable,
    'php_version'      => PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION,
], JSON_UNESCAPED_SLASHES);
