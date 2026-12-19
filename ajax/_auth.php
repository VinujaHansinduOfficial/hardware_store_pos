<?php
/**
 * Shared authentication, permission, and tenant guard for all AJAX JSON endpoints.
 */
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../config/database.php';

use App\Core\Auth;
use App\Core\TenantScope;

header('Content-Type: application/json; charset=utf-8');

function require_ajax_auth(PDO $pdo, ?string $permission = null): int
{
    if (!Auth::check()) {
        http_response_code(401);
        echo json_encode(['success' => false, 'message' => 'Authentication required.']);
        exit;
    }

    if ($permission !== null && !Auth::can($pdo, $permission)) {
        http_response_code(403);
        echo json_encode(['success' => false, 'message' => 'Forbidden: missing permission ' . $permission]);
        exit;
    }

    return TenantScope::id($pdo);
}
