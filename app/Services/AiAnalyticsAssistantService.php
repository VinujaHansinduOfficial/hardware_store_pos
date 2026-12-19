<?php
namespace App\Services;

use App\Core\TenantScope;
use PDO;
use RuntimeException;

/**
 * Permission-Enforced, Branch-Scoped Business Analytics Assistant.
 *
 * Security guarantees:
 *   - NEVER executes unrestricted SQL from user or LLM input.
 *   - Routes questions strictly to parameterized, whitelisted analytics intents.
 *   - Enforces user permissions (e.g. reports.view, customers.manage, purchases.manage).
 *   - Enforces branch isolation for branch-pinned staff.
 *   - Clearly tags every answer as 'historical_fact' vs 'ai_prediction'.
 *   - Logs every query to audit_logs.
 */
class AiAnalyticsAssistantService
{
    /**
     * Answers a natural-language business question under strict RBAC & branch scoping.
     *
     * @param array $permissions List of permission codes granted to the current user
     * @param int|null $pinnedBranchId Non-null when the user is restricted to a single branch
     */
    public static function ask(
        PDO $pdo,
        string $question,
        int $tenantId,
        int $userId,
        array $permissions,
        ?int $pinnedBranchId = null
    ): array {
        $q = trim($question);
        if ($q === '') {
            throw new RuntimeException('Please enter a business question.');
        }

        $lower = strtolower($q);
        $hasPerm = static fn(string $code): bool => in_array($code, $permissions, true);

        // Log assistant interaction for security auditability
        AuditService::log($pdo, 'ai_assistant.query', 'ai_assistant', null, [
            'question'   => mb_substr($q, 0, 180),
            'branch_pin' => $pinnedBranchId,
        ], $userId, $tenantId);

        // 1. Purchase recommendations / what to buy -> AI Prediction (requires purchases.manage or inventory.manage)
        if (str_contains($lower, 'purchase') || str_contains($lower, 'reorder') || str_contains($lower, 'buy')) {
            if (!$hasPerm('purchases.manage') && !$hasPerm('inventory.manage')) {
                throw new RuntimeException('Access denied: requires purchases.manage or inventory.manage permission.');
            }
            $recs = DemandForecastService::getPurchaseRecommendations($pdo, $tenantId, 14, $pinnedBranchId, 15);
            $urgent = array_values(array_filter($recs, fn($r) => $r['recommended_reorder_qty'] > 0));
            $rows = array_slice($urgent, 0, 8);
            $summary = empty($rows)
                ? 'All monitored hardware items currently cover forecasted 14-day demand.'
                : count($rows) . ' item(s) are recommended for purchase based on 14-day statistical demand forecasts.';

            return [
                'intent'      => 'purchase_recommendations',
                'data_source' => 'ai_prediction',
                'summary'     => $summary,
                'caveat'      => 'Forecasted quantities are statistical estimates; review and approve before issuing Purchase Orders.',
                'columns'     => ['Product', 'Current Stock', '14d Forecast', 'Suggested Qty', 'Confidence'],
                'rows'        => array_map(fn($r) => [
                    $r['product_name'],
                    (string)$r['current_stock'],
                    (string)$r['predicted_qty'],
                    (string)$r['recommended_reorder_qty'],
                    strtoupper($r['confidence_level']),
                ], $rows),
            ];
        }

        // 2. Overdue customer balances (requires customers.manage or reports.view)
        if (str_contains($lower, 'overdue') || str_contains($lower, 'debt') || str_contains($lower, 'credit')) {
            if (!$hasPerm('customers.manage') && !$hasPerm('reports.view')) {
                throw new RuntimeException('Access denied: requires customers.manage or reports.view permission.');
            }
            $st = $pdo->prepare("
                SELECT name, phone, outstanding_balance, credit_limit
                FROM customers
                WHERE tenant_id = ? AND outstanding_balance > 0
                ORDER BY outstanding_balance DESC
                LIMIT 10
            ");
            $st->execute([$tenantId]);
            $rows = $st->fetchAll();
            $total = array_sum(array_map(fn($r) => (float)$r['outstanding_balance'], $rows));

            return [
                'intent'      => 'overdue_customers',
                'data_source' => 'historical_fact',
                'summary'     => empty($rows)
                    ? 'No customers currently have outstanding credit balances.'
                    : count($rows) . ' customer account(s) hold outstanding balances totaling ' . number_format($total, 2) . '.',
                'columns'     => ['Customer', 'Phone', 'Outstanding Balance', 'Credit Limit'],
                'rows'        => array_map(fn($r) => [
                    $r['name'],
                    $r['phone'] ?: '—',
                    number_format((float)$r['outstanding_balance'], 2),
                    number_format((float)$r['credit_limit'], 2),
                ], $rows),
            ];
        }

        // 3. Lowest stock warehouse (requires inventory.manage or reports.view)
        if (str_contains($lower, 'warehouse') || str_contains($lower, 'lowest stock')) {
            if (!$hasPerm('inventory.manage') && !$hasPerm('reports.view')) {
                throw new RuntimeException('Access denied: requires inventory.manage or reports.view permission.');
            }
            $sql = "
                SELECT w.name AS wh_name, b.name AS branch_name,
                       COALESCE(SUM(ws.stock_qty), 0) AS total_units,
                       SUM(CASE WHEN ws.stock_qty <= p.reorder_level THEN 1 ELSE 0 END) AS low_skus
                FROM warehouses w
                JOIN branches b ON b.id = w.branch_id
                LEFT JOIN warehouse_stock ws ON ws.warehouse_id = w.id
                LEFT JOIN products p ON p.id = ws.product_id
                WHERE w.tenant_id = ? AND w.is_active = 1
            ";
            $params = [$tenantId];
            if ($pinnedBranchId) {
                $sql .= " AND w.branch_id = ?";
                $params[] = $pinnedBranchId;
            }
            $sql .= " GROUP BY w.id, w.name, b.name ORDER BY total_units ASC LIMIT 10";
            $st = $pdo->prepare($sql);
            $st->execute($params);
            $rows = $st->fetchAll();

            return [
                'intent'      => 'warehouse_stock',
                'data_source' => 'historical_fact',
                'summary'     => empty($rows)
                    ? 'No active warehouses found in your branch scope.'
                    : "Lowest-stocked warehouse: {$rows[0]['wh_name']} ({$rows[0]['total_units']} total units).",
                'columns'     => ['Warehouse', 'Branch', 'Total Units', 'Low-Stock SKUs'],
                'rows'        => array_map(fn($r) => [
                    $r['wh_name'],
                    $r['branch_name'],
                    number_format((float)$r['total_units'], 2),
                    (string)(int)$r['low_skus'],
                ], $rows),
            ];
        }

        // 4. Slow-moving products (requires reports.view or inventory.manage)
        if (str_contains($lower, 'slow') || str_contains($lower, 'dead stock')) {
            if (!$hasPerm('reports.view') && !$hasPerm('inventory.manage')) {
                throw new RuntimeException('Access denied: requires reports.view or inventory.manage permission.');
            }
            $st = $pdo->prepare("
                SELECT p.name, p.sku, p.stock_qty,
                       COALESCE((
                           SELECT SUM(si.qty) FROM sale_items si
                           JOIN sales s ON s.id = si.sale_id
                           WHERE si.product_id = p.id AND s.tenant_id = p.tenant_id
                             AND s.status <> 'voided' AND s.sale_date >= DATE_SUB(NOW(), INTERVAL 30 DAY)
                       ), 0) AS sold_30d
                FROM products p
                WHERE p.tenant_id = ? AND p.is_active = 1 AND p.stock_qty > 0
                ORDER BY sold_30d ASC, p.stock_qty DESC
                LIMIT 10
            ");
            $st->execute([$tenantId]);
            $rows = $st->fetchAll();

            return [
                'intent'      => 'slow_moving_products',
                'data_source' => 'historical_fact',
                'summary'     => 'Top ' . count($rows) . ' slowest-moving stocked items over the last 30 days.',
                'columns'     => ['Product', 'SKU', 'On Hand', 'Sold (30d)'],
                'rows'        => array_map(fn($r) => [
                    $r['name'],
                    $r['sku'] ?: '—',
                    number_format((float)$r['stock_qty'], 2),
                    number_format((float)$r['sold_30d'], 2),
                ], $rows),
            ];
        }

        // Financial / Executive reports strictly require reports.view
        if (!$hasPerm('reports.view')) {
            throw new RuntimeException('Access denied: financial analytics require the reports.view permission.');
        }

        // 5. Highest gross-profit products
        if (str_contains($lower, 'profit') || str_contains($lower, 'margin')) {
            $sql = "
                SELECT p.name, COALESCE(SUM(si.qty), 0) AS units_sold,
                       COALESCE(SUM(si.line_total), 0) AS revenue,
                       COALESCE(SUM(si.line_total - (si.qty * p.cost_price)), 0) AS est_profit
                FROM sale_items si
                JOIN sales s ON s.id = si.sale_id
                JOIN products p ON p.id = si.product_id
                WHERE s.tenant_id = ? AND s.status <> 'voided'
                  AND s.sale_date >= DATE_SUB(NOW(), INTERVAL 30 DAY)
            ";
            $params = [$tenantId];
            if ($pinnedBranchId) {
                $sql .= " AND s.branch_id = ?";
                $params[] = $pinnedBranchId;
            }
            $sql .= " GROUP BY p.id, p.name ORDER BY est_profit DESC LIMIT 10";
            $st = $pdo->prepare($sql);
            $st->execute($params);
            $rows = $st->fetchAll();

            return [
                'intent'      => 'top_gross_profit_products',
                'data_source' => 'historical_fact',
                'summary'     => empty($rows)
                    ? 'No sales recorded in the last 30 days for profit ranking.'
                    : "Highest gross-profit item (30d): {$rows[0]['name']} (" . number_format((float)$rows[0]['est_profit'], 2) . ").",
                'columns'     => ['Product', 'Units Sold (30d)', 'Revenue', 'Est. Gross Profit'],
                'rows'        => array_map(fn($r) => [
                    $r['name'],
                    number_format((float)$r['units_sold'], 2),
                    number_format((float)$r['revenue'], 2),
                    number_format((float)$r['est_profit'], 2),
                ], $rows),
            ];
        }

        // 6. Best performing branch (branch-pinned staff only see their own branch!)
        if (str_contains($lower, 'branch')) {
            $sql = "
                SELECT b.name, COUNT(s.id) AS sale_count, COALESCE(SUM(s.net_amount), 0) AS revenue
                FROM branches b
                LEFT JOIN sales s ON s.branch_id = b.id AND s.tenant_id = b.tenant_id
                    AND s.status <> 'voided' AND s.sale_date >= DATE_SUB(NOW(), INTERVAL 30 DAY)
                WHERE b.tenant_id = ? AND b.is_active = 1
            ";
            $params = [$tenantId];
            if ($pinnedBranchId) {
                $sql .= " AND b.id = ?";
                $params[] = $pinnedBranchId;
            }
            $sql .= " GROUP BY b.id, b.name ORDER BY revenue DESC";
            $st = $pdo->prepare($sql);
            $st->execute($params);
            $rows = $st->fetchAll();

            return [
                'intent'      => 'branch_performance',
                'data_source' => 'historical_fact',
                'summary'     => empty($rows)
                    ? 'No active branches found.'
                    : ($pinnedBranchId ? "Your assigned branch ({$rows[0]['name']}) 30-day revenue: " : "Top performing branch (30d): {$rows[0]['name']} — ") . number_format((float)$rows[0]['revenue'], 2) . '.',
                'columns'     => ['Branch', 'Invoices (30d)', 'Net Revenue (30d)'],
                'rows'        => array_map(fn($r) => [
                    $r['name'],
                    (string)(int)$r['sale_count'],
                    number_format((float)$r['revenue'], 2),
                ], $rows),
            ];
        }

        // 7. Default: Monthly sales & revenue change vs last month
        $branchSql = $pinnedBranchId ? " AND branch_id = " . (int)$pinnedBranchId : "";
        $curSt = $pdo->prepare("
            SELECT COUNT(*) AS cnt, COALESCE(SUM(net_amount), 0) AS rev
            FROM sales
            WHERE tenant_id = ? AND status <> 'voided'
              AND DATE_FORMAT(sale_date, '%Y-%m') = DATE_FORMAT(CURDATE(), '%Y-%m')
              {$branchSql}
        ");
        $curSt->execute([$tenantId]);
        $cur = $curSt->fetch();

        $prevSt = $pdo->prepare("
            SELECT COUNT(*) AS cnt, COALESCE(SUM(net_amount), 0) AS rev
            FROM sales
            WHERE tenant_id = ? AND status <> 'voided'
              AND DATE_FORMAT(sale_date, '%Y-%m') = DATE_FORMAT(DATE_SUB(CURDATE(), INTERVAL 1 MONTH), '%Y-%m')
              {$branchSql}
        ");
        $prevSt->execute([$tenantId]);
        $prev = $prevSt->fetch();

        $curRev = (float)($cur['rev'] ?? 0);
        $prevRev = (float)($prev['rev'] ?? 0);
        $deltaPct = $prevRev > 0 ? round((($curRev - $prevRev) / $prevRev) * 100, 1) : null;

        return [
            'intent'      => 'sales_monthly_comparison',
            'data_source' => 'historical_fact',
            'summary'     => 'This month revenue: ' . number_format($curRev, 2)
                . ' (' . (int)$cur['cnt'] . ' sales) vs last month: ' . number_format($prevRev, 2)
                . ($deltaPct !== null ? " ({$deltaPct}% MoM)." : '.'),
            'columns'     => ['Period', 'Invoices', 'Net Revenue'],
            'rows'        => [
                ['Current Month (' . date('M Y') . ')', (string)(int)$cur['cnt'], number_format($curRev, 2)],
                ['Last Month (' . date('M Y', strtotime('first day of last month')) . ')', (string)(int)$prev['cnt'], number_format($prevRev, 2)],
            ],
        ];
    }
}
