<?php
require_once __DIR__ . '/config.php';

$host     = getenv('DB_HOST') ?: 'localhost';
$port     = getenv('DB_PORT') ?: '3306';
$dbname   = getenv('DB_NAME') ?: 'hardware_store_pos';
$username = getenv('DB_USER') ?: 'root';
$password = getenv('DB_PASS') !== false ? getenv('DB_PASS') : '';

try {
    $pdo = new PDO(
        "mysql:host={$host};port={$port};dbname={$dbname};charset=utf8mb4",
        $username,
        $password,
        [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES   => false,
        ]
    );
} catch (PDOException $e) {
    \App\Core\ErrorHandler::log('DB_CONNECT', $e->getMessage(), ['host' => $host, 'db' => $dbname]);
    if (PHP_SAPI === 'cli') {
        fwrite(STDERR, "Database connection failed. Check storage/logs/app.log\n");
        exit(1);
    }
    http_response_code(503);
    die('Service temporarily unavailable. Please verify database configuration.');
}
?>
