<?php
namespace App\Core;

class ErrorHandler
{
    public static function register(): void
    {
        set_exception_handler([self::class, 'handleException']);
    }

    public static function log(string $level, string $message, array $context = []): void
    {
        $logDir = realpath(__DIR__ . '/../../') . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'logs';
        if (!is_dir($logDir)) {
            @mkdir($logDir, 0750, true);
        }
        $ht = $logDir . DIRECTORY_SEPARATOR . '.htaccess';
        if (!is_file($ht)) {
            @file_put_contents($ht, "Require all denied\nDeny from all\n");
        }
        $line = sprintf(
            "[%s] [%s] %s %s\n",
            date('Y-m-d H:i:s'),
            strtoupper($level),
            $message,
            $context ? json_encode($context, JSON_UNESCAPED_SLASHES) : ''
        );
        @file_put_contents($logDir . DIRECTORY_SEPARATOR . 'app.log', $line, FILE_APPEND | LOCK_EX);
    }

    public static function handleException(\Throwable $e): void
    {
        self::log('ERROR', $e->getMessage(), [
            'file' => $e->getFile(),
            'line' => $e->getLine(),
            'uri'  => $_SERVER['REQUEST_URI'] ?? 'cli',
            'user' => Auth::id(),
        ]);

        if (PHP_SAPI === 'cli') {
            fwrite(STDERR, "Error: " . $e->getMessage() . "\n");
            exit(1);
        }

        $isJson = str_contains($_SERVER['HTTP_ACCEPT'] ?? '', 'application/json')
               || str_contains($_SERVER['REQUEST_URI'] ?? '', '/ajax/');

        http_response_code(500);
        if ($isJson) {
            header('Content-Type: application/json');
            echo json_encode(['success' => false, 'message' => 'An internal server error occurred. Please try again.']);
        } else {
            echo '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8"><title>Application Error</title></head><body style="font-family:system-ui,sans-serif;padding:40px;max-width:560px;margin:auto;"><h2>Something went wrong</h2><p>An unexpected error occurred while processing your request. The issue has been logged for the administrator.</p><p><a href="javascript:history.back()">Go Back</a></p></body></html>';
        }
        exit(1);
    }
}
