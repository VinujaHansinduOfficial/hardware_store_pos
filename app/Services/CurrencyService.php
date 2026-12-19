<?php
namespace App\Services;

use App\Core\Money;
use PDO;
use RuntimeException;

/**
 * Multi-Currency & Exchange Rate Conversion Service (exact integer-cent math).
 * Exchange rate represents how many BASE currency units equal 1 unit of the target currency
 * (e.g. Base = LKR -> USD exchange_rate = 300.000000 means 1 USD = 300 LKR).
 */
class CurrencyService
{
    public static function listCurrencies(PDO $pdo, int $tenantId): array
    {
        $st = $pdo->prepare("SELECT * FROM currencies WHERE tenant_id = ? ORDER BY is_base DESC, code ASC");
        $st->execute([$tenantId]);
        return $st->fetchAll();
    }

    public static function upsertCurrency(
        PDO $pdo,
        int $tenantId,
        string $code,
        string $name,
        string $symbol,
        float $exchangeRate,
        bool $isActive = true
    ): void {
        $code = strtoupper(trim($code));
        $name = trim($name);
        $symbol = trim($symbol);
        if (!preg_match('/^[A-Z]{3}$/', $code) || $name === '' || $symbol === '' || $exchangeRate <= 0) {
            throw new RuntimeException('Provide a valid 3-letter ISO currency code, name, symbol, and positive exchange rate.');
        }

        $pdo->prepare("
            INSERT INTO currencies (tenant_id, code, name, symbol, exchange_rate, is_base, is_active)
            VALUES (?, ?, ?, ?, ?, 0, ?)
            ON DUPLICATE KEY UPDATE
                name = VALUES(name),
                symbol = VALUES(symbol),
                exchange_rate = IF(is_base = 1, 1.000000, VALUES(exchange_rate)),
                is_active = VALUES(is_active)
        ")->execute([$tenantId, $code, $name, $symbol, $exchangeRate, $isActive ? 1 : 0]);
    }

    public static function getRate(PDO $pdo, int $tenantId, string $code): float
    {
        $st = $pdo->prepare("SELECT exchange_rate FROM currencies WHERE tenant_id = ? AND code = ? AND is_active = 1 LIMIT 1");
        $st->execute([$tenantId, strtoupper(trim($code))]);
        $rate = $st->fetchColumn();
        if ($rate === false || (float)$rate <= 0) {
            throw new RuntimeException("Active currency '{$code}' not found.");
        }
        return (float)$rate;
    }

    /**
     * Converts an integer-cent amount from one configured currency to another using exact base-unit pivot.
     */
    public static function convertCents(PDO $pdo, int $tenantId, int $amountCents, string $fromCode, string $toCode): int
    {
        $fromCode = strtoupper(trim($fromCode));
        $toCode   = strtoupper(trim($toCode));
        if ($fromCode === $toCode) {
            return $amountCents;
        }
        $fromRate = self::getRate($pdo, $tenantId, $fromCode); // base units per 1 fromCode
        $toRate   = self::getRate($pdo, $tenantId, $toCode);   // base units per 1 toCode
        return (int)round($amountCents * ($fromRate / $toRate));
    }
}
