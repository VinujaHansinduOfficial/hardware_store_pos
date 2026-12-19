<?php
/**
 * Migration 005: Security hardening (login_attempts, manager_pin_hash, must_change_password),
 * Audit logs, Shifts, Tax/VAT settings, and complete tenant_id isolation columns.
 */
return static function (PDO $pdo, callable $columnExists): array {
    $log = [];

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS login_attempts (
            id INT AUTO_INCREMENT PRIMARY KEY,
            ip_address VARCHAR(45) NOT NULL,
            username VARCHAR(80) NOT NULL,
            attempted_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            INDEX idx_la_ip_time (ip_address, attempted_at),
            INDEX idx_la_user_time (username, attempted_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS audit_logs (
            id INT AUTO_INCREMENT PRIMARY KEY,
            tenant_id INT NOT NULL DEFAULT 1,
            user_id INT DEFAULT NULL,
            action VARCHAR(80) NOT NULL,
            entity_type VARCHAR(60) NOT NULL,
            entity_id INT DEFAULT NULL,
            ip_address VARCHAR(45) DEFAULT NULL,
            details_json TEXT NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            INDEX idx_audit_tenant_date (tenant_id, created_at),
            INDEX idx_audit_action (action)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS shifts (
            id INT AUTO_INCREMENT PRIMARY KEY,
            tenant_id INT NOT NULL DEFAULT 1,
            branch_id INT DEFAULT NULL,
            user_id INT NOT NULL,
            opened_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            closed_at DATETIME DEFAULT NULL,
            opening_float DECIMAL(12,2) NOT NULL DEFAULT 0.00,
            expected_cash DECIMAL(12,2) NOT NULL DEFAULT 0.00,
            actual_cash DECIMAL(12,2) DEFAULT NULL,
            variance DECIMAL(12,2) DEFAULT NULL,
            status ENUM('open','closed') NOT NULL DEFAULT 'open',
            notes TEXT NULL,
            INDEX idx_shifts_user_status (user_id, status)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS store_settings (
            id INT AUTO_INCREMENT PRIMARY KEY,
            tenant_id INT NOT NULL DEFAULT 1,
            setting_key VARCHAR(80) NOT NULL,
            setting_value VARCHAR(255) NOT NULL DEFAULT '',
            updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            UNIQUE KEY uq_tenant_setting (tenant_id, setting_key)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");

    $alters = [
        ['users', 'must_change_password', "ADD COLUMN must_change_password TINYINT(1) NOT NULL DEFAULT 0 AFTER password_hash"],
        ['users', 'manager_pin_hash',     "ADD COLUMN manager_pin_hash VARCHAR(255) NULL AFTER must_change_password"],
        ['products', 'tax_rate',          "ADD COLUMN tax_rate DECIMAL(5,2) NOT NULL DEFAULT 0.00 AFTER wholesale_min_qty"],
        ['sales', 'tax_rate',             "ADD COLUMN tax_rate DECIMAL(5,2) NOT NULL DEFAULT 0.00 AFTER bill_discount"],
        ['sales', 'tax_amount',           "ADD COLUMN tax_amount DECIMAL(12,2) NOT NULL DEFAULT 0.00 AFTER tax_rate"],
        ['sales', 'shift_id',             "ADD COLUMN shift_id INT NULL AFTER project_id"],
        ['sales', 'voided_by',            "ADD COLUMN voided_by INT NULL AFTER status"],
        ['sales', 'void_reason',          "ADD COLUMN void_reason VARCHAR(255) NULL AFTER voided_by"],
        ['sales', 'voided_at',            "ADD COLUMN voided_at DATETIME NULL AFTER void_reason"],
        // Complete multi-tenant coverage across every remaining business table
        ['subcategories', 'tenant_id',          "ADD COLUMN tenant_id INT NOT NULL DEFAULT 1 AFTER id"],
        ['held_bills', 'tenant_id',             "ADD COLUMN tenant_id INT NOT NULL DEFAULT 1 AFTER id"],
        ['returns', 'tenant_id',                "ADD COLUMN tenant_id INT NOT NULL DEFAULT 1 AFTER id"],
        ['inventory_transactions', 'tenant_id', "ADD COLUMN tenant_id INT NOT NULL DEFAULT 1 AFTER id"],
        ['supplier_payments', 'tenant_id',      "ADD COLUMN tenant_id INT NOT NULL DEFAULT 1 AFTER id"],
        ['customer_payments', 'tenant_id',      "ADD COLUMN tenant_id INT NOT NULL DEFAULT 1 AFTER id"],
        ['daily_closings', 'tenant_id',         "ADD COLUMN tenant_id INT NOT NULL DEFAULT 1 AFTER id"],
        ['stock_transfers', 'tenant_id',        "ADD COLUMN tenant_id INT NOT NULL DEFAULT 1 AFTER id"],
        ['grns', 'tenant_id',                   "ADD COLUMN tenant_id INT NOT NULL DEFAULT 1 AFTER id"],
        ['expense_categories', 'tenant_id',     "ADD COLUMN tenant_id INT NOT NULL DEFAULT 1 AFTER id"],
    ];

    foreach ($alters as [$table, $col, $sql]) {
        if (!$columnExists($pdo, $table, $col)) {
            $pdo->exec("ALTER TABLE `{$table}` {$sql}");
            $log[] = "005: Added {$table}.{$col}";
        }
    }

    // Seed default store settings for tenant 1
    $setStmt = $pdo->prepare("INSERT IGNORE INTO store_settings (tenant_id, setting_key, setting_value) VALUES (1, ?, ?)");
    $setStmt->execute(['tax_rate', '0.00']);
    $setStmt->execute(['tax_label', 'VAT']);
    $setStmt->execute(['allow_negative_stock', '0']);
    $setStmt->execute(['cashier_max_discount_pct', '10']);
    $setStmt->execute(['manager_max_discount_pct', '30']);

    // Add audit permission
    $pdo->prepare("INSERT IGNORE INTO permissions (code, label, module) VALUES ('audit.view', 'View Security & Audit Logs', 'Admin')")->execute();

    $log[] = '005: Verified login_attempts, audit_logs, shifts, store_settings, tax columns, and full tenant_id coverage.';
    return $log;
};
