<?php
declare(strict_types=1);

namespace Tests;

use App\Core\Money;
use App\Services\AccountingService;
use App\Services\CurrencyService;
use App\Services\WebhookService;
use RuntimeException;

class Phase5EnterpriseErpTest extends TestBase
{
    protected function setUp(): void
    {
        $this->pdo()->beginTransaction();
    }

    protected function tearDown(): void
    {
        if ($this->pdo()->inTransaction()) {
            $this->pdo()->rollBack();
        }
    }

    public function testDoubleEntryJournalRejectsUnbalancedAndComputesBalancedTrialBalanceAndReversal(): void
    {
        $pdo = $this->pdo();
        $cashAcct = AccountingService::accountIdByCode($pdo, 1, '1000');
        $revAcct  = AccountingService::accountIdByCode($pdo, 1, '4000');

        // 1. Unbalanced entry MUST be rejected
        $rejected = false;
        try {
            AccountingService::postJournal($pdo, 1, date('Y-m-d'), 'Broken Journal', [
                ['account_id' => $cashAcct, 'debit' => 5000.00],
                ['account_id' => $revAcct,  'credit' => 4500.00],
            ], 1);
        } catch (RuntimeException $e) {
            $rejected = str_contains($e->getMessage(), 'unbalanced');
        }
        $this->assertTrue($rejected, 'Unbalanced journal entry must be rejected.');

        // 2. Post balanced POS sale journal (Cash 8,000 + Card 3,500 = 11,500; Tax 1,500 -> Revenue 10,000; COGS 6,200)
        $je = AccountingService::postSaleJournal($pdo, 1, 9991, 8000.00, 3500.00, 0.00, 1500.00, 6200.00, 1, null);
        // Total debits = 8,000 + 3,500 + 6,200 = 17,700
        $this->assertSame(Money::toCents(17700.00), $je['debit_cents']);
        $this->assertSame($je['debit_cents'], $je['credit_cents']);

        // 3. Trial balance must remain strictly balanced
        $tb = AccountingService::getTrialBalance($pdo, 1, date('Y-m-d'), date('Y-m-d'));
        $this->assertTrue($tb['is_balanced']);
        $this->assertSame($tb['total_debit_cents'], $tb['total_credit_cents']);

        // 4. Immutable reversal posts exact mirror entry and prevents reversing twice
        $rev = AccountingService::reverseJournal($pdo, 1, $je['entry_id'], 'Voided invoice', 1);
        $this->assertSame($je['debit_cents'], $rev['debit_cents']);

        $doubleRevBlocked = false;
        try {
            AccountingService::reverseJournal($pdo, 1, $je['entry_id'], 'Duplicate reversal', 1);
        } catch (RuntimeException $e) {
            $doubleRevBlocked = str_contains($e->getMessage(), 'already been reversed');
        }
        $this->assertTrue($doubleRevBlocked, 'Journal entry must not be reversed twice.');
    }

    public function testMultiCurrencyIntegerCentConversion(): void
    {
        $pdo = $this->pdo();
        CurrencyService::upsertCurrency($pdo, 1, 'USD', 'US Dollar', '$', 300.000000, true);
        CurrencyService::upsertCurrency($pdo, 1, 'EUR', 'Euro', '€', 330.000000, true);

        // $10.00 USD -> LKR 3,000.00
        $lkrCents = CurrencyService::convertCents($pdo, 1, Money::toCents(10.00), 'USD', 'LKR');
        $this->assertSame(Money::toCents(3000.00), $lkrCents);

        // €10.00 EUR (3,300 LKR) -> $11.00 USD
        $usdCents = CurrencyService::convertCents($pdo, 1, Money::toCents(10.00), 'EUR', 'USD');
        $this->assertSame(Money::toCents(11.00), $usdCents);
    }

    public function testSignedErpWebhooksDispatchAndConstantTimeHmacVerification(): void
    {
        $pdo = $this->pdo();

        // Non-HTTPS URL must be rejected
        $httpBlocked = false;
        try {
            WebhookService::subscribe($pdo, 1, 'Insecure Hook', 'http://insecure.example.com/hook', ['sale.completed'], 1);
        } catch (RuntimeException $e) {
            $httpBlocked = true;
        }
        $this->assertTrue($httpBlocked, 'Non-HTTPS webhook URL must be rejected.');

        // Register valid HTTPS ERP webhook
        $sub = WebhookService::subscribe($pdo, 1, 'Xero Bridge', 'https://erp.example.com/webhooks/hwpos', ['sale.completed', 'journal.posted'], 1);
        $this->assertTrue(str_starts_with($sub['secret_key'], 'whsec_'));

        $queued = WebhookService::dispatchEvent($pdo, 1, 'sale.completed', ['sale_id' => 42, 'net_amount' => '15000.00']);
        $this->assertTrue($queued >= 1);

        $st = $pdo->prepare("SELECT payload_json, signature FROM webhook_deliveries WHERE subscription_id = ? ORDER BY id DESC LIMIT 1");
        $st->execute([$sub['id']]);
        $row = $st->fetch();
        $this->assertTrue(WebhookService::verifySignature((string)$row['payload_json'], $sub['secret_key'], (string)$row['signature']));
        $this->assertTrue(!WebhookService::verifySignature((string)$row['payload_json'] . ' ', $sub['secret_key'], (string)$row['signature']));
    }
}
