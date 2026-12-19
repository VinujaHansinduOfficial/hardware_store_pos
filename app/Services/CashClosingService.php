<?php
namespace App\Services;

use PDO;

class CashClosingService
{
    /**
     * Computes live daily cash flow & sales breakdown for a given date (YYYY-MM-DD).
     */
    public static function calculateSummary(PDO $pdo, string $date, float $openingFloat = 0.0): array
    {
        // Sales by payment method
        $sStmt = $pdo->prepare("
            SELECT payment_method, status, COUNT(*) AS cnt, COALESCE(SUM(net_amount), 0) AS total
            FROM sales
            WHERE DATE(sale_date) = ?
            GROUP BY payment_method, status
        ");
        $sStmt->execute([$date]);

        $cashSales = 0.0; $cardSales = 0.0; $bankSales = 0.0; $creditSales = 0.0; $txCount = 0;
        foreach ($sStmt->fetchAll() as $r) {
            $txCount += (int)$r['cnt'];
            $amt = (float)$r['total'];
            $pm = strtolower($r['payment_method']);
            if ($r['status'] === 'outstanding' || $pm === 'outstanding') {
                $creditSales += $amt;
            } elseif ($pm === 'cash') {
                $cashSales += $amt;
            } elseif ($pm === 'card') {
                $cardSales += $amt;
            } else {
                $bankSales += $amt;
            }
        }

        // Customer cash collections
        $cpStmt = $pdo->prepare("SELECT COALESCE(SUM(amount), 0) FROM customer_payments WHERE DATE(payment_date) = ? AND LOWER(payment_method) = 'cash'");
        $cpStmt->execute([$date]);
        $customerCashIn = (float)$cpStmt->fetchColumn();

        // Cash refunds
        $rfStmt = $pdo->prepare("
            SELECT COALESCE(SUM(r.refund_amount), 0)
            FROM returns r
            LEFT JOIN sales s ON s.id = r.sale_id
            WHERE DATE(r.return_date) = ? AND LOWER(COALESCE(s.payment_method, 'cash')) = 'cash'
        ");
        $rfStmt->execute([$date]);
        $cashRefunds = (float)$rfStmt->fetchColumn();

        // Cash expenses
        $exStmt = $pdo->prepare("SELECT COALESCE(SUM(amount), 0) FROM expenses WHERE expense_date = ? AND LOWER(payment_method) = 'cash'");
        $exStmt->execute([$date]);
        $cashExpenses = (float)$exStmt->fetchColumn();

        // Supplier cash payouts
        $spStmt = $pdo->prepare("SELECT COALESCE(SUM(amount), 0) FROM supplier_payments WHERE DATE(payment_date) = ? AND LOWER(payment_method) = 'cash'");
        $spStmt->execute([$date]);
        $supplierCashOut = (float)$spStmt->fetchColumn();

        // Manual cashbook movements
        $cmIn = $pdo->prepare("SELECT COALESCE(SUM(amount), 0) FROM cash_movements WHERE DATE(movement_date) = ? AND direction = 'in'");
        $cmIn->execute([$date]);
        $cashInOther = (float)$cmIn->fetchColumn();

        $cmOut = $pdo->prepare("SELECT COALESCE(SUM(amount), 0) FROM cash_movements WHERE DATE(movement_date) = ? AND direction = 'out'");
        $cmOut->execute([$date]);
        $cashOutOther = (float)$cmOut->fetchColumn();

        $expectedCash = round(
            $openingFloat + $cashSales + $customerCashIn + $cashInOther
            - $cashRefunds - $cashExpenses - $supplierCashOut - $cashOutOther,
            2
        );

        return [
            'closing_date'      => $date,
            'tx_count'          => $txCount,
            'opening_float'     => $openingFloat,
            'cash_sales'        => $cashSales,
            'card_sales'        => $cardSales,
            'bank_sales'        => $bankSales,
            'credit_sales'      => $creditSales,
            'total_sales'       => $cashSales + $cardSales + $bankSales + $creditSales,
            'customer_cash_in'  => $customerCashIn,
            'cash_in_other'     => $cashInOther,
            'cash_refunds'      => $cashRefunds,
            'cash_expenses'     => $cashExpenses,
            'supplier_cash_out' => $supplierCashOut,
            'cash_out_other'    => $cashOutOther,
            'expected_cash'     => $expectedCash,
        ];
    }

    public static function saveClosing(PDO $pdo, array $summary, float $actualCounted, string $notes, ?int $userId): void
    {
        $variance = round($actualCounted - (float)$summary['expected_cash'], 2);

        $stmt = $pdo->prepare("
            INSERT INTO daily_closings (
                closing_date, opening_float, cash_sales, card_sales, bank_sales, credit_sales,
                customer_cash_in, cash_in_other, cash_refunds, cash_expenses, supplier_cash_out,
                cash_out_other, expected_cash, actual_counted_cash, variance, notes, closed_by, closed_at
            ) VALUES (
                ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW()
            )
            ON DUPLICATE KEY UPDATE
                opening_float = VALUES(opening_float),
                cash_sales = VALUES(cash_sales),
                card_sales = VALUES(card_sales),
                bank_sales = VALUES(bank_sales),
                credit_sales = VALUES(credit_sales),
                customer_cash_in = VALUES(customer_cash_in),
                cash_in_other = VALUES(cash_in_other),
                cash_refunds = VALUES(cash_refunds),
                cash_expenses = VALUES(cash_expenses),
                supplier_cash_out = VALUES(supplier_cash_out),
                cash_out_other = VALUES(cash_out_other),
                expected_cash = VALUES(expected_cash),
                actual_counted_cash = VALUES(actual_counted_cash),
                variance = VALUES(variance),
                notes = VALUES(notes),
                closed_by = VALUES(closed_by),
                closed_at = NOW()
        ");

        $stmt->execute([
            $summary['closing_date'],
            $summary['opening_float'],
            $summary['cash_sales'],
            $summary['card_sales'],
            $summary['bank_sales'],
            $summary['credit_sales'],
            $summary['customer_cash_in'],
            $summary['cash_in_other'],
            $summary['cash_refunds'],
            $summary['cash_expenses'],
            $summary['supplier_cash_out'],
            $summary['cash_out_other'],
            $summary['expected_cash'],
            $actualCounted,
            $variance,
            $notes ?: null,
            $userId,
        ]);
    }
}
