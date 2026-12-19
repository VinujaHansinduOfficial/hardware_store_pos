<?php
namespace App\Services;

use PDO;
use RuntimeException;

/**
 * Statistical Time-Series Demand Forecasting & Traceable AI Purchase Recommendations.
 *
 * Evaluates three candidate forecasting models using out-of-sample walk-forward validation:
 *   1. Simple Moving Average (SMA-7)
 *   2. Double Exponential Smoothing (Holt's Linear Trend)
 *   3. Day-of-Week Seasonally Adjusted Exponential Smoothing
 *
 * Selects the model with lowest validation MAE, computes 80% prediction intervals from
 * validation residual standard deviation, and explicitly downgrades confidence when
 * insufficient historical sales days exist (never presenting uncertain forecasts as facts).
 */
class DemandForecastService
{
    /**
     * Extracts clean daily sales quantity series (trailing $lookbackDays days) for a product.
     *
     * @return array{dates: string[], values: float[], active_days: int}
     */
    public static function extractDailySeries(
        PDO $pdo,
        int $tenantId,
        int $productId,
        int $lookbackDays = 90,
        ?int $branchId = null
    ): array {
        $lookbackDays = max(14, min(365, $lookbackDays));
        $startDate = date('Y-m-d', strtotime('-' . ($lookbackDays - 1) . ' days'));

        $sql = "
            SELECT DATE(s.sale_date) AS d, COALESCE(SUM(si.qty), 0) AS qty
            FROM sale_items si
            JOIN sales s ON s.id = si.sale_id
            WHERE s.tenant_id = ? AND si.product_id = ?
              AND s.status <> 'voided'
              AND DATE(s.sale_date) >= ?
        ";
        $params = [$tenantId, $productId, $startDate];
        if ($branchId && $branchId > 0) {
            $sql .= " AND s.branch_id = ?";
            $params[] = $branchId;
        }
        $sql .= " GROUP BY DATE(s.sale_date) ORDER BY d ASC";

        $st = $pdo->prepare($sql);
        $st->execute($params);
        $byDate = [];
        foreach ($st->fetchAll() as $r) {
            $byDate[(string)$r['d']] = max(0.0, (float)$r['qty']);
        }

        $dates = [];
        $values = [];
        $activeDays = 0;
        for ($i = $lookbackDays - 1; $i >= 0; $i--) {
            $d = date('Y-m-d', strtotime("-{$i} days"));
            $v = $byDate[$d] ?? 0.0;
            if ($v > 0) $activeDays++;
            $dates[] = $d;
            $values[] = $v;
        }

        // Mild outlier capping (Winsorize above mean + 3*std only when >= 14 active days)
        if ($activeDays >= 14) {
            $mean = array_sum($values) / count($values);
            $var = 0.0;
            foreach ($values as $v) $var += ($v - $mean) ** 2;
            $std = sqrt($var / count($values));
            $cap = $mean + 3.0 * $std;
            if ($cap > 0) {
                foreach ($values as $idx => $v) {
                    if ($v > $cap) $values[$idx] = round($cap, 2);
                }
            }
        }

        return ['dates' => $dates, 'values' => $values, 'active_days' => $activeDays];
    }

