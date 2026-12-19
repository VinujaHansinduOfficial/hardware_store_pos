<?php
/**
 * Idempotent Phase 1 + Phase 2 + Phase 3 + Phase 4 (Commercial SaaS) Migration Runner.
 * Safe to run multiple times via CLI (`php database/migrate.php`) or browser.
 */

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../config/database.php';

function columnExists(PDO $pdo, string $table, string $column): bool {
    $stmt = $pdo->prepare(
        "SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
         WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?"
    );
    $stmt->execute([$table, $column]);
    return (int)$stmt->fetchColumn() > 0;
}

function runMigrations(PDO $pdo): array {
    $log = [];

    // =========================================================================
    // PHASE 1 — CORE POS TABLES
    // =========================================================================
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS roles (
            id INT AUTO_INCREMENT PRIMARY KEY,
            name VARCHAR(60) NOT NULL UNIQUE,
            description VARCHAR(255) DEFAULT NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS permissions (
            id INT AUTO_INCREMENT PRIMARY KEY,
            code VARCHAR(80) NOT NULL UNIQUE,
            label VARCHAR(120) NOT NULL,
            module VARCHAR(60) NOT NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS role_permissions (
            role_id INT NOT NULL,
            permission_id INT NOT NULL,
            PRIMARY KEY (role_id, permission_id),
            FOREIGN KEY (role_id) REFERENCES roles(id) ON DELETE CASCADE,
            FOREIGN KEY (permission_id) REFERENCES permissions(id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS users (
            id INT AUTO_INCREMENT PRIMARY KEY,
            role_id INT NOT NULL,
            full_name VARCHAR(120) NOT NULL,
            username VARCHAR(60) NOT NULL UNIQUE,
            email VARCHAR(120) DEFAULT NULL,
            password_hash VARCHAR(255) NOT NULL,
            is_active TINYINT(1) DEFAULT 1,
            last_login DATETIME DEFAULT NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            FOREIGN KEY (role_id) REFERENCES roles(id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS units (
            id INT AUTO_INCREMENT PRIMARY KEY,
            name VARCHAR(60) NOT NULL UNIQUE,
            short_name VARCHAR(20) NOT NULL,
            allow_decimal TINYINT(1) DEFAULT 0,
            is_active TINYINT(1) DEFAULT 1,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS product_units (
            id INT AUTO_INCREMENT PRIMARY KEY,
            product_id INT NOT NULL,
            unit_id INT NOT NULL,
            conversion_factor DECIMAL(12,4) NOT NULL DEFAULT 1.0000,
            selling_price DECIMAL(12,2) NOT NULL DEFAULT 0.00,
            barcode VARCHAR(80) DEFAULT NULL,
            is_default TINYINT(1) DEFAULT 0,
            UNIQUE KEY uq_product_unit (product_id, unit_id),
            FOREIGN KEY (product_id) REFERENCES products(id) ON DELETE CASCADE,
            FOREIGN KEY (unit_id) REFERENCES units(id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS grns (
            id INT AUTO_INCREMENT PRIMARY KEY,
            purchase_id INT NOT NULL,
            grn_number VARCHAR(80) NOT NULL UNIQUE,
            received_by INT DEFAULT NULL,
            received_date DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            total_received_value DECIMAL(12,2) NOT NULL DEFAULT 0.00,
            notes TEXT,
            FOREIGN KEY (purchase_id) REFERENCES purchases(id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS grn_items (
            id INT AUTO_INCREMENT PRIMARY KEY,
            grn_id INT NOT NULL,
            purchase_item_id INT DEFAULT NULL,
            product_id INT NOT NULL,
            qty_received DECIMAL(12,2) NOT NULL,
            unit_cost DECIMAL(12,2) NOT NULL,
            line_total DECIMAL(12,2) NOT NULL,
            FOREIGN KEY (grn_id) REFERENCES grns(id) ON DELETE CASCADE,
            FOREIGN KEY (product_id) REFERENCES products(id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");
    $log[] = 'Verified Phase 1 tables.';

    // =========================================================================
    // PHASE 2 — BUSINESS MANAGEMENT TABLES
    // =========================================================================
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS expense_categories (
            id INT AUTO_INCREMENT PRIMARY KEY,
            name VARCHAR(80) NOT NULL UNIQUE,
            is_active TINYINT(1) DEFAULT 1
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS expenses (
            id INT AUTO_INCREMENT PRIMARY KEY,
            category_id INT NOT NULL,
            expense_date DATE NOT NULL,
            amount DECIMAL(12,2) NOT NULL,
            payment_method VARCHAR(50) NOT NULL DEFAULT 'Cash',
            reference_no VARCHAR(80) DEFAULT NULL,
            description VARCHAR(255) NOT NULL,
            user_id INT DEFAULT NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            FOREIGN KEY (category_id) REFERENCES expense_categories(id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS cash_movements (
            id INT AUTO_INCREMENT PRIMARY KEY,
            movement_date DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            direction ENUM('in','out') NOT NULL,
            amount DECIMAL(12,2) NOT NULL,
            category VARCHAR(60) NOT NULL DEFAULT 'Petty Cash',
            notes VARCHAR(255) DEFAULT NULL,
            user_id INT DEFAULT NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS daily_closings (
            id INT AUTO_INCREMENT PRIMARY KEY,
            closing_date DATE NOT NULL UNIQUE,
            opening_float DECIMAL(12,2) NOT NULL DEFAULT 0.00,
            cash_sales DECIMAL(12,2) NOT NULL DEFAULT 0.00,
            card_sales DECIMAL(12,2) NOT NULL DEFAULT 0.00,
            bank_sales DECIMAL(12,2) NOT NULL DEFAULT 0.00,
            credit_sales DECIMAL(12,2) NOT NULL DEFAULT 0.00,
            customer_cash_in DECIMAL(12,2) NOT NULL DEFAULT 0.00,
            cash_in_other DECIMAL(12,2) NOT NULL DEFAULT 0.00,
            cash_refunds DECIMAL(12,2) NOT NULL DEFAULT 0.00,
            cash_expenses DECIMAL(12,2) NOT NULL DEFAULT 0.00,
            supplier_cash_out DECIMAL(12,2) NOT NULL DEFAULT 0.00,
            cash_out_other DECIMAL(12,2) NOT NULL DEFAULT 0.00,
            expected_cash DECIMAL(12,2) NOT NULL DEFAULT 0.00,
            actual_counted_cash DECIMAL(12,2) NOT NULL DEFAULT 0.00,
            variance DECIMAL(12,2) NOT NULL DEFAULT 0.00,
            notes TEXT NULL,
            closed_by INT DEFAULT NULL,
            closed_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS quotations (
            id INT AUTO_INCREMENT PRIMARY KEY,
            quote_number VARCHAR(80) NOT NULL UNIQUE,
            customer_id INT DEFAULT NULL,
            customer_name VARCHAR(120) NOT NULL DEFAULT 'Walk-in Customer',
            customer_phone VARCHAR(50) DEFAULT NULL,
            quote_date DATE NOT NULL,
            valid_until DATE NOT NULL,
            subtotal DECIMAL(12,2) NOT NULL DEFAULT 0.00,
            discount DECIMAL(12,2) NOT NULL DEFAULT 0.00,
            total_amount DECIMAL(12,2) NOT NULL DEFAULT 0.00,
            status ENUM('draft','sent','accepted','converted','expired') NOT NULL DEFAULT 'draft',
            notes TEXT NULL,
            converted_sale_id INT DEFAULT NULL,
            user_id INT DEFAULT NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            FOREIGN KEY (customer_id) REFERENCES customers(id) ON DELETE SET NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS quotation_items (
            id INT AUTO_INCREMENT PRIMARY KEY,
            quotation_id INT NOT NULL,
            product_id INT NOT NULL,
            unit_id INT DEFAULT NULL,
            unit_label VARCHAR(30) DEFAULT 'pcs',
            qty DECIMAL(12,2) NOT NULL,
            unit_price DECIMAL(12,2) NOT NULL,
            item_discount DECIMAL(12,2) NOT NULL DEFAULT 0.00,
            line_total DECIMAL(12,2) NOT NULL,
            FOREIGN KEY (quotation_id) REFERENCES quotations(id) ON DELETE CASCADE,
            FOREIGN KEY (product_id) REFERENCES products(id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");
    $log[] = 'Verified Phase 2 tables (expenses, cash_movements, daily_closings, quotations).';

    // =========================================================================
    // PHASE 3 — ADVANCED HARDWARE POS TABLES
    // =========================================================================
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS branches (
            id INT AUTO_INCREMENT PRIMARY KEY,
            code VARCHAR(30) NOT NULL UNIQUE,
            name VARCHAR(120) NOT NULL,
            phone VARCHAR(50) DEFAULT NULL,
            address TEXT DEFAULT NULL,
            is_default TINYINT(1) DEFAULT 0,
            is_active TINYINT(1) DEFAULT 1,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS warehouses (
            id INT AUTO_INCREMENT PRIMARY KEY,
            branch_id INT NOT NULL,
            code VARCHAR(30) NOT NULL UNIQUE,
            name VARCHAR(120) NOT NULL,
            location VARCHAR(255) DEFAULT NULL,
            is_default TINYINT(1) DEFAULT 0,
            is_active TINYINT(1) DEFAULT 1,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            FOREIGN KEY (branch_id) REFERENCES branches(id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS warehouse_stock (
            warehouse_id INT NOT NULL,
            product_id INT NOT NULL,
            stock_qty DECIMAL(12,2) NOT NULL DEFAULT 0.00,
            updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (warehouse_id, product_id),
            FOREIGN KEY (warehouse_id) REFERENCES warehouses(id) ON DELETE CASCADE,
            FOREIGN KEY (product_id) REFERENCES products(id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS stock_transfers (
            id INT AUTO_INCREMENT PRIMARY KEY,
            transfer_number VARCHAR(80) NOT NULL UNIQUE,
            from_warehouse_id INT NOT NULL,
            to_warehouse_id INT NOT NULL,
            status ENUM('completed','cancelled') NOT NULL DEFAULT 'completed',
            notes TEXT NULL,
            user_id INT DEFAULT NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            FOREIGN KEY (from_warehouse_id) REFERENCES warehouses(id),
            FOREIGN KEY (to_warehouse_id) REFERENCES warehouses(id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS stock_transfer_items (
            id INT AUTO_INCREMENT PRIMARY KEY,
            transfer_id INT NOT NULL,
            product_id INT NOT NULL,
            qty DECIMAL(12,2) NOT NULL,
            FOREIGN KEY (transfer_id) REFERENCES stock_transfers(id) ON DELETE CASCADE,
            FOREIGN KEY (product_id) REFERENCES products(id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS product_variants (
            id INT AUTO_INCREMENT PRIMARY KEY,
            product_id INT NOT NULL,
            variant_name VARCHAR(150) NOT NULL,
            sku VARCHAR(80) DEFAULT NULL UNIQUE,
            barcode VARCHAR(80) DEFAULT NULL UNIQUE,
            cost_price DECIMAL(12,2) NOT NULL DEFAULT 0.00,
            selling_price DECIMAL(12,2) NOT NULL DEFAULT 0.00,
            wholesale_price DECIMAL(12,2) NOT NULL DEFAULT 0.00,
            stock_qty DECIMAL(12,2) NOT NULL DEFAULT 0.00,
            attributes_json TEXT NULL,
            is_active TINYINT(1) DEFAULT 1,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            FOREIGN KEY (product_id) REFERENCES products(id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS product_bulk_prices (
            id INT AUTO_INCREMENT PRIMARY KEY,
            product_id INT NOT NULL,
            min_qty DECIMAL(12,2) NOT NULL,
            unit_price DECIMAL(12,2) DEFAULT NULL,
            discount_percent DECIMAL(5,2) DEFAULT NULL,
            label VARCHAR(80) DEFAULT NULL,
            UNIQUE KEY uq_prod_bulk_min (product_id, min_qty),
            FOREIGN KEY (product_id) REFERENCES products(id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS contractor_projects (
            id INT AUTO_INCREMENT PRIMARY KEY,
            customer_id INT NOT NULL,
            project_name VARCHAR(150) NOT NULL,
            site_address VARCHAR(255) DEFAULT NULL,
            budget_estimate DECIMAL(12,2) NOT NULL DEFAULT 0.00,
            status ENUM('active','completed','on_hold') NOT NULL DEFAULT 'active',
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            FOREIGN KEY (customer_id) REFERENCES customers(id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS deliveries (
            id INT AUTO_INCREMENT PRIMARY KEY,
            delivery_number VARCHAR(80) NOT NULL UNIQUE,
            sale_id INT DEFAULT NULL,
            customer_id INT DEFAULT NULL,
            customer_name VARCHAR(120) NOT NULL,
            customer_phone VARCHAR(50) DEFAULT NULL,
            delivery_address TEXT NOT NULL,
            driver_name VARCHAR(100) DEFAULT NULL,
            vehicle_no VARCHAR(50) DEFAULT NULL,
            scheduled_date DATE NOT NULL,
            delivered_at DATETIME DEFAULT NULL,
            delivery_fee DECIMAL(12,2) NOT NULL DEFAULT 0.00,
            status ENUM('pending','dispatched','in_transit','delivered','cancelled') NOT NULL DEFAULT 'pending',
            notes TEXT NULL,
            user_id INT DEFAULT NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            FOREIGN KEY (sale_id) REFERENCES sales(id) ON DELETE SET NULL,
            FOREIGN KEY (customer_id) REFERENCES customers(id) ON DELETE SET NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");
    $log[] = 'Verified Phase 3 tables (branches, warehouses, warehouse_stock, transfers, variants, bulk_prices, contractor_projects, deliveries).';

    // =========================================================================
    // PHASE 4 — COMMERCIAL SAAS TABLES
    // =========================================================================
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS tenants (
            id INT AUTO_INCREMENT PRIMARY KEY,
            slug VARCHAR(60) NOT NULL UNIQUE,
            business_name VARCHAR(150) NOT NULL,
            owner_email VARCHAR(120) DEFAULT NULL,
            phone VARCHAR(50) DEFAULT NULL,
            currency VARCHAR(10) NOT NULL DEFAULT 'LKR',
            timezone VARCHAR(60) NOT NULL DEFAULT 'Asia/Colombo',
            status ENUM('trial','active','suspended') NOT NULL DEFAULT 'active',
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS subscription_plans (
            id INT AUTO_INCREMENT PRIMARY KEY,
            code VARCHAR(40) NOT NULL UNIQUE,
            name VARCHAR(80) NOT NULL,
            monthly_price DECIMAL(12,2) NOT NULL DEFAULT 0.00,
            yearly_price DECIMAL(12,2) NOT NULL DEFAULT 0.00,
            max_branches INT NOT NULL DEFAULT 1,
            max_users INT NOT NULL DEFAULT 3,
            max_products INT NOT NULL DEFAULT 500,
            features_json TEXT NULL,
            is_active TINYINT(1) DEFAULT 1
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS tenant_subscriptions (
            id INT AUTO_INCREMENT PRIMARY KEY,
            tenant_id INT NOT NULL,
            plan_id INT NOT NULL,
            billing_cycle ENUM('monthly','yearly') NOT NULL DEFAULT 'monthly',
            status ENUM('trial','active','past_due','cancelled') NOT NULL DEFAULT 'active',
            starts_at DATE NOT NULL,
            expires_at DATE NOT NULL,
            auto_renew TINYINT(1) NOT NULL DEFAULT 1,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            FOREIGN KEY (tenant_id) REFERENCES tenants(id) ON DELETE CASCADE,
            FOREIGN KEY (plan_id) REFERENCES subscription_plans(id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS subscription_invoices (
            id INT AUTO_INCREMENT PRIMARY KEY,
            tenant_id INT NOT NULL,
            plan_id INT NOT NULL,
            invoice_number VARCHAR(60) NOT NULL UNIQUE,
            amount DECIMAL(12,2) NOT NULL,
            status ENUM('paid','pending','failed') NOT NULL DEFAULT 'paid',
            billed_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            notes VARCHAR(255) DEFAULT NULL,
            FOREIGN KEY (tenant_id) REFERENCES tenants(id) ON DELETE CASCADE,
            FOREIGN KEY (plan_id) REFERENCES subscription_plans(id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS backup_logs (
            id INT AUTO_INCREMENT PRIMARY KEY,
            filename VARCHAR(180) NOT NULL,
            file_size_bytes BIGINT NOT NULL DEFAULT 0,
            encrypted TINYINT(1) NOT NULL DEFAULT 1,
            sha256_hash VARCHAR(64) DEFAULT NULL,
            status ENUM('success','failed') NOT NULL DEFAULT 'success',
            triggered_by VARCHAR(80) DEFAULT 'manual',
            notes VARCHAR(255) DEFAULT NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS offline_sync_logs (
            id INT AUTO_INCREMENT PRIMARY KEY,
            client_tx_uuid VARCHAR(80) NOT NULL UNIQUE,
            tenant_id INT NOT NULL DEFAULT 1,
            sale_id INT DEFAULT NULL,
            status ENUM('synced','duplicate','failed') NOT NULL DEFAULT 'synced',
            payload_json LONGTEXT NULL,
            error_message VARCHAR(255) DEFAULT NULL,
            synced_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");
    $log[] = 'Verified Phase 4 tables (tenants, subscription_plans, tenant_subscriptions, subscription_invoices, backup_logs, offline_sync_logs).';

    // =========================================================================
    // COLUMN ALTERATIONS (Phase 1 + Phase 2)
    // =========================================================================
    $alterations = [
        // Phase 1
        ['products', 'barcode',        "ADD COLUMN barcode VARCHAR(80) NULL UNIQUE AFTER sku"],
        ['products', 'unit_id',        "ADD COLUMN unit_id INT NULL AFTER supplier_id"],
        ['products', 'reorder_level',  "ADD COLUMN reorder_level DECIMAL(12,2) NOT NULL DEFAULT 5.00 AFTER stock_qty"],
        ['products', 'description',    "ADD COLUMN description TEXT NULL AFTER reorder_level"],
        ['sales', 'user_id',           "ADD COLUMN user_id INT NULL AFTER customer_id"],
        ['sales', 'amount_tendered',   "ADD COLUMN amount_tendered DECIMAL(12,2) NULL AFTER net_amount"],
        ['sales', 'change_due',        "ADD COLUMN change_due DECIMAL(12,2) DEFAULT 0.00 AFTER amount_tendered"],
        ['sale_items', 'unit_id',      "ADD COLUMN unit_id INT NULL AFTER product_id"],
        ['sale_items', 'unit_label',   "ADD COLUMN unit_label VARCHAR(30) NULL AFTER unit_id"],
        ['sale_items', 'base_qty',     "ADD COLUMN base_qty DECIMAL(12,4) NULL AFTER qty"],
        ['purchase_items', 'received_qty', "ADD COLUMN received_qty DECIMAL(12,2) NOT NULL DEFAULT 0.00 AFTER qty"],
        ['purchases', 'notes',         "ADD COLUMN notes TEXT NULL AFTER status"],
        ['purchases', 'user_id',       "ADD COLUMN user_id INT NULL AFTER supplier_id"],
        ['inventory_transactions', 'user_id',       "ADD COLUMN user_id INT NULL AFTER notes"],
        ['inventory_transactions', 'balance_after', "ADD COLUMN balance_after DECIMAL(12,2) NULL AFTER qty"],
        ['returns', 'restocked',       "ADD COLUMN restocked TINYINT(1) NOT NULL DEFAULT 1 AFTER reason"],
        ['returns', 'user_id',         "ADD COLUMN user_id INT NULL AFTER restocked"],
        // Phase 2
        ['customers', 'credit_limit',       "ADD COLUMN credit_limit DECIMAL(12,2) NOT NULL DEFAULT 0.00 AFTER outstanding_balance"],
        ['customers', 'credit_days',        "ADD COLUMN credit_days INT NOT NULL DEFAULT 30 AFTER credit_limit"],
        ['suppliers', 'credit_limit',       "ADD COLUMN credit_limit DECIMAL(12,2) NOT NULL DEFAULT 0.00 AFTER outstanding_balance"],
        ['suppliers', 'payment_terms_days', "ADD COLUMN payment_terms_days INT NOT NULL DEFAULT 30 AFTER credit_limit"],
        ['sales', 'quotation_id',           "ADD COLUMN quotation_id INT NULL AFTER user_id"],
        // Phase 3
        ['products', 'wholesale_price',     "ADD COLUMN wholesale_price DECIMAL(12,2) NOT NULL DEFAULT 0.00 AFTER selling_price"],
        ['products', 'wholesale_min_qty',   "ADD COLUMN wholesale_min_qty DECIMAL(12,2) NOT NULL DEFAULT 10.00 AFTER wholesale_price"],
        ['customers', 'customer_type',      "ADD COLUMN customer_type ENUM('retail','wholesale','contractor') NOT NULL DEFAULT 'retail' AFTER name"],
        ['customers', 'company_name',       "ADD COLUMN company_name VARCHAR(150) NULL AFTER customer_type"],
        ['customers', 'contractor_discount_pct', "ADD COLUMN contractor_discount_pct DECIMAL(5,2) NOT NULL DEFAULT 0.00 AFTER credit_days"],
        ['users', 'branch_id',              "ADD COLUMN branch_id INT NULL AFTER role_id"],
        ['sales', 'branch_id',              "ADD COLUMN branch_id INT NULL AFTER user_id"],
        ['sales', 'warehouse_id',           "ADD COLUMN warehouse_id INT NULL AFTER branch_id"],
        ['sales', 'price_tier',             "ADD COLUMN price_tier VARCHAR(20) NOT NULL DEFAULT 'retail' AFTER payment_method"],
        ['sales', 'project_id',             "ADD COLUMN project_id INT NULL AFTER quotation_id"],
        ['sale_items', 'variant_id',        "ADD COLUMN variant_id INT NULL AFTER product_id"],
        ['sale_items', 'variant_name',      "ADD COLUMN variant_name VARCHAR(150) NULL AFTER variant_id"],
        ['inventory_transactions', 'warehouse_id', "ADD COLUMN warehouse_id INT NULL AFTER product_id"],
        ['inventory_transactions', 'variant_id',   "ADD COLUMN variant_id INT NULL AFTER warehouse_id"],
        ['purchases', 'branch_id',          "ADD COLUMN branch_id INT NULL AFTER supplier_id"],
        ['purchases', 'warehouse_id',       "ADD COLUMN warehouse_id INT NULL AFTER branch_id"],
        ['expenses', 'branch_id',           "ADD COLUMN branch_id INT NULL AFTER category_id"],
        // Phase 4 — Multi-tenant scoping columns
        ['users', 'tenant_id',              "ADD COLUMN tenant_id INT NOT NULL DEFAULT 1 AFTER id"],
        ['branches', 'tenant_id',           "ADD COLUMN tenant_id INT NOT NULL DEFAULT 1 AFTER id"],
        ['warehouses', 'tenant_id',         "ADD COLUMN tenant_id INT NOT NULL DEFAULT 1 AFTER id"],
        ['products', 'tenant_id',           "ADD COLUMN tenant_id INT NOT NULL DEFAULT 1 AFTER id"],
        ['categories', 'tenant_id',         "ADD COLUMN tenant_id INT NOT NULL DEFAULT 1 AFTER id"],
        ['customers', 'tenant_id',          "ADD COLUMN tenant_id INT NOT NULL DEFAULT 1 AFTER id"],
        ['suppliers', 'tenant_id',          "ADD COLUMN tenant_id INT NOT NULL DEFAULT 1 AFTER id"],
        ['sales', 'tenant_id',              "ADD COLUMN tenant_id INT NOT NULL DEFAULT 1 AFTER id"],
        ['purchases', 'tenant_id',          "ADD COLUMN tenant_id INT NOT NULL DEFAULT 1 AFTER id"],
        ['expenses', 'tenant_id',           "ADD COLUMN tenant_id INT NOT NULL DEFAULT 1 AFTER id"],
        ['quotations', 'tenant_id',         "ADD COLUMN tenant_id INT NOT NULL DEFAULT 1 AFTER id"],
        ['deliveries', 'tenant_id',         "ADD COLUMN tenant_id INT NOT NULL DEFAULT 1 AFTER id"],
    ];

    foreach ($alterations as [$table, $col, $sql]) {
        if (!columnExists($pdo, $table, $col)) {
            $pdo->exec("ALTER TABLE `{$table}` {$sql}");
            $log[] = "Added column {$table}.{$col}";
        }
    }

    // =========================================================================
    // SEEDS (Units, Expense Categories, Roles, Permissions, Default Admin)
    // =========================================================================
    $defaultUnits = [
        ['Piece', 'pcs', 0], ['Box', 'box', 0], ['Pack', 'pkt', 0], ['Dozen', 'doz', 0],
        ['Pair', 'pr', 0], ['Kilogram', 'kg', 1], ['Gram', 'g', 1], ['Meter', 'm', 1],
        ['Foot', 'ft', 1], ['Roll', 'roll', 0], ['Liter', 'L', 1], ['Bag', 'bag', 0],
        ['Sheet', 'sht', 0], ['Length', 'len', 0],
    ];
    $unitStmt = $pdo->prepare("INSERT IGNORE INTO units (name, short_name, allow_decimal) VALUES (?, ?, ?)");
    foreach ($defaultUnits as $u) $unitStmt->execute($u);

    $pcsId = (int)$pdo->query("SELECT id FROM units WHERE short_name = 'pcs' LIMIT 1")->fetchColumn();
    if ($pcsId > 0) {
        $pdo->prepare("UPDATE products SET unit_id = ? WHERE unit_id IS NULL")->execute([$pcsId]);
    }

    $expCats = ['Store Rent', 'Electricity & Water', 'Staff Wages', 'Transport & Delivery', 'Packaging & Supplies', 'Maintenance & Repairs', 'Telephone & Internet', 'Miscellaneous'];
    $ecStmt = $pdo->prepare("INSERT IGNORE INTO expense_categories (name, is_active) VALUES (?, 1)");
    foreach ($expCats as $ec) $ecStmt->execute([$ec]);

    $roles = [
        ['Admin',           'Full unrestricted access to all POS and administration features'],
        ['Manager',         'Operations, inventory, purchases, returns, expenses, quotations, and reports'],
        ['Cashier',         'POS billing, receipts, held bills, quotations, and daily cash closing'],
        ['Inventory Clerk', 'Products, categories, units, purchases/GRN, and stock adjustments'],
    ];
    $roleStmt = $pdo->prepare("INSERT IGNORE INTO roles (name, description) VALUES (?, ?)");
    foreach ($roles as $r) $roleStmt->execute($r);

    $perms = [
        ['dashboard.view',   'View Dashboard',                'Dashboard'],
        ['pos.access',       'Use POS Terminal & Receipts',   'Sales'],
        ['returns.manage',   'Process Returns & Refunds',     'Sales'],
        ['sales.history',    'View Sales History & Summary',  'Sales'],
        ['quotations.manage','Create & Convert Quotations',   'Sales'],
        ['cash.closing',     'Perform Daily Cash Closing',    'Finance'],
        ['expenses.manage',  'Manage Expenses & Cashbook',    'Finance'],
        ['products.manage',  'Manage Products, Units & CSV',  'Catalog'],
        ['inventory.manage', 'Manage Stock In/Out & History', 'Inventory'],
        ['purchases.manage', 'Manage Purchase Orders & GRN',  'Purchases'],
        ['suppliers.manage', 'Manage Suppliers & Payments',   'Contacts'],
        ['customers.manage', 'Manage Customers & Payments',   'Contacts'],
        ['reports.view',     'View Reports & Analytics',      'Reports'],
        ['branches.manage',  'Manage Branches & Warehouses',  'Operations'],
        ['deliveries.manage','Manage Deliveries & Dispatch',  'Operations'],
        ['contractors.manage','Manage Contractor Accounts',   'Contacts'],
        ['saas.manage',      'Manage Tenants, Plans & Backups','SaaS Admin'],
        ['users.manage',     'Manage Users & Role Matrix',    'Admin'],
    ];
    $permStmt = $pdo->prepare("INSERT IGNORE INTO permissions (code, label, module) VALUES (?, ?, ?)");
    foreach ($perms as $p) $permStmt->execute($p);

    $roleMap = $pdo->query("SELECT name, id FROM roles")->fetchAll(PDO::FETCH_KEY_PAIR);
    $permMap = $pdo->query("SELECT code, id FROM permissions")->fetchAll(PDO::FETCH_KEY_PAIR);

    $rolePermMatrix = [
        'Admin' => array_keys($permMap),
        'Manager' => [
            'dashboard.view', 'pos.access', 'returns.manage', 'sales.history', 'quotations.manage',
            'cash.closing', 'expenses.manage', 'products.manage', 'inventory.manage',
            'purchases.manage', 'suppliers.manage', 'customers.manage', 'reports.view',
            'branches.manage', 'deliveries.manage', 'contractors.manage',
        ],
        'Cashier' => [
            'dashboard.view', 'pos.access', 'sales.history', 'quotations.manage', 'cash.closing', 'customers.manage', 'deliveries.manage',
        ],
        'Inventory Clerk' => [
            'dashboard.view', 'products.manage', 'inventory.manage', 'purchases.manage', 'suppliers.manage', 'branches.manage', 'deliveries.manage',
        ],
    ];

    $rpStmt = $pdo->prepare("INSERT IGNORE INTO role_permissions (role_id, permission_id) VALUES (?, ?)");
    foreach ($rolePermMatrix as $roleName => $codes) {
        if (!isset($roleMap[$roleName])) continue;
        $rid = (int)$roleMap[$roleName];
        foreach ($codes as $code) {
            if (isset($permMap[$code])) {
                $rpStmt->execute([$rid, (int)$permMap[$code]]);
            }
        }
    }

    $userCount = (int)$pdo->query("SELECT COUNT(*) FROM users")->fetchColumn();
    if ($userCount === 0 && isset($roleMap['Admin'])) {
        // Generate cryptographically random initial admin password (never hardcode admin123)
        $initialPass = bin2hex(random_bytes(7));
        $pdo->prepare("
            INSERT INTO users (role_id, full_name, username, email, password_hash, must_change_password, is_active)
            VALUES (?, 'Store Administrator', 'admin', 'admin@hardwarepos.local', ?, 1, 1)
        ")->execute([(int)$roleMap['Admin'], password_hash($initialPass, PASSWORD_DEFAULT)]);
        $credDir = realpath(__DIR__ . '/..') . DIRECTORY_SEPARATOR . 'storage';
        if (!is_dir($credDir)) @mkdir($credDir, 0750, true);
        @file_put_contents($credDir . DIRECTORY_SEPARATOR . 'initial_admin_credentials.txt', "Username: admin\nTemporary Password: {$initialPass}\nDelete this file after first login!\n");
        $log[] = "Created initial Admin user (username: admin) — temporary password saved to storage/initial_admin_credentials.txt (forced password change on first login).";
    }

    // Seed Default Branch & Main Warehouse + Backfill warehouse_stock
    $branchId = (int)$pdo->query("SELECT id FROM branches WHERE is_default = 1 LIMIT 1")->fetchColumn();
    if ($branchId === 0) {
        $pdo->exec("INSERT IGNORE INTO branches (code, name, phone, address, is_default, is_active) VALUES ('BR-MAIN', 'Main Hardware Branch', '', 'Headquarters', 1, 1)");
        $branchId = (int)$pdo->query("SELECT id FROM branches ORDER BY id ASC LIMIT 1")->fetchColumn();
    }
    $whId = (int)$pdo->query("SELECT id FROM warehouses WHERE is_default = 1 LIMIT 1")->fetchColumn();
    if ($whId === 0 && $branchId > 0) {
        $pdo->prepare("INSERT IGNORE INTO warehouses (branch_id, code, name, location, is_default, is_active) VALUES (?, 'WH-MAIN', 'Main Store & Yard', 'Ground Floor Yard', 1, 1)")
            ->execute([$branchId]);
        $whId = (int)$pdo->query("SELECT id FROM warehouses ORDER BY id ASC LIMIT 1")->fetchColumn();
    }
    if ($branchId > 0) {
        $pdo->prepare("UPDATE users SET branch_id = ? WHERE branch_id IS NULL")->execute([$branchId]);
        $pdo->prepare("UPDATE sales SET branch_id = ? WHERE branch_id IS NULL")->execute([$branchId]);
    }
    if ($whId > 0) {
        $pdo->prepare("
            INSERT IGNORE INTO warehouse_stock (warehouse_id, product_id, stock_qty)
            SELECT ?, id, stock_qty FROM products
        ")->execute([$whId]);
        $pdo->prepare("UPDATE sales SET warehouse_id = ? WHERE warehouse_id IS NULL")->execute([$whId]);
    }

    // Seed Phase 4 Default Tenant & SaaS Subscription Plans
    $pdo->exec("
        INSERT IGNORE INTO tenants (id, slug, business_name, owner_email, currency, timezone, status)
        VALUES (1, 'default-store', 'Hardware Store POS (Main)', 'admin@hardwarepos.local', 'LKR', 'Asia/Colombo', 'active')
    ");

    $plans = [
        ['starter', 'Starter', 2900.00, 29000.00, 1, 3, 500, json_encode(['Core POS & Barcode', '1 Branch & 1 Warehouse', 'Daily Cash Closing', 'Basic Reports'])],
        ['business', 'Business Pro', 7900.00, 79000.00, 3, 15, 10000, json_encode(['Everything in Starter', 'Up to 3 Branches & Multi-Warehouse', 'Quotations & Contractor Accounts', 'Delivery Dispatch & P&L Analytics'])],
        ['enterprise', 'Enterprise SaaS', 19900.00, 199000.00, 999, 999, 999999, json_encode(['Unlimited Branches, Users & SKUs', 'Multi-Tenant Admin & Offline Sync', 'Automated Encrypted Backups', 'Owner Mobile Dashboard & ABC Analytics'])],
    ];
    $plStmt = $pdo->prepare("
        INSERT IGNORE INTO subscription_plans
            (code, name, monthly_price, yearly_price, max_branches, max_users, max_products, features_json, is_active)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, 1)
    ");
    foreach ($plans as $pl) $plStmt->execute($pl);

    // Ensure Default Tenant has an active Enterprise subscription
    $hasSub = (int)$pdo->query("SELECT COUNT(*) FROM tenant_subscriptions WHERE tenant_id = 1")->fetchColumn();
    if ($hasSub === 0) {
        $entId = (int)$pdo->query("SELECT id FROM subscription_plans WHERE code = 'enterprise' LIMIT 1")->fetchColumn();
        if ($entId > 0) {
            $pdo->prepare("
                INSERT INTO tenant_subscriptions (tenant_id, plan_id, billing_cycle, status, starts_at, expires_at, auto_renew)
                VALUES (1, ?, 'yearly', 'active', CURDATE(), DATE_ADD(CURDATE(), INTERVAL 1 YEAR), 1)
            ")->execute([$entId]);
        }
    }

    // Run versioned migrations in database/migrations/*.php tracked via schema_migrations
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS schema_migrations (
            version VARCHAR(120) PRIMARY KEY,
            applied_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");
    $applied = $pdo->query("SELECT version FROM schema_migrations")->fetchAll(PDO::FETCH_COLUMN);
    $appliedSet = array_flip($applied);

    $migFiles = glob(__DIR__ . '/migrations/*.php') ?: [];
    sort($migFiles);
    foreach ($migFiles as $mf) {
        $ver = basename($mf, '.php');
        if (isset($appliedSet[$ver])) continue;
        $fn = require $mf;
        if (is_callable($fn)) {
            $subLog = $fn($pdo, 'columnExists');
            foreach ($subLog as $line) $log[] = $line;
        }
        $pdo->prepare("INSERT IGNORE INTO schema_migrations (version) VALUES (?)")->execute([$ver]);
        $log[] = "Recorded migration: {$ver}";
    }

    $log[] = 'All versioned migrations completed successfully.';
    return $log;
}

if (realpath(__FILE__) === realpath($_SERVER['SCRIPT_FILENAME'] ?? '')) {
    $results = runMigrations($pdo);
    if (PHP_SAPI === 'cli') {
        foreach ($results as $line) echo "[MIGRATE] {$line}\n";
    } else {
        header('Content-Type: text/plain; charset=utf-8');
        foreach ($results as $line) echo "[MIGRATE] {$line}\n";
    }
}
