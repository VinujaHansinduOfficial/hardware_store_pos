<?php
declare(strict_types=1);

namespace Tests;

use App\Core\Money;

class MoneyTest extends TestBase
{
    public function testAvoidsFloatingPointDrift(): void
    {
        $a = Money::toCents(0.1);
        $b = Money::toCents(0.2);
        $sum = Money::add($a, $b);

        $this->assertSame(30, $sum);
        $this->assertSame('0.30', Money::formatDecimal($sum));
        $this->assertSame(0.3, Money::fromCents($sum));
    }

    public function testQuantityMultiplicationAndPercent(): void
    {
        // 3.5 meters at Rs. 199.99 = 699.965 -> 699.97 (69997 cents)
        $gross = Money::mulQty(Money::toCents(199.99), 3.5);
        $this->assertSame(69997, $gross);

        // 15% VAT on Rs. 1000.00 = Rs. 150.00 (15000 cents)
        $tax = Money::applyPercent(Money::toCents(1000.00), 15.0);
        $this->assertSame(15000, $tax);
    }
}