    /**
     * Runs walk-forward evaluation across candidate models and forecasts the next $horizonDays.
     */
    public static function forecastProduct(
        PDO $pdo,
        int $tenantId,
        int $productId,
        int $horizonDays = 14,
        ?int $branchId = null,
        bool $persist = true
    ): array {
        $horizonDays = max(1, min(90, $horizonDays));
        $pSt = $pdo->prepare("SELECT id, name, sku, stock_qty, reorder_level, cost_price FROM products WHERE id = ? AND tenant_id = ? LIMIT 1");
        $pSt->execute([$productId, $tenantId]);
        $prod = $pSt->fetch();
        if (!$prod) {
            throw new RuntimeException("Product #{$productId} not found.");
        }

        $series = self::extractDailySeries($pdo, $tenantId, $productId, 90, $branchId);
        $vals = $series['values'];
        $n = count($vals);
        $activeDays = $series['active_days'];

        // Candidate model evaluators (one-step-ahead walk-forward on last 21 days)
        $evalStart = max(14, $n - 21);

        $models = [
            'SMA-7'                 => self::evaluateSma($vals, 7, $evalStart),
            'Holt-Linear-ES'        => self::evaluateHolt($vals, 0.30, 0.10, $evalStart),
            'Seasonal-DOW-ES'       => self::evaluateDowSeasonal($vals, 0.25, $evalStart),
        ];

        // Select best model by lowest MAE
        $bestName = 'SMA-7';
        $best = $models['SMA-7'];
        foreach ($models as $name => $res) {
            if ($res['mae'] < $best['mae']) {
                $bestName = $name;
                $best = $res;
            }
        }

        // Generate horizon forecast using winning model's daily rate/profile
        $dailyForecasts = [];
        for ($h = 1; $h <= $horizonDays; $h++) {
            $dow = (int)date('w', strtotime("+{$h} days"));
            if ($bestName === 'Holt-Linear-ES') {
                $f = max(0.0, $best['level'] + ($best['trend'] * min($h, 14)));
            } elseif ($bestName === 'Seasonal-DOW-ES') {
                $f = max(0.0, $best['level'] * ($best['dow_factors'][$dow] ?? 1.0));
            } else {
                $f = max(0.0, $best['level']);
            }
            $dailyForecasts[] = round($f, 2);
        }

        $predictedTotal = round(array_sum($dailyForecasts), 2);
        // 80% prediction interval using z = 1.2816 * residual_std * sqrt(horizon)
        $margin = 1.2816 * $best['residual_std'] * sqrt($horizonDays);
        $lowerBound = round(max(0.0, $predictedTotal - $margin), 2);
        $upperBound = round($predictedTotal + $margin, 2);

        // Confidence tier (never claim high confidence with sparse history or high MAPE)
        $confidence = 'low';
        if ($activeDays >= 25 && ($best['mape'] === null || $best['mape'] <= 35.0)) {
            $confidence = 'high';
        } elseif ($activeDays >= 10 && ($best['mape'] === null || $best['mape'] <= 60.0)) {
            $confidence = 'medium';
        }

        // Recommended reorder qty = max(0, upper_bound_or_predicted + safety_buffer - current_stock)
        $currentStock = (float)$prod['stock_qty'];
        $reorderLevel = (float)$prod['reorder_level'];
        $targetStock = max($reorderLevel, $predictedTotal + ($margin * 0.5));
        $recommendedReorder = round(max(0.0, $targetStock - $currentStock), 2);

        if ($persist) {
            $pdo->prepare("
                INSERT INTO demand_forecasts
                    (tenant_id, branch_id, product_id, horizon_days, predicted_qty, lower_bound, upper_bound,
                     recommended_reorder_qty, model_name, mae, mape, confidence_level, history_days_used)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
            ")->execute([
                $tenantId,
                $branchId,
                $productId,
                $horizonDays,
                $predictedTotal,
                $lowerBound,
                $upperBound,
                $recommendedReorder,
                $bestName,
                round($best['mae'], 4),
                $best['mape'] !== null ? round($best['mape'], 2) : null,
                $confidence,
                $activeDays,
            ]);
        }

