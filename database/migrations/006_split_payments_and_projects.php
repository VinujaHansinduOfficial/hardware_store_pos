<?php
/**
 * Migration 006: Split payments ledger (`sale_payments`) and partial-credit tracking (`paid_amount`, `balance_due`).
 */
return static function (PDO $pdo, callable $columnExists): array {
    $log = [];

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS sale_payments (
            id INT AUTO_INCREMENT PRIMARY KEY,
            tenant_id INT NOT NULL DEFAULT 1,
            sale_id INT NOT NULL,
            payment_method VARCHAR(40) NOT NULL,
            amount DECIMAL(12,2) NOT NULL DEFAULT 0.00,
            reference_no VARCHAR(80) NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            INDEX idx_sp_sale (sale_id),
            INDEX idx_sp_tenant_method (tenant_id, payment_method, created_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");

    if (!$columnExists($pdo, 'sales', 'paid_amount')) {
        $pdo->exec("ALTER TABLE sales ADD COLUMN paid_amount DECIMAL(12,2) NOT NULL DEFAULT 0.00 AFTER net_amount");
        $log[] = '006: Added sales.paid_amount';
    }
    if (!$columnExists($pdo, 'sales', 'balance_due')) {
        $pdo->exec("ALTER TABLE sales ADD COLUMN balance_due DECIMAL(12,2) NOT NULL DEFAULT 0.00 AFTER paid_amount");
        $log[] = '006: Added sales.balance_due';
    }

    // Backfill paid_amount & balance_due on historical sales where both are still 0
    $pdo->exec("
        UPDATE sales
        SET paid_amount = CASE WHEN status = 'outstanding' THEN 0.00 ELSE net_amount END,
            balance_due = CASE WHEN status = 'outstanding' THEN net_amount ELSE 0.00 END
        WHERE paid_amount = 0.00 AND balance_due = 0.00 AND net_amount > 0
    ");

    // Backfill sale_payments for any historical sale lacking payment legs
    $pdo->exec("
        INSERT INTO sale_payments (tenant_id, sale_id, payment_method, amount, created_at)
        SELECT COALESCE(s.tenant_id, 1), s.id,
               CASE WHEN s.status = 'outstanding' THEN 'Outstanding' ELSE COALESCE(NULLIF(s.payment_method, ''), 'Cash') END,
               s.net_amount,
               s.sale_date
        FROM sales s
        WHERE s.net_amount > 0
          AND NOT EXISTS (SELECT 1 FROM sale_payments sp WHERE sp.sale_id = s.id)
    ");

    $log[] = '006: Verified sale_payments table and backfilled historical payment legs.';
    return $log;
};
