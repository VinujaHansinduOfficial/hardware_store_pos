<?php
/**
 * Migration 008: Enterprise permissions (per-role discount caps, branch-scoped staff accounts, granular permissions).
 */
return static function (PDO $pdo, callable $columnExists): array {
    $log = [];

    if (!$columnExists($pdo, 'roles', 'max_discount_pct')) {
        $pdo->exec("ALTER TABLE roles ADD COLUMN max_discount_pct DECIMAL(5,2) NOT NULL DEFAULT 10.00 AFTER description");
        $pdo->exec("UPDATE roles SET max_discount_pct = 100.00 WHERE name = 'Admin'");
        $pdo->exec("UPDATE roles SET max_discount_pct = 30.00 WHERE name = 'Manager'");
        $pdo->exec("UPDATE roles SET max_discount_pct = 5.00 WHERE name = 'Cashier'");
        $pdo->exec("UPDATE roles SET max_discount_pct = 0.00 WHERE name = 'Inventory Clerk'");
        $log[] = '008: Added roles.max_discount_pct and seeded defaults';
    }

    if (!$columnExists($pdo, 'users', 'assigned_branch_id')) {
        $pdo->exec("ALTER TABLE users ADD COLUMN assigned_branch_id INT NULL AFTER role_id");
        $log[] = '008: Added users.assigned_branch_id';
    }

    // Granular enterprise permissions
    $perms = [
        ['reports.centralized', 'Centralized Multi-Branch & Warehouse Reports', 'Enterprise'],
        ['sales.void',          'Void Invoices & Restock Sales',                'POS'],
        ['discounts.override',  'Approve High POS Discounts',                   'POS'],
    ];
    $ins = $pdo->prepare("INSERT IGNORE INTO permissions (code, label, module) VALUES (?, ?, ?)");
    foreach ($perms as $p) {
        $ins->execute($p);
    }

    // Grant new enterprise permissions to Manager role by default (Admin always has all)
    $mgrId = (int)$pdo->query("SELECT id FROM roles WHERE name = 'Manager' LIMIT 1")->fetchColumn();
    if ($mgrId > 0) {
        $rpIns = $pdo->prepare("
            INSERT IGNORE INTO role_permissions (role_id, permission_id)
            SELECT ?, id FROM permissions WHERE code IN ('reports.centralized', 'sales.void', 'discounts.override')
        ");
        $rpIns->execute([$mgrId]);
    }

    $log[] = '008: Verified enterprise permissions, per-role discount caps, and user branch scoping.';
    return $log;
};
