<?php
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../config/database.php';

use App\Core\Auth;
use App\Core\Flash;
use App\Core\Security;
use App\Core\TenantScope;
use App\Services\AuditService;

Auth::requirePermission($pdo, 'customers.manage');
Security::requirePostMethod();

$id = (int)($_POST['id'] ?? 0);
if ($id > 0 && TenantScope::toggleActive($pdo, 'customers', $id)) {
    AuditService::log($pdo, 'customer.toggle_active', 'customer', $id);
    Flash::add('success', 'Customer status updated.');
} else {
    Flash::add('danger', 'Customer not found.');
}
header('Location: index.php');
exit;
