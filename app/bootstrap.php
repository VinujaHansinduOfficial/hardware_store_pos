<?php
/**
 * PSR-4 autoloader, hardened session setup, global error handler, and central CSRF enforcement.
 */
spl_autoload_register(static function (string $class): void {
    $prefix = 'App\\';
    if (!str_starts_with($class, $prefix)) {
        return;
    }
    $relative = substr($class, strlen($prefix));
    $file = __DIR__ . '/' . str_replace('\\', '/', $relative) . '.php';
    if (is_file($file)) {
        require_once $file;
    }
});

\App\Core\ErrorHandler::register();
\App\Core\Security::startSecureSession();
\App\Core\Security::enforceCsrf();
