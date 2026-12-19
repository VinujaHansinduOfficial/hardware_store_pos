<?php
date_default_timezone_set('Asia/Colombo');

// Load .env if present (shared across config.php and database.php)
$envFile = __DIR__ . '/../.env';
if (is_file($envFile) && is_readable($envFile)) {
    foreach (file($envFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
        $line = trim($line);
        if ($line === '' || str_starts_with($line, '#') || !str_contains($line, '=')) continue;
        [$k, $v] = explode('=', $line, 2);
        $k = trim($k);
        $v = trim($v, " \t\n\r\0\x0B\"'");
        if ($k !== '' && getenv($k) === false) {
            putenv("{$k}={$v}");
            $_ENV[$k] = $v;
        }
    }
}

if (!defined('APP_NAME')) define('APP_NAME', getenv('APP_NAME') ?: 'Hardware Store POS');
if (!defined('CURRENCY')) define('CURRENCY', getenv('APP_CURRENCY') ?: 'LKR');
if (!defined('ALLOW_NEGATIVE_STOCK')) define('ALLOW_NEGATIVE_STOCK', filter_var(getenv('ALLOW_NEGATIVE_STOCK') ?: 'false', FILTER_VALIDATE_BOOLEAN));
if (!defined('DEFAULT_TAX_RATE')) define('DEFAULT_TAX_RATE', (float)(getenv('DEFAULT_TAX_RATE') ?: 0.0));

// Dynamic BASE_URL: honors BASE_URL or APP_URL path from .env; defaults to /hardware-store-pos on XAMPP
if (!defined('BASE_URL')) {
    $envBase = getenv('BASE_URL');
    if ($envBase !== false) {
        define('BASE_URL', rtrim($envBase, '/'));
    } elseif (($appUrl = getenv('APP_URL')) !== false && $appUrl !== '') {
        $path = (string)(parse_url($appUrl, PHP_URL_PATH) ?? '');
        define('BASE_URL', rtrim($path, '/'));
    } else {
        define('BASE_URL', '/hardware-store-pos');
    }
}

require_once __DIR__ . '/../app/bootstrap.php';
?>
