<?php
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../config/database.php';

use App\Core\Auth;
use App\Core\Flash;
use App\Core\Security;
use App\Core\TenantScope;
use App\Services\AuditService;

Auth::requirePermission($pdo, 'suppliers.manage');
Security::requirePostMethod();

$id = (int)($_POST['id'] ?? 0);
if ($id > 0 && TenantScope::toggleActive($pdo, 'suppliers', $id)) {
    AuditService::log($pdo, 'supplier.toggle_active', 'supplier', $id);
    Flash::add('success', 'Supplier status updated.');
} else {
    Flash::add('danger', 'Supplier not found.');
}
header('Location: index.php');
exit;
