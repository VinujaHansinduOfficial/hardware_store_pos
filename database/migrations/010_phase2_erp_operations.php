<?php
/**
 * Migration 010: Phase 2 — Advanced Business & Operations Management
 * - Procurement workflow (requisitions, PO approvals, supplier catalog quotes)
 * - Warehouse bins/locations, multi-stage stock transfer approvals, cycle counts
 * - Delivery fleet (drivers, vehicles), 10 delivery statuses, POD capture
 * - Advanced pricing engine (promotions, customer-specific prices)
 * - Workforce departments & expense approvals
 * - Internal notifications & REST API v1 tokens + rate limiting
 */
return static function (PDO $pdo, callable $columnExists): array {
    $log = [];

    // 1. Purchase Requisitions & Supplier Catalog Quotes
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS purchase_requisitions (
            id INT AUTO_INCREMENT PRIMARY KEY,
            tenant_id INT NOT NULL DEFAULT 1,
            req_number VARCHAR(40) NOT NULL UNIQUE,
            requested_by INT NULL,
            department VARCHAR(80) NULL,
            status ENUM('draft','pending_approval','approved','rejected','converted') NOT NULL DEFAULT 'pending_approval',
            estimated_total DECIMAL(12,2) NOT NULL DEFAULT 0.00,
            approved_by INT NULL,
            approved_at DATETIME NULL,
            converted_po_id INT NULL,
            notes TEXT NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            INDEX idx_prq_tenant (tenant_id, status)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS purchase_requisition_items (
            id INT AUTO_INCREMENT PRIMARY KEY,
            requisition_id INT NOT NULL,
            product_id INT NOT NULL,
            qty DECIMAL(12,4) NOT NULL,
            estimated_unit_cost DECIMAL(12,2) NOT NULL DEFAULT 0.00,
            preferred_supplier_id INT NULL,
            INDEX idx_prqi_req (requisition_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS supplier_catalog_prices (
            id INT AUTO_INCREMENT PRIMARY KEY,
            tenant_id INT NOT NULL DEFAULT 1,
            supplier_id INT NOT NULL,
            product_id INT NOT NULL,
            quoted_price DECIMAL(12,2) NOT NULL,
            min_order_qty DECIMAL(12,4) NOT NULL DEFAULT 1.0000,
            lead_time_days INT NOT NULL DEFAULT 3,
            valid_until DATE NULL,
            updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            UNIQUE KEY uq_scp_sup_prod (tenant_id, supplier_id, product_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");

    // 2. Warehouse Storage Locations (Aisle / Rack / Bin) & Cycle Counts
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS warehouse_locations (
            id INT AUTO_INCREMENT PRIMARY KEY,
            tenant_id INT NOT NULL DEFAULT 1,
            warehouse_id INT NOT NULL,
            aisle VARCHAR(30) NOT NULL,
            rack VARCHAR(30) NOT NULL,
            bin_code VARCHAR(40) NOT NULL,
            label VARCHAR(120) NULL,
            is_active TINYINT(1) NOT NULL DEFAULT 1,
            UNIQUE KEY uq_wh_bin (warehouse_id, bin_code)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS stock_counts (
            id INT AUTO_INCREMENT PRIMARY KEY,
            tenant_id INT NOT NULL DEFAULT 1,
            warehouse_id INT NOT NULL,
            count_number VARCHAR(40) NOT NULL UNIQUE,
            status ENUM('open','reconciled') NOT NULL DEFAULT 'open',
            counted_by INT NULL,
            reconciled_by INT NULL,
            reconciled_at DATETIME NULL,
            notes TEXT NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS stock_count_items (
            id INT AUTO_INCREMENT PRIMARY KEY,
            count_id INT NOT NULL,
            product_id INT NOT NULL,
            system_qty DECIMAL(12,4) NOT NULL DEFAULT 0.0000,
            counted_qty DECIMAL(12,4) NOT NULL DEFAULT 0.0000,
            variance_qty DECIMAL(12,4) NOT NULL DEFAULT 0.0000,
            INDEX idx_sci_cnt (count_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");

    // 3. Delivery Fleet (Drivers & Vehicles)
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS delivery_drivers (
            id INT AUTO_INCREMENT PRIMARY KEY,
            tenant_id INT NOT NULL DEFAULT 1,
            name VARCHAR(120) NOT NULL,
            phone VARCHAR(40) NULL,
            license_no VARCHAR(60) NULL,
            is_active TINYINT(1) NOT NULL DEFAULT 1,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS delivery_vehicles (
            id INT AUTO_INCREMENT PRIMARY KEY,
            tenant_id INT NOT NULL DEFAULT 1,
            vehicle_no VARCHAR(40) NOT NULL,
            vehicle_type VARCHAR(60) NOT NULL DEFAULT 'Lorry',
            capacity_kg DECIMAL(10,2) NOT NULL DEFAULT 1500.00,
            is_active TINYINT(1) NOT NULL DEFAULT 1,
            UNIQUE KEY uq_veh_tenant (tenant_id, vehicle_no)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");

    // 4. Advanced Pricing Engine (Promotions & Customer-Specific Prices)
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS promotions (
            id INT AUTO_INCREMENT PRIMARY KEY,
            tenant_id INT NOT NULL DEFAULT 1,
            name VARCHAR(140) NOT NULL,
            promo_type ENUM('percent','fixed','bundle') NOT NULL DEFAULT 'percent',
            product_id INT NULL,
            category_id INT NULL,
            discount_value DECIMAL(12,2) NOT NULL DEFAULT 0.00,
            min_qty DECIMAL(12,4) NOT NULL DEFAULT 1.0000,
            priority INT NOT NULL DEFAULT 10,
            starts_at DATETIME NULL,
            ends_at DATETIME NULL,
            is_active TINYINT(1) NOT NULL DEFAULT 1,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            INDEX idx_promo_tenant_active (tenant_id, is_active, starts_at, ends_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS customer_product_prices (
            id INT AUTO_INCREMENT PRIMARY KEY,
            tenant_id INT NOT NULL DEFAULT 1,
            customer_id INT NOT NULL,
            product_id INT NOT NULL,
            custom_price DECIMAL(12,2) NOT NULL,
            valid_until DATE NULL,
            updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            UNIQUE KEY uq_cpp_cust_prod (tenant_id, customer_id, product_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");

    // 5. Departments, Notifications & API v1 Tokens
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS departments (
            id INT AUTO_INCREMENT PRIMARY KEY,
            tenant_id INT NOT NULL DEFAULT 1,
            name VARCHAR(100) NOT NULL,
            is_active TINYINT(1) NOT NULL DEFAULT 1,
            UNIQUE KEY uq_dept_tenant (tenant_id, name)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS notifications (
            id INT AUTO_INCREMENT PRIMARY KEY,
            tenant_id INT NOT NULL DEFAULT 1,
            user_id INT NULL,
            type VARCHAR(50) NOT NULL,
            title VARCHAR(180) NOT NULL,
            message TEXT NOT NULL,
            link_url VARCHAR(255) NULL,
            is_read TINYINT(1) NOT NULL DEFAULT 0,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            INDEX idx_notif_tenant_read (tenant_id, is_read, created_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS api_tokens (
            id INT AUTO_INCREMENT PRIMARY KEY,
            tenant_id INT NOT NULL DEFAULT 1,
            user_id INT NOT NULL,
            name VARCHAR(100) NOT NULL,
            token_hash CHAR(64) NOT NULL UNIQUE,
            scopes VARCHAR(255) NOT NULL DEFAULT 'products:read,inventory:read,customers:read,sales:read,quotations:read,deliveries:read,purchases:read',
            last_used_at DATETIME NULL,
            is_active TINYINT(1) NOT NULL DEFAULT 1,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS api_rate_limits (
            id INT AUTO_INCREMENT PRIMARY KEY,
            token_hash CHAR(64) NOT NULL,
            window_minute CHAR(16) NOT NULL,
            hit_count INT NOT NULL DEFAULT 1,
            UNIQUE KEY uq_api_rl (token_hash, window_minute)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");

    // 6. Column additions on existing tables
    $alters = [
        ['suppliers', 'category',         "ADD COLUMN category VARCHAR(80) NULL AFTER name"],
        ['suppliers', 'is_verified',      "ADD COLUMN is_verified TINYINT(1) NOT NULL DEFAULT 1 AFTER is_active"],
        ['purchases', 'approval_status',  "ADD COLUMN approval_status ENUM('not_required','pending','approved','rejected') NOT NULL DEFAULT 'approved' AFTER status"],
        ['purchases', 'approved_by',      "ADD COLUMN approved_by INT NULL AFTER approval_status"],
        ['purchases', 'approved_at',      "ADD COLUMN approved_at DATETIME NULL AFTER approved_by"],
        ['warehouse_stock', 'location_id',"ADD COLUMN location_id INT NULL AFTER product_id"],
        ['stock_transfers', 'approved_by',  "ADD COLUMN approved_by INT NULL AFTER status"],
        ['stock_transfers', 'approved_at',  "ADD COLUMN approved_at DATETIME NULL AFTER approved_by"],
        ['stock_transfers', 'dispatched_by',"ADD COLUMN dispatched_by INT NULL AFTER approved_at"],
        ['stock_transfers', 'dispatched_at',"ADD COLUMN dispatched_at DATETIME NULL AFTER dispatched_by"],
        ['stock_transfers', 'received_by',  "ADD COLUMN received_by INT NULL AFTER dispatched_at"],
        ['stock_transfers', 'received_at',  "ADD COLUMN received_at DATETIME NULL AFTER received_by"],
        ['stock_transfer_items', 'received_qty', "ADD COLUMN received_qty DECIMAL(12,4) NULL AFTER qty"],
        ['deliveries', 'driver_id',         "ADD COLUMN driver_id INT NULL AFTER driver_name"],
        ['deliveries', 'vehicle_id',        "ADD COLUMN vehicle_id INT NULL AFTER vehicle_no"],
        ['deliveries', 'proof_of_delivery', "ADD COLUMN proof_of_delivery VARCHAR(255) NULL AFTER notes"],
        ['deliveries', 'received_by_name',  "ADD COLUMN received_by_name VARCHAR(120) NULL AFTER proof_of_delivery"],
        ['deliveries', 'delivered_at',      "ADD COLUMN delivered_at DATETIME NULL AFTER received_by_name"],
        ['expenses', 'approval_status',     "ADD COLUMN approval_status ENUM('approved','pending','rejected') NOT NULL DEFAULT 'approved' AFTER amount"],
        ['expenses', 'approved_by',         "ADD COLUMN approved_by INT NULL AFTER approval_status"],
        ['expenses', 'approved_at',         "ADD COLUMN approved_at DATETIME NULL AFTER approved_by"],
        ['users', 'department_id',          "ADD COLUMN department_id INT NULL AFTER assigned_branch_id"],
    ];

    foreach ($alters as [$table, $col, $sql]) {
        if (!$columnExists($pdo, $table, $col)) {
            $pdo->exec("ALTER TABLE `{$table}` {$sql}");
            $log[] = "010: Added {$table}.{$col}";
        }
    }

    // Expand stock_transfers.status & deliveries.status enums
    try {
        $pdo->exec("ALTER TABLE stock_transfers MODIFY COLUMN status ENUM('pending','requested','approved','dispatched','completed','received','reconciled','cancelled') NOT NULL DEFAULT 'completed'");
    } catch (\Throwable $e) {}
    try {
        $pdo->exec("ALTER TABLE deliveries MODIFY COLUMN status ENUM('pending','scheduled','picking','packed','dispatched','in_transit','delivered','partially_delivered','failed','cancelled') NOT NULL DEFAULT 'pending'");
    } catch (\Throwable $e) {}

    // Seed default departments, approval threshold, and Phase 2 permissions
    $deptIns = $pdo->prepare("INSERT IGNORE INTO departments (tenant_id, name, is_active) VALUES (1, ?, 1)");
    foreach (['Sales Counter', 'Warehouse & Yard', 'Procurement', 'Logistics & Delivery', 'Accounts & Admin'] as $d) {
        $deptIns->execute([$d]);
    }

    $pdo->prepare("INSERT IGNORE INTO store_settings (tenant_id, setting_key, setting_value) VALUES (1, 'po_approval_threshold', '100000.00')")->execute();

    $pIns = $pdo->prepare("INSERT IGNORE INTO permissions (code, label, module) VALUES (?, ?, ?)");
    foreach ([
        ['procurement.approve', 'Approve Purchase Requisitions & High-Value POs', 'Procurement'],
        ['transfers.approve',   'Approve & Reconcile Warehouse Stock Transfers',  'Inventory'],
        ['expenses.approve',    'Approve Operating Expenses',                     'Finance'],
        ['api.manage',          'Manage REST API v1 Access Tokens',               'Integrations'],
    ] as $perm) {
        $pIns->execute($perm);
    }

    $log[] = '010: Completed Phase 2 ERP operations migration.';
    return $log;
};
