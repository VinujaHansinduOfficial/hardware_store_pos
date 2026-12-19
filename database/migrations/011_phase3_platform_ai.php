<?php
/**
 * Migration 011: Phase 3 — Multi-Branch Pricing, Public Catalogue, Customer Portal,
 * Online Orders (POS Sync), AI Demand Forecasting, and Notification Channels/Outbox.
 */
return static function (PDO $pdo, callable $columnExists): array {
    $log = [];

    // 1. Branch-specific pricing & product availability
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS branch_product_prices (
            id INT AUTO_INCREMENT PRIMARY KEY,
            tenant_id INT NOT NULL DEFAULT 1,
            branch_id INT NOT NULL,
            product_id INT NOT NULL,
            selling_price DECIMAL(12,2) NULL,
            wholesale_price DECIMAL(12,2) NULL,
            is_available TINYINT(1) NOT NULL DEFAULT 1,
            updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            UNIQUE KEY uq_branch_prod (tenant_id, branch_id, product_id),
            INDEX idx_bpp_branch (branch_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");

    // 2. Public catalogue visibility flags on products
    $prodCols = [
        ['is_public',          "ADD COLUMN is_public TINYINT(1) NOT NULL DEFAULT 1 AFTER is_active"],
        ['is_featured',        "ADD COLUMN is_featured TINYINT(1) NOT NULL DEFAULT 0 AFTER is_public"],
        ['public_description', "ADD COLUMN public_description TEXT NULL AFTER description"],
    ];
    foreach ($prodCols as [$col, $sql]) {
        if (!$columnExists($pdo, 'products', $col)) {
            $pdo->exec("ALTER TABLE products {$sql}");
            $log[] = "011: Added products.{$col}";
        }
    }

    // 3. Customer Portal accounts & support tickets
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS customer_accounts (
            id INT AUTO_INCREMENT PRIMARY KEY,
            tenant_id INT NOT NULL DEFAULT 1,
            customer_id INT NOT NULL,
            email VARCHAR(160) NOT NULL,
            password_hash VARCHAR(255) NOT NULL,
            is_active TINYINT(1) NOT NULL DEFAULT 1,
            last_login DATETIME NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            UNIQUE KEY uq_portal_email (tenant_id, email),
            INDEX idx_portal_cust (customer_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS customer_support_tickets (
            id INT AUTO_INCREMENT PRIMARY KEY,
            tenant_id INT NOT NULL DEFAULT 1,
            customer_id INT NOT NULL,
            subject VARCHAR(180) NOT NULL,
            message TEXT NOT NULL,
            status ENUM('open','in_progress','resolved','closed') NOT NULL DEFAULT 'open',
            staff_reply TEXT NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            INDEX idx_ticket_cust (tenant_id, customer_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");

    // 4. Online orders & items (with UNIQUE synced_sale_id to guarantee zero double-deduction)
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS online_orders (
            id INT AUTO_INCREMENT PRIMARY KEY,
            tenant_id INT NOT NULL DEFAULT 1,
            order_number VARCHAR(50) NOT NULL UNIQUE,
            branch_id INT NOT NULL,
            customer_id INT NULL,
            customer_name VARCHAR(150) NOT NULL,
            customer_phone VARCHAR(40) NOT NULL,
            customer_email VARCHAR(160) NULL,
            fulfillment_type ENUM('delivery','collection') NOT NULL DEFAULT 'collection',
            delivery_address TEXT NULL,
            payment_policy VARCHAR(60) NOT NULL DEFAULT 'Pay on Delivery / Collection',
            subtotal DECIMAL(12,2) NOT NULL DEFAULT 0.00,
            total_amount DECIMAL(12,2) NOT NULL DEFAULT 0.00,
            status ENUM('pending_confirmation','confirmed','processing','synced_to_pos','completed','cancelled') NOT NULL DEFAULT 'pending_confirmation',
            synced_sale_id INT NULL UNIQUE,
            notes TEXT NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            INDEX idx_oo_tenant_status (tenant_id, status),
            INDEX idx_oo_customer (customer_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS online_order_items (
            id INT AUTO_INCREMENT PRIMARY KEY,
            order_id INT NOT NULL,
            product_id INT NOT NULL,
            unit_id INT NULL,
            qty DECIMAL(12,4) NOT NULL,
            unit_price DECIMAL(12,2) NOT NULL,
            line_total DECIMAL(12,2) NOT NULL,
            INDEX idx_ooi_order (order_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");

    // 5. AI Demand Forecasts & model evaluation history
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS demand_forecasts (
            id INT AUTO_INCREMENT PRIMARY KEY,
            tenant_id INT NOT NULL DEFAULT 1,
            branch_id INT NULL,
            product_id INT NOT NULL,
            horizon_days INT NOT NULL DEFAULT 14,
            predicted_qty DECIMAL(12,2) NOT NULL DEFAULT 0.00,
            lower_bound DECIMAL(12,2) NOT NULL DEFAULT 0.00,
            upper_bound DECIMAL(12,2) NOT NULL DEFAULT 0.00,
            recommended_reorder_qty DECIMAL(12,2) NOT NULL DEFAULT 0.00,
            model_name VARCHAR(60) NOT NULL,
            mae DECIMAL(10,4) NULL,
            mape DECIMAL(10,2) NULL,
            confidence_level ENUM('high','medium','low') NOT NULL DEFAULT 'low',
            history_days_used INT NOT NULL DEFAULT 0,
            generated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            INDEX idx_df_tenant_prod (tenant_id, product_id, generated_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");

    // 6. Configurable Notification Channels, Templates & Background Job Outbox
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS notification_channels (
            id INT AUTO_INCREMENT PRIMARY KEY,
            tenant_id INT NOT NULL DEFAULT 1,
            channel ENUM('in_app','email','sms','webhook') NOT NULL,
            is_enabled TINYINT(1) NOT NULL DEFAULT 0,
            config_json TEXT NULL,
            updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            UNIQUE KEY uq_nc_tenant_chan (tenant_id, channel)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS notification_templates (
            id INT AUTO_INCREMENT PRIMARY KEY,
            tenant_id INT NOT NULL DEFAULT 1,
            event_key VARCHAR(60) NOT NULL,
            channel ENUM('in_app','email','sms','webhook') NOT NULL DEFAULT 'email',
            subject VARCHAR(180) NOT NULL,
            body_template TEXT NOT NULL,
            is_active TINYINT(1) NOT NULL DEFAULT 1,
            UNIQUE KEY uq_nt_key (tenant_id, event_key, channel)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS notification_outbox (
            id INT AUTO_INCREMENT PRIMARY KEY,
            tenant_id INT NOT NULL DEFAULT 1,
            channel ENUM('in_app','email','sms','webhook') NOT NULL,
            recipient VARCHAR(180) NOT NULL,
            subject VARCHAR(180) NOT NULL,
            body TEXT NOT NULL,
            status ENUM('queued','sent','failed','skipped_disabled') NOT NULL DEFAULT 'queued',
            attempts INT NOT NULL DEFAULT 0,
            last_error VARCHAR(255) NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            processed_at DATETIME NULL,
            INDEX idx_outbox_status (tenant_id, status, created_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");

    // Seed default notification channels (in_app ON, external channels OFF by default — no hardcoded credentials)
    $ncIns = $pdo->prepare("INSERT IGNORE INTO notification_channels (tenant_id, channel, is_enabled, config_json) VALUES (1, ?, ?, ?)");
    $ncIns->execute(['in_app',  1, '{}']);
    $ncIns->execute(['email',   0, '{"from_email":"","smtp_host":"","smtp_port":587}']);
    $ncIns->execute(['sms',     0, '{"provider":"","endpoint_url":"","sender_id":""}']);
    $ncIns->execute(['webhook', 0, '{"endpoint_url":""}']);

    // Seed default notification templates
    $ntIns = $pdo->prepare("INSERT IGNORE INTO notification_templates (tenant_id, event_key, channel, subject, body_template, is_active) VALUES (1, ?, ?, ?, ?, 1)");
    $templates = [
        ['order_confirmed',   'email', 'Order {{order_number}} Confirmed', 'Hello {{customer_name}}, your hardware order {{order_number}} totaling {{total_amount}} has been confirmed.'],
        ['delivery_updated',  'sms',   'Delivery Update', 'Delivery {{delivery_number}} is now {{status}}.'],
        ['payment_reminder',  'email', 'Account Balance Reminder', 'Dear {{customer_name}}, your outstanding balance is {{balance}}. Please arrange payment at your convenience.'],
        ['low_stock_warning', 'email', 'Low Stock Alert', '{{count}} hardware product(s) are at or below reorder levels.'],
        ['po_approval',       'email', 'Purchase Order Approval Needed', 'PO {{po_number}} requires manager approval.'],
    ];
    foreach ($templates as $tpl) {
        $ntIns->execute($tpl);
    }

    // Seed Phase 3 permissions
    $pIns = $pdo->prepare("INSERT IGNORE INTO permissions (code, label, module) VALUES (?, ?, ?)");
    foreach ([
        ['online_orders.manage', 'Manage Online Orders & Catalogue', 'Online Store'],
        ['ai.view',              'Access AI Forecasting & Business Assistant', 'Intelligence'],
        ['mobile.inventory',     'Use Mobile Inventory PWA', 'Inventory'],
    ] as [$code, $label, $mod]) {
        $pIns->execute([$code, $label, $mod]);
    }

    // Grant Phase 3 permissions to Admin & Manager by default
    $pdo->exec("
        INSERT IGNORE INTO role_permissions (role_id, permission_id)
        SELECT r.id, p.id
        FROM roles r
        JOIN permissions p ON p.code IN ('online_orders.manage', 'ai.view', 'mobile.inventory')
        WHERE r.name IN ('Admin', 'Manager')
    ");
    // Grant mobile.inventory to Inventory Clerk too
    $pdo->exec("
        INSERT IGNORE INTO role_permissions (role_id, permission_id)
        SELECT r.id, p.id
        FROM roles r
        JOIN permissions p ON p.code = 'mobile.inventory'
        WHERE r.name = 'Inventory Clerk'
    ");

    $log[] = '011: Applied Phase 3 schema (branch pricing, customer portal, online orders, AI forecasting, notification channels).';
    return $log;
};
