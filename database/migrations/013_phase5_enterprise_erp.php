<?php
/**
 * Migration 013: Phase 5 — Enterprise Accounting & ERP Extensions
 * - Chart of Accounts (chart_of_accounts)
 * - Double-Entry General Ledger (journal_entries, journal_lines)
 * - Multi-Currency & Exchange Rates (currencies)
 * - Signed ERP Webhook Subscriptions & Delivery Log (webhook_subscriptions, webhook_deliveries)
 */
return static function (PDO $pdo, callable $columnExists): array {
    $log = [];

    // 1. Chart of Accounts
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS chart_of_accounts (
            id INT AUTO_INCREMENT PRIMARY KEY,
            tenant_id INT NOT NULL DEFAULT 1,
            code VARCHAR(20) NOT NULL,
            name VARCHAR(120) NOT NULL,
            account_type ENUM('asset','liability','equity','revenue','expense') NOT NULL,
            is_system TINYINT(1) NOT NULL DEFAULT 0,
            is_active TINYINT(1) NOT NULL DEFAULT 1,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            UNIQUE KEY uq_coa_code (tenant_id, code),
            INDEX idx_coa_type (tenant_id, account_type)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");

    // 2. Immutable Double-Entry Journal Entries & Lines
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS journal_entries (
            id INT AUTO_INCREMENT PRIMARY KEY,
            tenant_id INT NOT NULL DEFAULT 1,
            branch_id INT NULL,
            entry_number VARCHAR(50) NOT NULL UNIQUE,
            entry_date DATE NOT NULL,
            reference_type VARCHAR(40) NULL,
            reference_id INT NULL,
            description VARCHAR(255) NOT NULL,
            reversed_entry_id INT NULL UNIQUE,
            total_debit DECIMAL(14,2) NOT NULL DEFAULT 0.00,
            total_credit DECIMAL(14,2) NOT NULL DEFAULT 0.00,
            posted_by INT NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            INDEX idx_je_tenant_date (tenant_id, entry_date),
            INDEX idx_je_ref (tenant_id, reference_type, reference_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS journal_lines (
            id INT AUTO_INCREMENT PRIMARY KEY,
            journal_entry_id INT NOT NULL,
            account_id INT NOT NULL,
            debit DECIMAL(14,2) NOT NULL DEFAULT 0.00,
            credit DECIMAL(14,2) NOT NULL DEFAULT 0.00,
            memo VARCHAR(200) NULL,
            INDEX idx_jl_entry (journal_entry_id),
            INDEX idx_jl_acct (account_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");

    // 3. Multi-Currency & Exchange Rates
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS currencies (
            id INT AUTO_INCREMENT PRIMARY KEY,
            tenant_id INT NOT NULL DEFAULT 1,
            code CHAR(3) NOT NULL,
            name VARCHAR(80) NOT NULL,
            symbol VARCHAR(10) NOT NULL,
            exchange_rate DECIMAL(14,6) NOT NULL DEFAULT 1.000000,
            is_base TINYINT(1) NOT NULL DEFAULT 0,
            is_active TINYINT(1) NOT NULL DEFAULT 1,
            updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            UNIQUE KEY uq_curr_tenant (tenant_id, code)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");

    // 4. Signed ERP Webhook Subscriptions & Outbound Delivery Log
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS webhook_subscriptions (
            id INT AUTO_INCREMENT PRIMARY KEY,
            tenant_id INT NOT NULL DEFAULT 1,
            name VARCHAR(120) NOT NULL,
            target_url VARCHAR(255) NOT NULL,
            secret_key VARCHAR(128) NOT NULL,
            events VARCHAR(255) NOT NULL DEFAULT 'sale.completed,purchase.received,online_order.created,stock.low,journal.posted',
            is_active TINYINT(1) NOT NULL DEFAULT 1,
            created_by INT NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            INDEX idx_wh_tenant_active (tenant_id, is_active)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS webhook_deliveries (
            id INT AUTO_INCREMENT PRIMARY KEY,
            tenant_id INT NOT NULL DEFAULT 1,
            subscription_id INT NOT NULL,
            event_name VARCHAR(60) NOT NULL,
            payload_json MEDIUMTEXT NOT NULL,
            signature CHAR(64) NOT NULL,
            status ENUM('queued','delivered','failed') NOT NULL DEFAULT 'queued',
            http_status INT NULL,
            attempts INT NOT NULL DEFAULT 0,
            last_error VARCHAR(255) NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            delivered_at DATETIME NULL,
            INDEX idx_whd_status (tenant_id, status, created_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");

    // Seed standard Hardware Store Chart of Accounts for Tenant #1
    $coaIns = $pdo->prepare("
        INSERT IGNORE INTO chart_of_accounts (tenant_id, code, name, account_type, is_system, is_active)
        VALUES (1, ?, ?, ?, 1, 1)
    ");
    foreach ([
        ['1000', 'Cash on Hand',           'asset'],
        ['1010', 'Bank & Card Clearing',   'asset'],
        ['1100', 'Accounts Receivable',    'asset'],
        ['1200', 'Inventory Asset',        'asset'],
        ['2000', 'Accounts Payable',       'liability'],
        ['2100', 'Sales Tax / VAT Payable','liability'],
        ['3000', 'Owner Equity',           'equity'],
        ['4000', 'Hardware Sales Revenue', 'revenue'],
        ['5000', 'Cost of Goods Sold',     'expense'],
        ['6000', 'Operating Expenses',     'expense'],
    ] as [$code, $name, $type]) {
        $coaIns->execute([$code, $name, $type]);
    }

    // Seed default currencies for Tenant #1 (base = LKR / configured CURRENCY)
    $currIns = $pdo->prepare("
        INSERT IGNORE INTO currencies (tenant_id, code, name, symbol, exchange_rate, is_base, is_active)
        VALUES (1, ?, ?, ?, ?, ?, 1)
    ");
    foreach ([
        ['LKR', 'Sri Lankan Rupee', 'Rs.', 1.000000,   1],
        ['USD', 'US Dollar',        '$',   300.000000, 0],
        ['EUR', 'Euro',             '€',   325.000000, 0],
        ['GBP', 'British Pound',    '£',   380.000000, 0],
        ['INR', 'Indian Rupee',     '₹',   3.600000,   0],
    ] as [$code, $name, $sym, $rate, $isBase]) {
        $currIns->execute([$code, $name, $sym, $rate, $isBase]);
    }

    // Seed accounting.manage permission and grant to Admin & Manager
    $pdo->prepare("INSERT IGNORE INTO permissions (code, label, module) VALUES ('accounting.manage', 'Chart of Accounts, General Ledger & Multi-Currency', 'Finance')")
        ->execute();
    $pdo->exec("
        INSERT IGNORE INTO role_permissions (role_id, permission_id)
        SELECT r.id, p.id FROM roles r
        JOIN permissions p ON p.code = 'accounting.manage'
        WHERE r.name IN ('Admin', 'Manager')
    ");

    $log[] = '013: Applied Phase 5 Enterprise Accounting, Multi-Currency & ERP Webhooks schema.';
    return $log;
};
