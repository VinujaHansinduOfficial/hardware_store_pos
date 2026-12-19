<?php
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../config/database.php';

use App\Core\Auth;
use App\Core\Flash;
use App\Core\Security;
use App\Core\TenantScope;
use App\Services\AuditService;

Auth::requirePermission($pdo, 'products.manage');
Security::requirePostMethod();

$id = (int)($_POST['id'] ?? 0);
if ($id > 0 && TenantScope::toggleActive($pdo, 'subcategories', $id)) {
    AuditService::log($pdo, 'subcategory.toggle_active', 'subcategory', $id);
    Flash::add('success', 'Subcategory status updated.');
} else {
    Flash::add('danger', 'Subcategory not found.');
}
header('Location: index.php');
exit;
