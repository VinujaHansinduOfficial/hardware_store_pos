<?php
namespace App\Services;

use App\Core\Money;
use App\Core\TenantScope;
use PDO;
use RuntimeException;

/**
 * Double-Entry General Ledger & Trial Balance Service.
 *
 * Accounting Invariants:
 *  - Every posted journal entry enforces exact SUM(debit_cents) === SUM(credit_cents) > 0.
 *  - Posted journal entries are immutable; corrections use reverseJournal() with a mirror entry.
 *  - All monetary math uses integer cents (App\Core\Money) to prevent floating-point drift.
 */
class AccountingService
{
    public const DEFAULT_ACCOUNTS = [
        ['1000', 'Cash on Hand',            'asset'],
        ['1010', 'Bank & Card Clearing',    'asset'],
        ['1100', 'Accounts Receivable',     'asset'],
        ['1200', 'Inventory Asset',         'asset'],
        ['2000', 'Accounts Payable',        'liability'],
        ['2100', 'Sales Tax / VAT Payable', 'liability'],
        ['3000', 'Owner Equity',            'equity'],
        ['4000', 'Hardware Sales Revenue',  'revenue'],
        ['5000', 'Cost of Goods Sold',      'expense'],
        ['6000', 'Operating Expenses',      'expense'],
    ];