        return [
            'product_id'              => (int)$prod['id'],
            'product_name'            => (string)$prod['name'],
            'sku'                     => (string)($prod['sku'] ?? ''),
            'current_stock'           => $currentStock,
            'reorder_level'           => $reorderLevel,
            'horizon_days'            => $horizonDays,
            'predicted_qty'           => $predictedTotal,
            'lower_bound'             => $lowerBound,
            'upper_bound'             => $upperBound,
            'recommended_reorder_qty' => $recommendedReorder,
            'model_name'              => $bestName,
            'mae'                     => round($best['mae'], 4),
            'mape'                    => $best['mape'] !== null ? round($best['mape'], 2) : null,
            'confidence_level'        => $confidence,
            'history_days_used'       => $activeDays,
            'daily_forecast'          => $dailyForecasts,
            'historical_dates'        => array_slice($series['dates'], -30),
            'historical_values'       => array_slice($vals, -30),
            'warning'                 => $confidence === 'low'
                ? 'Limited sales history (' . $activeDays . ' active day(s)); treat as directional estimate only.'
                : null,
        ];
    }

    /**
     * Generates traceable AI Purchase Recommendations across active catalog:
     * identifies stockout risk, rising demand, slow movers, overstock, and best historical supplier.
     */
    public static function getPurchaseRecommendations(
        PDO $pdo,
        int $tenantId,
        int $horizonDays = 14,
        ?int $branchId = null,
        int $limit = 40
    ): array {
        $pSt = $pdo->prepare("
            SELECT p.id, p.name, p.sku, p.stock_qty, p.reorder_level, p.max_stock_level, p.cost_price,
                   p.supplier_id, s.name AS default_supplier_name
            FROM products p
            LEFT JOIN suppliers s ON s.id = p.supplier_id
            WHERE p.tenant_id = ? AND p.is_active = 1
            ORDER BY (p.stock_qty <= p.reorder_level) DESC, p.stock_qty ASC
            LIMIT ?
        ");
        $pSt->bindValue(1, $tenantId, PDO::PARAM_INT);
        $pSt->bindValue(2, $limit, PDO::PARAM_INT);
        $pSt->execute();
        $products = $pSt->fetchAll();

        $recs = [];
        foreach ($products as $p) {
            $pid = (int)$p['id'];
            $fc = self::forecastProduct($pdo, $tenantId, $pid, $horizonDays, $branchId, false);

            $stock = (float)$p['stock_qty'];
            $pred = (float)$fc['predicted_qty'];
            $dailyRate = $horizonDays > 0 ? ($pred / $horizonDays) : 0.0;
            $daysOfCover = $dailyRate > 0.001 ? round($stock / $dailyRate, 1) : 999.0;

            // Classify inventory health
            $signal = 'healthy';
            if ($stock <= (float)$p['reorder_level'] || $daysOfCover <= ($horizonDays * 0.5)) {
                $signal = 'stockout_risk';
            } elseif ($fc['recommended_reorder_qty'] > 0) {
                $signal = 'reorder_soon';
            } elseif ($fc['history_days_used'] <= 1 && $stock > max(10.0, (float)$p['reorder_level'] * 2)) {
                $signal = 'slow_moving';
            } elseif (!empty($p['max_stock_level']) && $stock > (float)$p['max_stock_level']) {
                $signal = 'overstocked';
            }

            // Look up best historical/catalog supplier price
            $bestSup = self::findBestSupplier($pdo, $tenantId, $pid, $p['supplier_id'] ? (int)$p['supplier_id'] : null, (string)($p['default_supplier_name'] ?? ''), (float)$p['cost_price']);

            $recs[] = [
                'product_id'              => $pid,
                'product_name'            => (string)$p['name'],
                'sku'                     => (string)($p['sku'] ?? ''),
                'current_stock'           => $stock,
                'reorder_level'           => (float)$p['reorder_level'],
                'predicted_qty'           => $pred,
                'lower_bound'             => $fc['lower_bound'],
                'upper_bound'             => $fc['upper_bound'],
                'days_of_cover'           => $daysOfCover,
                'recommended_reorder_qty' => $fc['recommended_reorder_qty'],
                'signal'                  => $signal,
                'model_name'              => $fc['model_name'],
                'confidence_level'        => $fc['confidence_level'],
                'supplier_id'             => $bestSup['supplier_id'],
                'supplier_name'           => $bestSup['supplier_name'],
                'estimated_unit_cost'     => $bestSup['unit_cost'],
            ];
        }

        return $recs;
    }

    private static function findBestSupplier(PDO $pdo, int $tenantId, int $productId, ?int $defaultSupId, string $defaultSupName, float $defaultCost): array
    {
        // Prefer lowest valid supplier catalog quote
        $q = $pdo->prepare("
            SELECT sc.supplier_id, s.name AS supplier_name, sc.quoted_price
            FROM supplier_catalog_prices sc
            JOIN suppliers s ON s.id = sc.supplier_id
            WHERE sc.tenant_id = ? AND sc.product_id = ?
              AND (sc.valid_until IS NULL OR sc.valid_until >= CURDATE())
            ORDER BY sc.quoted_price ASC
            LIMIT 1
        ");
        $q->execute([$tenantId, $productId]);
        $row = $q->fetch();
        if ($row) {
            return [
                'supplier_id'   => (int)$row['supplier_id'],
                'supplier_name' => (string)$row['supplier_name'],
                'unit_cost'     => (float)$row['quoted_price'],
            ];
        }

        // Fallback to most recent purchase history
        $h = $pdo->prepare("
            SELECT p.supplier_id, s.name AS supplier_name, pi.unit_cost
            FROM purchase_items pi
            JOIN purchases p ON p.id = pi.purchase_id
            JOIN suppliers s ON s.id = p.supplier_id
            WHERE p.tenant_id = ? AND pi.product_id = ?
            ORDER BY p.purchase_date DESC, p.id DESC
            LIMIT 1
        ");
        $h->execute([$tenantId, $productId]);
        $hist = $h->fetch();
        if ($hist) {
            return [
                'supplier_id'   => (int)$hist['supplier_id'],
                'supplier_name' => (string)$hist['supplier_name'],
                'unit_cost'     => (float)$hist['unit_cost'],
            ];
        }

        return [
            'supplier_id'   => $defaultSupId,
            'supplier_name' => $defaultSupName ?: 'Unassigned',
            'unit_cost'     => $defaultCost,
        ];
    }

    private static function evaluateSma(array $vals, int $window, int $evalStart): array
    {
        $n = count($vals);
        $errors = [];
        $pctErrors = [];
        for ($t = $evalStart; $t < $n; $t++) {
            $slice = array_slice($vals, max(0, $t - $window), $window);
            $pred = count($slice) > 0 ? array_sum($slice) / count($slice) : 0.0;
            $err = $vals[$t] - $pred;
            $errors[] = $err;
            if ($vals[$t] > 0) $pctErrors[] = abs($err) / $vals[$t] * 100.0;
        }
        $tail = array_slice($vals, -$window);
        $level = count($tail) > 0 ? array_sum($tail) / count($tail) : 0.0;
        return self::summarizeErrors($errors, $pctErrors, ['level' => $level, 'trend' => 0.0]);
    }

    private static function evaluateHolt(array $vals, float $alpha, float $beta, int $evalStart): array
    {
        $n = count($vals);
        $level = $vals[0] ?? 0.0;
        $trend = ($n > 1) ? (($vals[1] - $vals[0]) * 0.25) : 0.0;
        $errors = [];
        $pctErrors = [];

        for ($t = 1; $t < $n; $t++) {
            $pred = max(0.0, $level + $trend);
            if ($t >= $evalStart) {
                $err = $vals[$t] - $pred;
                $errors[] = $err;
                if ($vals[$t] > 0) $pctErrors[] = abs($err) / $vals[$t] * 100.0;
            }
            $prevLevel = $level;
            $level = $alpha * $vals[$t] + (1.0 - $alpha) * ($level + $trend);
            $trend = $beta * ($level - $prevLevel) + (1.0 - $beta) * $trend;
            // Damp trend to avoid runaway extrapolation on noisy hardware demand
            $trend = max(-$level * 0.15, min($level * 0.15, $trend));
        }

        return self::summarizeErrors($errors, $pctErrors, ['level' => max(0.0, $level), 'trend' => $trend]);
    }

    private static function evaluateDowSeasonal(array $vals, float $alpha, int $evalStart): array
    {
        $n = count($vals);
        $dowBuckets = array_fill(0, 7, []);
        foreach ($vals as $idx => $v) {
            $dowBuckets[$idx % 7][] = $v;
        }
        $overallMean = $n > 0 ? array_sum($vals) / $n : 0.0;
        $dowFactors = [];
        for ($d = 0; $d < 7; $d++) {
            $bMean = count($dowBuckets[$d]) > 0 ? array_sum($dowBuckets[$d]) / count($dowBuckets[$d]) : 0.0;
            $factor = ($overallMean > 0.001) ? ($bMean / $overallMean) : 1.0;
            $dowFactors[$d] = max(0.4, min(2.0, $factor));
        }

        $level = $overallMean;
        $errors = [];
        $pctErrors = [];
        for ($t = 0; $t < $n; $t++) {
            $f = $dowFactors[$t % 7];
            $pred = max(0.0, $level * $f);
            if ($t >= $evalStart) {
                $err = $vals[$t] - $pred;
                $errors[] = $err;
                if ($vals[$t] > 0) $pctErrors[] = abs($err) / $vals[$t] * 100.0;
            }
            $deseasonalized = $f > 0 ? ($vals[$t] / $f) : $vals[$t];
            $level = $alpha * $deseasonalized + (1.0 - $alpha) * $level;
        }

        return self::summarizeErrors($errors, $pctErrors, ['level' => max(0.0, $level), 'dow_factors' => $dowFactors]);
    }

    private static function summarizeErrors(array $errors, array $pctErrors, array $extra): array
    {
        $cnt = count($errors);
        $mae = 0.0;
        $sqSum = 0.0;
        foreach ($errors as $e) {
            $mae += abs($e);
            $sqSum += ($e * $e);
        }
        $mae = $cnt > 0 ? ($mae / $cnt) : 0.0;
        $std = $cnt > 1 ? sqrt($sqSum / ($cnt - 1)) : $mae;
        $mape = count($pctErrors) > 0 ? (array_sum($pctErrors) / count($pctErrors)) : null;

        return array_merge($extra, [
            'mae'          => $mae,
            'mape'         => $mape,
            'residual_std' => $std,
        ]);
    }
}
