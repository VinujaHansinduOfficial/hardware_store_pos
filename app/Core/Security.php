<?php
namespace App\Core;

class Security
{
    public static function startSecureSession(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            return;
        }
        if (PHP_SAPI === 'cli') {
            return;
        }

        $isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
                || (($_SERVER['SERVER_PORT'] ?? '') == 443)
                || (strtolower($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');

        @ini_set('session.use_strict_mode', '1');
        @ini_set('session.use_only_cookies', '1');
        @ini_set('session.cookie_httponly', '1');
        @ini_set('session.cookie_samesite', 'Lax');
        if ($isHttps) {
            @ini_set('session.cookie_secure', '1');
        }

        session_set_cookie_params([
            'lifetime' => 0,
            'path'     => '/',
            'domain'   => '',
            'secure'   => $isHttps,
            'httponly' => true,
            'samesite' => 'Lax',
        ]);

        session_start();
    }

    /**
     * Enforces CSRF token on all state-changing HTTP requests (POST/PUT/PATCH/DELETE).
     */
    public static function enforceCsrf(): void
    {
        if (PHP_SAPI === 'cli') {
            return;
        }
        $method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
        if (!in_array($method, ['POST', 'PUT', 'PATCH', 'DELETE'], true)) {
            return;
        }

        // Stateless Bearer-authenticated REST API v1 requests bypass cookie CSRF
        $uri = (string)($_SERVER['REQUEST_URI'] ?? '');
        $authHeader = (string)($_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '');
        if (str_contains($uri, '/api/v1/') && stripos($authHeader, 'Bearer ') === 0) {
            return;
        }

        $token = $_POST['_csrf']
            ?? $_SERVER['HTTP_X_CSRF_TOKEN']
            ?? null;

        if (!Auth::verifyCsrf(is_string($token) ? $token : null)) {
            ErrorHandler::log('SECURITY', 'CSRF verification failed', [
                'uri'    => $_SERVER['REQUEST_URI'] ?? '',
                'ip'     => self::clientIp(),
                'method' => $method,
            ]);
            http_response_code(403);
            $isJson = str_contains($_SERVER['HTTP_ACCEPT'] ?? '', 'application/json')
                   || str_contains($_SERVER['REQUEST_URI'] ?? '', '/ajax/');
            if ($isJson) {
                header('Content-Type: application/json');
                echo json_encode(['success' => false, 'message' => 'Invalid or expired security token. Please refresh and try again.']);
            } else {
                echo '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8"><title>403 Forbidden</title></head><body style="font-family:system-ui,sans-serif;padding:40px;max-width:540px;margin:auto;"><h2>403 — Security Token Expired</h2><p>Your form submission could not be verified (CSRF check failed). Please go back, refresh the page, and submit again.</p><p><a href="javascript:history.back()">← Go Back</a></p></body></html>';
            }
            exit;
        }
    }

    /**
     * Prevents open redirects: allows only clean relative paths on this origin (never //evil.com or http://...).
     */
    public static function sanitizeNextUrl(?string $next, string $fallback): string
    {
        if (!is_string($next) || $next === '') {
            return $fallback;
        }
        $next = trim($next);
        if (
            !str_starts_with($next, '/')
            || str_starts_with($next, '//')
            || str_contains($next, '\\')
            || str_contains($next, '://')
            || preg_match('/[\r\n\0]/', $next)
        ) {
            return $fallback;
        }
        $parsed = parse_url($next);
        if ($parsed === false || isset($parsed['scheme']) || isset($parsed['host'])) {
            return $fallback;
        }
        return $next;
    }

    public static function clientIp(): string
    {
        return trim((string)($_SERVER['REMOTE_ADDR'] ?? '127.0.0.1'));
    }

    public static function requirePostMethod(): void
    {
        if (PHP_SAPI === 'cli') return;
        if (strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
            http_response_code(405);
            header('Allow: POST');
            echo 'Method Not Allowed — use POST with a valid CSRF token.';
            exit;
        }
    }
}