    public static function ensureTenantChart(PDO $pdo, int $tenantId): void
    {
        $ins = $pdo->prepare("
            INSERT IGNORE INTO chart_of_accounts (tenant_id, code, name, account_type, is_system, is_active)
            VALUES (?, ?, ?, ?, 1, 1)
        ");
        foreach (self::DEFAULT_ACCOUNTS as [$code, $name, $type]) {
            $ins->execute([$tenantId, $code, $name, $type]);
        }
    }

    public static function createAccount(PDO $pdo, int $tenantId, string $code, string $name, string $type): int
    {
        $code = strtoupper(trim($code));
        $name = trim($name);
        if ($code === '' || $name === '' || !in_array($type, ['asset', 'liability', 'equity', 'revenue', 'expense'], true)) {
            throw new RuntimeException('Account code, name, and valid account type are required.');
        }
        $pdo->prepare("
            INSERT INTO chart_of_accounts (tenant_id, code, name, account_type, is_system, is_active)
            VALUES (?, ?, ?, ?, 0, 1)
        ")->execute([$tenantId, $code, $name, $type]);
        return (int)$pdo->lastInsertId();
    }

    public static function accountIdByCode(PDO $pdo, int $tenantId, string $code): int
    {
        self::ensureTenantChart($pdo, $tenantId);
        $st = $pdo->prepare("SELECT id FROM chart_of_accounts WHERE tenant_id = ? AND code = ? AND is_active = 1 LIMIT 1");
        $st->execute([$tenantId, $code]);
        $id = (int)$st->fetchColumn();
        if ($id <= 0) {
            throw new RuntimeException("Chart of Accounts code '{$code}' not found for tenant.");
        }
        return $id;
    }

    /**
     * Posts an immutable balanced double-entry journal.
     *
     * @param array<int, array{account_id:int, debit?:float, credit?:float, memo?:string}> $lines
     */
    public static function postJournal(
        PDO $pdo,
        int $tenantId,
        string $entryDate,
        string $description,
        array $lines,
        ?int $userId = null,
        ?string $refType = null,
        ?int $refId = null,
        ?int $branchId = null,
        ?int $reversedEntryId = null
    ): array {
        $description = trim($description);
        if ($description === '') {
            throw new RuntimeException('Journal description is required.');
        }
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $entryDate)) {
            $entryDate = date('Y-m-d');
        }

        $cleanLines = [];
        $totalDebitCents = 0;
        $totalCreditCents = 0;

        foreach ($lines as $ln) {
            $acctId = (int)($ln['account_id'] ?? 0);
            $dCents = max(0, Money::toCents((float)($ln['debit'] ?? 0)));
            $cCents = max(0, Money::toCents((float)($ln['credit'] ?? 0)));
            if ($acctId <= 0 || ($dCents === 0 && $cCents === 0)) {
                continue;
            }
            if ($dCents > 0 && $cCents > 0) {
                throw new RuntimeException('A single journal line cannot carry both debit and credit amounts.');
            }
            TenantScope::assertOwns($pdo, 'chart_of_accounts', $acctId, $tenantId);
            $totalDebitCents += $dCents;
            $totalCreditCents += $cCents;
            $cleanLines[] = [
                'account_id' => $acctId,
                'debit'      => $dCents,
                'credit'     => $cCents,
                'memo'       => trim((string)($ln['memo'] ?? '')) ?: null,
            ];
        }

        if (count($cleanLines) < 2 || $totalDebitCents <= 0) {
            throw new RuntimeException('A journal entry requires at least two non-zero lines.');
        }
        if ($totalDebitCents !== $totalCreditCents) {
            throw new RuntimeException(
                'Journal entry is unbalanced: Debits (' . Money::formatDecimal($totalDebitCents)
                . ') must equal Credits (' . Money::formatDecimal($totalCreditCents) . ').'
            );
        }

        $next = (int)$pdo->query("SELECT COALESCE(MAX(id), 0) + 1 FROM journal_entries")->fetchColumn();
        $entryNo = 'JE-' . date('Ymd') . '-' . str_pad((string)$next, 4, '0', STR_PAD_LEFT);

        $startedTx = !$pdo->inTransaction();
        if ($startedTx) $pdo->beginTransaction();
        try {
            $pdo->prepare("
                INSERT INTO journal_entries
                    (tenant_id, branch_id, entry_number, entry_date, reference_type, reference_id,
                     description, reversed_entry_id, total_debit, total_credit, posted_by)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
            ")->execute([
                $tenantId,
                $branchId,
                $entryNo,
                $entryDate,
                $refType,
                $refId,
                $description,
                $reversedEntryId,
                Money::formatDecimal($totalDebitCents),
                Money::formatDecimal($totalCreditCents),
                $userId,
            ]);
            $entryId = (int)$pdo->lastInsertId();

            $ins = $pdo->prepare("INSERT INTO journal_lines (journal_entry_id, account_id, debit, credit, memo) VALUES (?, ?, ?, ?, ?)");
            foreach ($cleanLines as $cl) {
                $ins->execute([
                    $entryId,
                    $cl['account_id'],
                    Money::formatDecimal($cl['debit']),
                    Money::formatDecimal($cl['credit']),
                    $cl['memo'],
                ]);
            }

            AuditService::log($pdo, 'journal.post', 'journal_entry', $entryId, [
                'entry_number' => $entryNo,
                'total_debit'  => Money::formatDecimal($totalDebitCents),
                'ref_type'     => $refType,
                'ref_id'       => $refId,
            ], $userId, $tenantId);

            WebhookService::dispatchEvent($pdo, $tenantId, 'journal.posted', [
                'journal_entry_id' => $entryId,
                'entry_number'     => $entryNo,
                'entry_date'       => $entryDate,
                'total_debit'      => Money::formatDecimal($totalDebitCents),
                'description'      => $description,
            ]);

            if ($startedTx) $pdo->commit();
            return [
                'entry_id'     => $entryId,
                'entry_number' => $entryNo,
                'debit_cents'  => $totalDebitCents,
                'credit_cents' => $totalCreditCents,
            ];
        } catch (\Throwable $e) {
            if ($startedTx && $pdo->inTransaction()) $pdo->rollBack();
            throw $e;
        }
    }

    /**
     * Posts a balanced double-entry journal for a completed POS sale:
     *   Dr Cash / Bank / Accounts Receivable = net_amount
     *   Cr Sales Revenue = net_amount - tax_amount
     *   Cr Sales Tax Payable = tax_amount (when > 0)
     *   Dr Cost of Goods Sold / Cr Inventory Asset = COGS (when > 0)
     */
    public static function postSaleJournal(
        PDO $pdo,
        int $tenantId,
        int $saleId,
        float $cashAmount,
        float $bankCardAmount,
        float $creditAmount,
        float $taxAmount,
        float $cogsAmount,
        ?int $userId = null,
        ?int $branchId = null
    ): array {
        $cashC = max(0, Money::toCents($cashAmount));
        $bankC = max(0, Money::toCents($bankCardAmount));
        $arC   = max(0, Money::toCents($creditAmount));
        $taxC  = max(0, Money::toCents($taxAmount));
        $cogsC = max(0, Money::toCents($cogsAmount));

        $netC = $cashC + $bankC + $arC;
        $revC = max(0, $netC - $taxC);

        $lines = [];
        if ($cashC > 0) {
            $lines[] = ['account_id' => self::accountIdByCode($pdo, $tenantId, '1000'), 'debit' => Money::fromCents($cashC), 'memo' => "Sale #{$saleId} Cash"];
        }
        if ($bankC > 0) {
            $lines[] = ['account_id' => self::accountIdByCode($pdo, $tenantId, '1010'), 'debit' => Money::fromCents($bankC), 'memo' => "Sale #{$saleId} Card/Bank"];
        }
        if ($arC > 0) {
            $lines[] = ['account_id' => self::accountIdByCode($pdo, $tenantId, '1100'), 'debit' => Money::fromCents($arC), 'memo' => "Sale #{$saleId} Credit AR"];
        }
        if ($revC > 0) {
            $lines[] = ['account_id' => self::accountIdByCode($pdo, $tenantId, '4000'), 'credit' => Money::fromCents($revC), 'memo' => "Sale #{$saleId} Revenue"];
        }
        if ($taxC > 0) {
            $lines[] = ['account_id' => self::accountIdByCode($pdo, $tenantId, '2100'), 'credit' => Money::fromCents($taxC), 'memo' => "Sale #{$saleId} Tax/VAT"];
        }
        if ($cogsC > 0) {
            $lines[] = ['account_id' => self::accountIdByCode($pdo, $tenantId, '5000'), 'debit' => Money::fromCents($cogsC), 'memo' => "Sale #{$saleId} COGS"];
            $lines[] = ['account_id' => self::accountIdByCode($pdo, $tenantId, '1200'), 'credit' => Money::fromCents($cogsC), 'memo' => "Sale #{$saleId} Inventory Relief"];
        }

        return self::postJournal($pdo, $tenantId, date('Y-m-d'), "POS Sale #{$saleId}", $lines, $userId, 'sale', $saleId, $branchId);
    }

    /**
     * Immutable accounting reversal: posts a mirror journal swapping debits and credits.
     * Prevents reversing the same entry twice via UNIQUE reversed_entry_id.
     */
    public static function reverseJournal(PDO $pdo, int $tenantId, int $originalEntryId, string $reason, ?int $userId = null): array
    {
        $orig = TenantScope::assertOwns($pdo, 'journal_entries', $originalEntryId, $tenantId);

        $chk = $pdo->prepare("SELECT id FROM journal_entries WHERE reversed_entry_id = ? LIMIT 1");
        $chk->execute([$originalEntryId]);
        if ($chk->fetch()) {
            throw new RuntimeException("Journal entry {$orig['entry_number']} has already been reversed.");
        }

        $lSt = $pdo->prepare("SELECT account_id, debit, credit, memo FROM journal_lines WHERE journal_entry_id = ?");
        $lSt->execute([$originalEntryId]);
        $origLines = $lSt->fetchAll();

        $revLines = [];
        foreach ($origLines as $ol) {
            $revLines[] = [
                'account_id' => (int)$ol['account_id'],
                'debit'      => (float)$ol['credit'],
                'credit'     => (float)$ol['debit'],
                'memo'       => 'Reversal of ' . $orig['entry_number'],
            ];
        }

        $desc = "Reversal of {$orig['entry_number']}" . (trim($reason) !== '' ? ": " . trim($reason) : '');
        return self::postJournal(
            $pdo,
            $tenantId,
            date('Y-m-d'),
            $desc,
            $revLines,
            $userId,
            'reversal',
            $originalEntryId,
            $orig['branch_id'] ? (int)$orig['branch_id'] : null,
            $originalEntryId
        );
    }

    /**
     * Computes Trial Balance across all Chart of Accounts for the given date range.
     */
    public static function getTrialBalance(PDO $pdo, int $tenantId, ?string $fromDate = null, ?string $toDate = null): array
    {
        self::ensureTenantChart($pdo, $tenantId);
        $dateCond = '';
        $params = [$tenantId];
        if ($fromDate && preg_match('/^\d{4}-\d{2}-\d{2}$/', $fromDate)) {
            $dateCond .= ' AND je.entry_date >= ?';
            $params[] = $fromDate;
        }
        if ($toDate && preg_match('/^\d{4}-\d{2}-\d{2}$/', $toDate)) {
            $dateCond .= ' AND je.entry_date <= ?';
            $params[] = $toDate;
        }
        $params[] = $tenantId;

        $st = $pdo->prepare("
            SELECT a.id, a.code, a.name, a.account_type,
                   COALESCE(SUM(jl.debit), 0) AS sum_debit,
                   COALESCE(SUM(jl.credit), 0) AS sum_credit
            FROM chart_of_accounts a
            LEFT JOIN journal_lines jl ON jl.account_id = a.id
            LEFT JOIN journal_entries je ON je.id = jl.journal_entry_id AND je.tenant_id = ? {$dateCond}
            WHERE a.tenant_id = ?
            GROUP BY a.id, a.code, a.name, a.account_type
            ORDER BY a.code ASC
        ");
        $st->execute($params);
        $rows = $st->fetchAll();

        $totalDebCents = 0;
        $totalCredCents = 0;
        $accounts = [];
        foreach ($rows as $r) {
            $d = Money::toCents((float)$r['sum_debit']);
            $c = Money::toCents((float)$r['sum_credit']);
            $totalDebCents += $d;
            $totalCredCents += $c;
            $accounts[] = [
                'id'           => (int)$r['id'],
                'code'         => $r['code'],
                'name'         => $r['name'],
                'account_type' => $r['account_type'],
                'debit_cents'  => $d,
                'credit_cents' => $c,
                'net_cents'    => $d - $c,
            ];
        }

        return [
            'accounts'           => $accounts,
            'total_debit_cents'  => $totalDebCents,
            'total_credit_cents' => $totalCredCents,
            'is_balanced'        => ($totalDebCents === $totalCredCents),
        ];
    }
}
