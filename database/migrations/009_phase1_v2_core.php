<?php
/**
 * Migration 009: Phase 1 V2 Core POS & Inventory upgrades
 * - Full 15 hardware measurement units
 * - Brands, extended product specs (contractor_price, min_selling_price, max_stock_level, dimensions, specifications, image_path)
 * - Unique invoice numbers, manager price overrides, product exchanges
 * - Quotations (draft/pending/sent/accepted/rejected/expired/converted, transport_charge, tax_rate, tax_amount)
 * - Bill of Quantities (boqs, boq_items)
 * - Customer payment allocations against specific invoices
 * - Purchase returns
 * - Shift cash additions / expenses (shift_cash_movements)
 * - Configurable receipt template settings
 */
return static function (PDO $pdo, callable $columnExists): array {
    $log = [];

    // 1. Full 15 hardware measurement units
    $units = [
        ['Piece',      'pcs',  0],
        ['Box',        'box',  0],
        ['Packet',     'pkt',  0],
        ['Kilogram',   'kg',   1],
        ['Gram',       'g',    1],
        ['Litre',      'L',    1],
        ['Millilitre', 'mL',   1],
        ['Metre',      'm',    1],
        ['Centimetre', 'cm',   1],
        ['Foot',       'ft',   1],
        ['Inch',       'in',   1],
        ['Roll',       'roll', 0],
        ['Bag',        'bag',  0],
        ['Bundle',     'bdl',  0],
        ['Pallet',     'plt',  0],
    ];
    $uIns = $pdo->prepare("INSERT IGNORE INTO units (name, short_name, allow_decimal, is_active) VALUES (?, ?, ?, 1)");
    foreach ($units as $u) {
        $uIns->execute($u);
    }

    // 2. Brands table
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS brands (
            id INT AUTO_INCREMENT PRIMARY KEY,
            tenant_id INT NOT NULL DEFAULT 1,
            name VARCHAR(100) NOT NULL,
            manufacturer VARCHAR(120) NULL,
            is_active TINYINT(1) NOT NULL DEFAULT 1,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            UNIQUE KEY uq_brand_tenant_name (tenant_id, name)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");

    // 3. BOQ tables
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS boqs (
            id INT AUTO_INCREMENT PRIMARY KEY,
            tenant_id INT NOT NULL DEFAULT 1,
            boq_number VARCHAR(40) NOT NULL UNIQUE,
            title VARCHAR(180) NOT NULL,
            customer_id INT NULL,
            customer_name VARCHAR(120) NOT NULL DEFAULT 'Walk-in Customer',
            customer_phone VARCHAR(40) NULL,
            project_name VARCHAR(150) NULL,
            estimated_total DECIMAL(12,2) NOT NULL DEFAULT 0.00,
            status ENUM('draft','finalized','converted') NOT NULL DEFAULT 'draft',
            converted_quotation_id INT NULL,
            notes TEXT NULL,
            user_id INT NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            INDEX idx_boq_tenant (tenant_id, status)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS boq_items (
            id INT AUTO_INCREMENT PRIMARY KEY,
            boq_id INT NOT NULL,
            product_id INT NULL,
            item_name VARCHAR(180) NOT NULL,
            unit_label VARCHAR(30) NOT NULL DEFAULT 'pcs',
            qty DECIMAL(12,4) NOT NULL DEFAULT 1.0000,
            estimated_unit_cost DECIMAL(12,2) NOT NULL DEFAULT 0.00,
            estimated_total DECIMAL(12,2) NOT NULL DEFAULT 0.00,
            notes VARCHAR(255) NULL,
            INDEX idx_boq_items_boq (boq_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");

    // 4. Customer payment allocations against specific invoices
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS customer_payment_allocations (
            id INT AUTO_INCREMENT PRIMARY KEY,
            tenant_id INT NOT NULL DEFAULT 1,
            payment_id INT NOT NULL,
            sale_id INT NOT NULL,
            allocated_amount DECIMAL(12,2) NOT NULL DEFAULT 0.00,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            INDEX idx_cpa_payment (payment_id),
            INDEX idx_cpa_sale (sale_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");

    // 5. Purchase returns
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS purchase_returns (
            id INT AUTO_INCREMENT PRIMARY KEY,
            tenant_id INT NOT NULL DEFAULT 1,
            purchase_id INT NOT NULL,
            supplier_id INT NOT NULL,
            product_id INT NOT NULL,
            qty DECIMAL(12,4) NOT NULL,
            unit_cost DECIMAL(12,2) NOT NULL DEFAULT 0.00,
            refund_amount DECIMAL(12,2) NOT NULL DEFAULT 0.00,
            reason VARCHAR(255) NULL,
            user_id INT NULL,
            return_date DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            INDEX idx_pr_tenant_po (tenant_id, purchase_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");

    // 6. Shift cash additions & expenses
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS shift_cash_movements (
            id INT AUTO_INCREMENT PRIMARY KEY,
            tenant_id INT NOT NULL DEFAULT 1,
            shift_id INT NOT NULL,
            direction ENUM('in','out') NOT NULL,
            amount DECIMAL(12,2) NOT NULL,
            reason VARCHAR(200) NOT NULL,
            user_id INT NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            INDEX idx_scm_shift (shift_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");

    // 7. Column additions
    $alters = [
        ['products', 'brand_id',             "ADD COLUMN brand_id INT NULL AFTER subcategory_id"],
        ['products', 'contractor_price',     "ADD COLUMN contractor_price DECIMAL(12,2) NOT NULL DEFAULT 0.00 AFTER wholesale_price"],
        ['products', 'min_selling_price',    "ADD COLUMN min_selling_price DECIMAL(12,2) NOT NULL DEFAULT 0.00 AFTER contractor_price"],
        ['products', 'max_stock_level',      "ADD COLUMN max_stock_level DECIMAL(12,2) NOT NULL DEFAULT 0.00 AFTER reorder_level"],
        ['products', 'dimensions',           "ADD COLUMN dimensions VARCHAR(120) NULL AFTER max_stock_level"],
        ['products', 'specifications',       "ADD COLUMN specifications TEXT NULL AFTER dimensions"],
        ['products', 'image_path',           "ADD COLUMN image_path VARCHAR(255) NULL AFTER specifications"],
        ['sales', 'invoice_number',          "ADD COLUMN invoice_number VARCHAR(40) NULL AFTER id"],
        ['sales', 'exchange_of_sale_id',     "ADD COLUMN exchange_of_sale_id INT NULL AFTER quotation_id"],
        ['sale_items', 'override_price',     "ADD COLUMN override_price DECIMAL(12,2) NULL AFTER unit_price"],
        ['sale_items', 'override_by',        "ADD COLUMN override_by INT NULL AFTER override_price"],
        ['quotations', 'transport_charge',   "ADD COLUMN transport_charge DECIMAL(12,2) NOT NULL DEFAULT 0.00 AFTER discount"],
        ['quotations', 'tax_rate',           "ADD COLUMN tax_rate DECIMAL(5,2) NOT NULL DEFAULT 0.00 AFTER transport_charge"],
        ['quotations', 'tax_amount',         "ADD COLUMN tax_amount DECIMAL(12,2) NOT NULL DEFAULT 0.00 AFTER tax_rate"],
        ['quotations', 'boq_id',             "ADD COLUMN boq_id INT NULL AFTER customer_id"],
    ];

    foreach ($alters as [$table, $col, $sql]) {
        if (!$columnExists($pdo, $table, $col)) {
            $pdo->exec("ALTER TABLE `{$table}` {$sql}");
            $log[] = "009: Added {$table}.{$col}";
        }
    }

    // Expand quotations.status to include pending and rejected
    try {
        $pdo->exec("ALTER TABLE quotations MODIFY COLUMN status ENUM('draft','pending','sent','accepted','rejected','expired','converted') NOT NULL DEFAULT 'draft'");
    } catch (\Throwable $e) {
        // Ignore if already matching
    }

    // Backfill unique invoice_number on historical sales and add unique index
    $pdo->exec("
        UPDATE sales
        SET invoice_number = CONCAT('INV-', DATE_FORMAT(sale_date, '%Y%m%d'), '-', LPAD(id, 5, '0'))
        WHERE invoice_number IS NULL OR invoice_number = ''
    ");
    try {
        $idx = $pdo->query("SHOW INDEX FROM sales WHERE Key_name = 'uq_sales_invoice_no'")->fetch();
        if (!$idx) {
            $pdo->exec("ALTER TABLE sales ADD UNIQUE KEY uq_sales_invoice_no (invoice_number)");
            $log[] = '009: Added UNIQUE index uq_sales_invoice_no on sales.invoice_number';
        }
    } catch (\Throwable $e) {
        // Ignore
    }

    // Configurable receipt template settings
    $setIns = $pdo->prepare("INSERT IGNORE INTO store_settings (tenant_id, setting_key, setting_value) VALUES (1, ?, ?)");
    $setIns->execute(['receipt_header', 'Hardware & Building Supplies']);
    $setIns->execute(['receipt_address', '']);
    $setIns->execute(['receipt_phone', '']);
    $setIns->execute(['receipt_footer', 'Thank you for your purchase! Goods sold are returnable within 7 days with original receipt.']);
    $setIns->execute(['receipt_show_sku', '1']);

    // Price override permission
    $pdo->prepare("INSERT IGNORE INTO permissions (code, label, module) VALUES ('sales.price_override', 'Override Item Selling Prices at POS', 'POS')")->execute();

    $log[] = '009: Completed Phase 1 V2 schema upgrades (15 UOMs, brands, extended products, BOQs, payment allocations, purchase returns, shift cash movements, receipt settings).';
    return $log;
};
