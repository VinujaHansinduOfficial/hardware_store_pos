<?php
/**
 * Migration 007: Supplier invoice tracking on GRNs and Purchase Orders.
 */
return static function (PDO $pdo, callable $columnExists): array {
    $log = [];

    $alters = [
        ['grns', 'supplier_invoice_no',      "ADD COLUMN supplier_invoice_no VARCHAR(80) NULL AFTER grn_number"],
        ['grns', 'supplier_invoice_date',    "ADD COLUMN supplier_invoice_date DATE NULL AFTER supplier_invoice_no"],
        ['purchases', 'supplier_invoice_no', "ADD COLUMN supplier_invoice_no VARCHAR(80) NULL AFTER po_number"],
        ['purchases', 'due_date',            "ADD COLUMN due_date DATE NULL AFTER purchase_date"],
    ];

    foreach ($alters as [$table, $col, $sql]) {
        if (!$columnExists($pdo, $table, $col)) {
            $pdo->exec("ALTER TABLE `{$table}` {$sql}");
            $log[] = "007: Added {$table}.{$col}";
        }
    }

    $log[] = '007: Verified supplier invoice columns on grns and purchases.';
    return $log;
};
