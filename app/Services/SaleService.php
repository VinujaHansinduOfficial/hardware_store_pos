<?php
namespace App\Services;

use App\Core\Auth;
use App\Core\Money;
use PDO;
use PDOException;
use RuntimeException;

/**
 * Server-authoritative POS checkout (single & split payments), offline sync ingestion,
 * and Manager-PIN-protected voiding. All monetary math uses exact integer cents via App\Core\Money.
 */
class SaleService
{
    public const ALLOWED_METHODS = ['Cash', 'Card', 'Bank Transfer', 'Cheque', 'Outstanding'];

    public static function getStoreTaxRate(PDO $pdo, int $tenantId): float
    {
        try {
            $st = $pdo->prepare("SELECT setting_value FROM store_settings WHERE tenant_id = ? AND setting_key = 'tax_rate' LIMIT 1");
            $st->execute([$tenantId]);
            $val = $st->fetchColumn();
            if ($val !== false) {
                return max(0.0, min(50.0, (float)$val));
            }
        } catch (\Throwable $e) {
            // Fallback
        }
        return defined('DEFAULT_TAX_RATE') ? (float)DEFAULT_TAX_RATE : 0.0;
    }

    public static function getReceiptSettings(PDO $pdo, int $tenantId): array
    {
        $kv = [];
        try {
            $st = $pdo->prepare("SELECT setting_key, setting_value FROM store_settings WHERE tenant_id = ?");
            $st->execute([$tenantId]);
            foreach ($st->fetchAll() as $r) {
                $kv[$r['setting_key']] = $r['setting_value'];
            }
        } catch (\Throwable $e) {
            // fallback
        }
        return [
            'receipt_header'   => $kv['receipt_header'] ?? 'Hardware & Building Supplies',
            'receipt_address'  => $kv['receipt_address'] ?? '',
            'receipt_phone'    => $kv['receipt_phone'] ?? '',
            'receipt_footer'   => $kv['receipt_footer'] ?? 'Thank you for your purchase!',
            'receipt_show_sku' => ($kv['receipt_show_sku'] ?? '1') === '1',
            'tax_label'        => $kv['tax_label'] ?? 'VAT',
            'tax_reg_no'       => $kv['tax_reg_no'] ?? '',
        ];
    }

    public static function generateInvoiceNumber(PDO $pdo): string
    {
        $next = (int)$pdo->query("SELECT COALESCE(MAX(id), 0) + 1 FROM sales")->fetchColumn();
        $rand = strtoupper(substr(bin2hex(random_bytes(2)), 0, 3));
        return 'INV-' . date('Ymd') . '-' . str_pad((string)$next, 5, '0', STR_PAD_LEFT) . '-' . $rand;
    }

    public static function getPayments(PDO $pdo, int $saleId, int $tenantId): array
    {
        $st = $pdo->prepare("
            SELECT id, payment_method, amount, reference_no, created_at
            FROM sale_payments
            WHERE sale_id = ? AND tenant_id = ?
            ORDER BY id ASC
        ");
        $st->execute([$saleId, $tenantId]);
        return $st->fetchAll();
    }

    /**
     * Resolves single or multi-tender split payments in exact integer cents.
     */
    private static function resolvePayments(
        array $payload,
        int $netCents,
        string $fallbackMethod,
        int $isOutstanding,
        ?int $amountTenderedCents
    ): array {
        $rawPayments = $payload['payments'] ?? null;
        $appliedLegs = [];
        $creditCents = 0;
        $changeCents = 0;
        $cashTenderedCents = $amountTenderedCents;

        if (is_array($rawPayments) && !empty($rawPayments)) {
            $cleanLegs = [];
            $cashLegCents = 0;
            $nonCashNonCreditCents = 0;

            foreach ($rawPayments as $leg) {
                $method = trim((string)($leg['method'] ?? $leg['payment_method'] ?? ''));
                if (strcasecmp($method, 'Credit') === 0) {
                    $method = 'Outstanding';
                }
                if (!in_array($method, self::ALLOWED_METHODS, true)) {
                    throw new RuntimeException("Unsupported payment method: {$method}");
                }
                $cents = Money::toCents((float)($leg['amount'] ?? 0));
                if ($cents <= 0) {
                    continue;
                }
                $ref = trim((string)($leg['reference'] ?? $leg['reference_no'] ?? ''));
                $cleanLegs[] = [
                    'method'    => $method,
                    'cents'     => $cents,
                    'reference' => $ref !== '' ? mb_substr($ref, 0, 80) : null,
                ];
                if ($method === 'Cash') {
                    $cashLegCents += $cents;
                } elseif ($method === 'Outstanding') {
                    $creditCents += $cents;
                } else {
                    $nonCashNonCreditCents += $cents;
                }
            }

            if (empty($cleanLegs) && $netCents > 0) {
                throw new RuntimeException('Enter at least one payment amount greater than zero.');
            }

            $totalTenderedCents = $cashLegCents + $nonCashNonCreditCents + $creditCents;
            if ($totalTenderedCents < $netCents) {
                $short = Money::formatDecimal($netCents - $totalTenderedCents);
                throw new RuntimeException("Split payment is short by {$short}. Please allocate the full bill total.");
            }

            if (($nonCashNonCreditCents + $creditCents) > $netCents) {
                throw new RuntimeException('Non-cash / credit payment amounts cannot exceed the invoice total.');
            }

            $changeCents = max(0, $totalTenderedCents - $netCents);
            if ($cashLegCents > 0) {
                $cashTenderedCents = $cashLegCents;
            }

            // Deduct cash change from cash leg(s) so recorded payment legs sum strictly to net_cents
            $remainingChange = $changeCents;
            foreach ($cleanLegs as $leg) {
                $applied = $leg['cents'];
                if ($leg['method'] === 'Cash' && $remainingChange > 0) {
                    $deduct = min($applied, $remainingChange);
                    $applied -= $deduct;
                    $remainingChange -= $deduct;
                }
                if ($applied > 0) {
                    $appliedLegs[] = [
                        'method'    => $leg['method'],
                        'cents'     => $applied,
                        'reference' => $leg['reference'],
                    ];
                }
            }
        } else {
            // Single-tender checkout
            $method = $isOutstanding ? 'Outstanding' : (in_array($fallbackMethod, self::ALLOWED_METHODS, true) ? $fallbackMethod : 'Cash');
            if ($method === 'Outstanding') {
                $creditCents = $netCents;
                $changeCents = 0;
            } else {
                $creditCents = 0;
                $changeCents = ($cashTenderedCents !== null && $method === 'Cash')
                    ? max(0, $cashTenderedCents - $netCents)
                    : 0;
            }
            if ($netCents > 0) {
                $appliedLegs[] = [
                    'method'    => $method,
                    'cents'     => $netCents,
                    'reference' => null,
                ];
            }
        }

        $distinctMethods = array_values(array_unique(array_column($appliedLegs, 'method')));
        $summaryMethod = count($distinctMethods) > 1
            ? 'Split'
            : ($distinctMethods[0] ?? ($isOutstanding ? 'Outstanding' : $fallbackMethod));

        $paidCents = max(0, $netCents - $creditCents);

        return [
            'legs'            => $appliedLegs,
            'summary_method'  => $summaryMethod,
            'paid_cents'      => $paidCents,
            'credit_cents'    => $creditCents,
            'change_cents'    => $changeCents,
            'tendered_cents'  => $cashTenderedCents,
        ];
    }

    /**
     * Creates a sale with server-side pricing, split payments, role discount cap / Manager PIN check,
     * strict server-side stock checks, atomic credit-limit locking, Tax/VAT calculation,
     * and atomic UNIQUE(client_tx_uuid) offline sync deduplication.
     */
    public static function createSale(
        PDO $pdo,
        array $payload,
        int $userId,
        int $tenantId,
        ?int $branchId = null,
        ?float $maxDiscountPercentOverride = null
    ): array {
        $items = $payload['items'] ?? [];
        if (empty($items) || !is_array($items)) {
            throw new RuntimeException('Sale must contain at least one item.');
        }

        $clientUuid     = trim((string)($payload['client_tx_uuid'] ?? ''));
        $customerId     = (int)($payload['customer_id'] ?? 0);
        $paymentMethod  = trim((string)($payload['payment_method'] ?? 'Cash')) ?: 'Cash';
        $tierRaw        = (string)($payload['price_tier'] ?? 'retail');
        $priceTier      = in_array($tierRaw, ['retail', 'wholesale', 'contractor'], true) ? $tierRaw : 'retail';
        $isOutstanding  = !empty($payload['is_outstanding']) ? 1 : 0;
        $heldBillId     = (int)($payload['held_bill_id'] ?? 0);
        $quotationId    = (int)($payload['quotation_id'] ?? 0);
        $exchangeOfId   = (int)($payload['exchange_of_sale_id'] ?? 0);
        $projectId      = (int)($payload['project_id'] ?? 0);
        $managerPin     = trim((string)($payload['manager_pin'] ?? ''));
        $branchId       = $branchId ?: WarehouseService::getDefaultBranchId($pdo);
        $warehouseId    = (int)($payload['warehouse_id'] ?? 0) ?: WarehouseService::getDefaultWarehouseId($pdo, $branchId);
        $requestedBillDiscCents = max(0, Money::toCents((float)($payload['bill_discount'] ?? 0)));
        $amountTenderedCents = (isset($payload['amount_tendered']) && $payload['amount_tendered'] !== '' && $payload['amount_tendered'] !== null)
            ? max(0, Money::toCents((float)$payload['amount_tendered']))
            : null;

        $storeTaxRate = self::getStoreTaxRate($pdo, $tenantId);
        $startedTx = !$pdo->inTransaction();
        if ($startedTx) {
            $pdo->beginTransaction();
        }

        try {
            // 1. Atomic idempotency reservation via UNIQUE(client_tx_uuid)
            if ($clientUuid !== '') {
                try {
                    $pdo->prepare("
                        INSERT INTO offline_sync_logs (client_tx_uuid, tenant_id, sale_id, status, payload_json, synced_at)
                        VALUES (?, ?, NULL, 'synced', ?, NOW())
                    ")->execute([$clientUuid, $tenantId, json_encode($payload)]);
                } catch (PDOException $e) {
                    if ($e->getCode() === '23000') {
                        if ($startedTx && $pdo->inTransaction()) {
                            $pdo->rollBack();
                        }
                        $dup = $pdo->prepare("SELECT sale_id FROM offline_sync_logs WHERE client_tx_uuid = ? LIMIT 1");
                        $dup->execute([$clientUuid]);
                        return [
                            'status'  => 'duplicate',
                            'sale_id' => (int)$dup->fetchColumn(),
                        ];
                    }
                    throw $e;
                }
            }

            // 2. Lock customer row inside transaction for atomic credit-limit verification
            $customer = null;
            if ($customerId > 0) {
                $cStmt = $pdo->prepare("
                    SELECT id, name, customer_type, contractor_discount_pct, outstanding_balance, credit_limit
                    FROM customers
                    WHERE id = ? AND tenant_id = ?
                    FOR UPDATE
                ");
                $cStmt->execute([$customerId, $tenantId]);
                $customer = $cStmt->fetch();
                if (!$customer) {
                    throw new RuntimeException("Customer #{$customerId} not found for current store.");
                }
            }

            // 3. Server-authoritative line re-pricing (with optional Manager-PIN-protected price override & min_selling_price guard)
            $resolvedLines = [];
            $grossTotalCents = 0;
            $itemDiscountTotalCents = 0;
            $subtotalAfterItemDiscCents = 0;
            $taxTotalCents = 0;
            $priceOverrideApprover = null;
            $priceOverridesUsed = [];

            foreach ($items as $raw) {
                $pid = (int)($raw['product_id'] ?? 0);
                $vid = !empty($raw['variant_id']) ? (int)$raw['variant_id'] : null;
                $uid = !empty($raw['unit_id']) ? (int)$raw['unit_id'] : null;
                $qty = (float)($raw['qty'] ?? 0);
                if ($pid <= 0 || $qty <= 0) {
                    throw new RuntimeException('Each sale item must have a valid product and positive quantity.');
                }

                $priced = PricingService::resolveLinePricing($pdo, $tenantId, $pid, $vid, $uid, $qty, $priceTier, $customer, $branchId);
                $overrideCents = null;
                $overrideById  = null;

                // Explicit Manager-approved price override
                if (isset($raw['override_price']) && $raw['override_price'] !== '' && $raw['override_price'] !== null) {
                    $reqOverrideCents = max(0, Money::toCents((float)$raw['override_price']));
                    if ($reqOverrideCents !== $priced['unit_cents']) {
                        if ($priceOverrideApprover === null) {
                            $priceOverrideApprover = $managerPin !== '' ? Auth::verifyManagerPin($pdo, $managerPin, $tenantId) : null;
                        }
                        if (!$priceOverrideApprover) {
                            throw new RuntimeException("Price override on {$priced['product_name']} requires a valid Manager PIN.");
                        }
                        $priced['unit_cents'] = $reqOverrideCents;
                        $priced['gross_cents'] = Money::mulQty($reqOverrideCents, $qty);
                        $overrideCents = $reqOverrideCents;
                        $overrideById  = (int)$priceOverrideApprover['id'];
                        $priceOverridesUsed[] = ['product_id' => $pid, 'override_price' => Money::fromCents($reqOverrideCents)];
                    }
                }

                $lineGrossCents = $priced['gross_cents'];
                $reqItemDiscCents = max(0, Money::toCents((float)($raw['item_discount'] ?? 0)));
                $itemDiscCents = min($reqItemDiscCents, $lineGrossCents);
                $lineNetCents = $lineGrossCents - $itemDiscCents;

                // Enforce product minimum selling price floor unless Manager PIN authorized
                $minFloorTotal = Money::mulQty((int)($priced['min_selling_cents'] ?? 0), $qty);
                if ($minFloorTotal > 0 && $lineNetCents < $minFloorTotal) {
                    if ($priceOverrideApprover === null) {
                        $priceOverrideApprover = $managerPin !== '' ? Auth::verifyManagerPin($pdo, $managerPin, $tenantId) : null;
                    }
                    if (!$priceOverrideApprover) {
                        throw new RuntimeException(
                            "Net price for {$priced['product_name']} falls below minimum selling price (" .
                            Money::formatDecimal((int)$priced['min_selling_cents']) . "). Manager PIN required."
                        );
                    }
                }

                $grossTotalCents += $lineGrossCents;
                $itemDiscountTotalCents += $itemDiscCents;
                $subtotalAfterItemDiscCents += $lineNetCents;

                $priced['item_discount_cents'] = $itemDiscCents;
                $priced['line_total_cents'] = $lineNetCents;
                $priced['override_cents'] = $overrideCents;
                $priced['override_by'] = $overrideById;
                $resolvedLines[] = $priced;
            }

            $billDiscCents = min($requestedBillDiscCents, $subtotalAfterItemDiscCents);
            $totalDiscountCents = $itemDiscountTotalCents + $billDiscCents;

            // 4. Role-based discount cap (with optional Manager PIN override)
            $maxPct = $maxDiscountPercentOverride ?? Auth::maxDiscountPercent($pdo);
            $effectiveDiscPct = $grossTotalCents > 0 ? ($totalDiscountCents / $grossTotalCents) * 100.0 : 0.0;
            $overrideApprover = null;
            if ($effectiveDiscPct > $maxPct + 0.01) {
                $overrideApprover = $managerPin !== '' ? Auth::verifyManagerPin($pdo, $managerPin, $tenantId) : null;
                if (!$overrideApprover) {
                    throw new RuntimeException(
                        sprintf('Discount of %.1f%% exceeds your role limit (%.0f%%). Manager PIN is required.', $effectiveDiscPct, $maxPct)
                    );
                }
            }

            // 5. Tax / VAT computation in integer cents
            $taxableNetCents = max(0, $subtotalAfterItemDiscCents - $billDiscCents);
            if ($taxableNetCents > 0) {
                foreach ($resolvedLines as $line) {
                    $lineRate = $line['tax_rate'] !== null ? (float)$line['tax_rate'] : $storeTaxRate;
                    if ($lineRate <= 0) {
                        continue;
                    }
                    $lineShare = $subtotalAfterItemDiscCents > 0
                        ? ($line['line_total_cents'] / $subtotalAfterItemDiscCents)
                        : 0.0;
                    $lineTaxable = (int)round($taxableNetCents * $lineShare, 0, PHP_ROUND_HALF_UP);
                    $taxTotalCents += Money::applyPercent($lineTaxable, $lineRate);
                }
            }

            $netCents = $taxableNetCents + $taxTotalCents;

            // 6. Resolve single or split payment legs
            $pay = self::resolvePayments($payload, $netCents, $paymentMethod, $isOutstanding, $amountTenderedCents);
            $creditCents = $pay['credit_cents'];
            $paidCents   = $pay['paid_cents'];
            $changeCents = $pay['change_cents'];
            $tenderedCents = $pay['tendered_cents'];

            // 7. Atomic credit-limit check under FOR UPDATE lock (optional Manager PIN override allowed)
            $creditOverrideApprover = null;
            if ($creditCents > 0) {
                if ($customer === null) {
                    throw new RuntimeException('A customer account must be selected for credit / outstanding payments.');
                }
                $limitCents = Money::toCents((float)($customer['credit_limit'] ?? 0));
                if ($limitCents > 0) {
                    $currentBalCents = Money::toCents((float)($customer['outstanding_balance'] ?? 0));
                    $projectedCents = $currentBalCents + $creditCents;
                    if ($projectedCents > $limitCents) {
                        $creditOverrideApprover = $managerPin !== '' ? Auth::verifyManagerPin($pdo, $managerPin, $tenantId) : null;
                        if (!$creditOverrideApprover) {
                            throw new RuntimeException(
                                "Credit limit exceeded for {$customer['name']}. Limit: " .
                                Money::formatDecimal($limitCents) .
                                ", Projected Balance: " . Money::formatDecimal($projectedCents) .
                                ". Manager PIN required to override."
                            );
                        }
                    }
                }
            }

            // 8. Attach open cashier shift if active
            $shiftId = null;
            try {
                $shStmt = $pdo->prepare("SELECT id FROM shifts WHERE tenant_id = ? AND user_id = ? AND status = 'open' ORDER BY id DESC LIMIT 1");
                $shStmt->execute([$tenantId, $userId]);
                $sid = $shStmt->fetchColumn();
                if ($sid) {
                    $shiftId = (int)$sid;
                }
            } catch (\Throwable $e) {
                // Shifts optional
            }

            $status = $creditCents > 0 ? 'outstanding' : 'completed';
            $invoiceNumber = self::generateInvoiceNumber($pdo);

            // 9. Insert sale header
            $stmt = $pdo->prepare("
                INSERT INTO sales
                    (invoice_number, tenant_id, customer_id, user_id, shift_id, branch_id, warehouse_id, quotation_id, exchange_of_sale_id, project_id,
                     payment_method, price_tier, bill_discount, tax_rate, tax_amount, total_amount, net_amount,
                     paid_amount, balance_due, amount_tendered, change_due, sale_date, status)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW(), ?)
            ");
            $stmt->execute([
                $invoiceNumber,
                $tenantId,
                $customerId ?: null,
                $userId ?: null,
                $shiftId,
                $branchId ?: null,
                $warehouseId ?: null,
                $quotationId ?: null,
                $exchangeOfId ?: null,
                $projectId ?: null,
                $pay['summary_method'],
                $priceTier,
                Money::formatDecimal($billDiscCents),
                $storeTaxRate,
                Money::formatDecimal($taxTotalCents),
                Money::formatDecimal($subtotalAfterItemDiscCents),
                Money::formatDecimal($netCents),
                Money::formatDecimal($paidCents),
                Money::formatDecimal($creditCents),
                $tenderedCents !== null ? Money::formatDecimal($tenderedCents) : null,
                Money::formatDecimal($changeCents),
                $status,
            ]);
            $saleId = (int)$pdo->lastInsertId();

            // 10. Record every split/single payment leg into sale_payments
            $payStmt = $pdo->prepare("
                INSERT INTO sale_payments (tenant_id, sale_id, payment_method, amount, reference_no, created_at)
                VALUES (?, ?, ?, ?, ?, NOW())
            ");
            foreach ($pay['legs'] as $leg) {
                $payStmt->execute([
                    $tenantId,
                    $saleId,
                    $leg['method'],
                    Money::formatDecimal($leg['cents']),
                    $leg['reference'],
                ]);
            }

            // 11. Insert sale items & deduct inventory with strict server-side stock checks
            $itemStmt = $pdo->prepare("
                INSERT INTO sale_items
                    (sale_id, product_id, variant_id, variant_name, unit_id, unit_label, qty, base_qty, unit_price, override_price, override_by, item_discount, line_total)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
            ");

            foreach ($resolvedLines as $line) {
                $itemStmt->execute([
                    $saleId,
                    $line['product_id'],
                    $line['variant_id'],
                    $line['variant_name'],
                    $line['unit_id'],
                    $line['unit_label'],
                    $line['qty'],
                    $line['base_qty'],
                    Money::formatDecimal($line['unit_cents']),
                    $line['override_cents'] !== null ? Money::formatDecimal($line['override_cents']) : null,
                    $line['override_by'],
                    Money::formatDecimal($line['item_discount_cents']),
                    Money::formatDecimal($line['line_total_cents']),
                ]);

                InventoryService::recordMovement(
                    $pdo,
                    $line['product_id'],
                    'stock_out',
                    $line['base_qty'],
                    'sale',
                    $saleId,
                    ($clientUuid !== '' ? 'Offline Synced Sale #' : 'POS Sale #') .
                        str_pad((string)$saleId, 5, '0', STR_PAD_LEFT) .
                        ($line['variant_name'] ? " [{$line['variant_name']}]" : '') .
                        " ({$line['qty']} {$line['unit_label']})",
                    $userId,
                    $warehouseId ?: null,
                    $line['variant_id'],
                    $tenantId
                );
            }

            // 12. Add ONLY the credit/unpaid portion to customer outstanding_balance
            if ($creditCents > 0 && $customerId > 0) {
                $pdo->prepare("UPDATE customers SET outstanding_balance = outstanding_balance + ? WHERE id = ? AND tenant_id = ?")
                    ->execute([Money::formatDecimal($creditCents), $customerId, $tenantId]);
            }

            // 13. Cleanup held bill / mark quotation converted / finalize sync log
            if ($heldBillId > 0) {
                $pdo->prepare("DELETE FROM held_bills WHERE id = ? AND tenant_id = ?")->execute([$heldBillId, $tenantId]);
            }
            if ($quotationId > 0) {
                $pdo->prepare("UPDATE quotations SET status = 'converted', converted_sale_id = ? WHERE id = ? AND tenant_id = ?")
                    ->execute([$saleId, $quotationId, $tenantId]);
            }
            if ($clientUuid !== '') {
                $pdo->prepare("UPDATE offline_sync_logs SET sale_id = ? WHERE client_tx_uuid = ?")
                    ->execute([$saleId, $clientUuid]);
            }

            if ($overrideApprover) {
                AuditService::log($pdo, 'sale.discount_override', 'sale', $saleId, [
                    'discount_percent' => round($effectiveDiscPct, 2),
                    'approved_by'      => $overrideApprover['username'] ?? $overrideApprover['full_name'],
                ], $userId, $tenantId);
            }
            if (!empty($priceOverridesUsed) && $priceOverrideApprover) {
                AuditService::log($pdo, 'sale.price_override', 'sale', $saleId, [
                    'overrides'   => $priceOverridesUsed,
                    'approved_by' => $priceOverrideApprover['username'] ?? $priceOverrideApprover['full_name'],
                ], $userId, $tenantId);
            }
            if ($creditOverrideApprover) {
                AuditService::log($pdo, 'sale.credit_override', 'sale', $saleId, [
                    'customer_id' => $customerId,
                    'credit_amt'  => Money::fromCents($creditCents),
                    'approved_by' => $creditOverrideApprover['username'] ?? $creditOverrideApprover['full_name'],
                ], $userId, $tenantId);
            }

            if ($startedTx) {
                $pdo->commit();
            }

            return [
                'status'         => 'synced',
                'sale_id'        => $saleId,
                'invoice_number' => $invoiceNumber,
                'payment_method' => $pay['summary_method'],
                'subtotal_cents' => $subtotalAfterItemDiscCents,
                'discount_cents' => $billDiscCents,
                'tax_cents'      => $taxTotalCents,
                'net_cents'      => $netCents,
                'paid_cents'     => $paidCents,
                'balance_cents'  => $creditCents,
                'change_cents'   => $changeCents,
            ];
        } catch (\Throwable $e) {
            if ($startedTx && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    /**
     * Voids an existing sale with mandatory Manager PIN approval, restocks all lines, and reverses credit balance.
     */
    public static function voidSale(
        PDO $pdo,
        int $saleId,
        string $reason,
        string $managerPin,
        int $userId,
        int $tenantId
    ): void {
        $reason = trim($reason);
        if ($reason === '') {
            throw new RuntimeException('A void reason is required.');
        }

        $approver = Auth::verifyManagerPin($pdo, $managerPin, $tenantId);
        if (!$approver) {
            throw new RuntimeException('Invalid Manager PIN. Only a Manager or Admin PIN can authorize voiding a sale.');
        }

        $startedTx = !$pdo->inTransaction();
        if ($startedTx) {
            $pdo->beginTransaction();
        }

        try {
            $st = $pdo->prepare("SELECT * FROM sales WHERE id = ? AND tenant_id = ? FOR UPDATE");
            $st->execute([$saleId, $tenantId]);
            $sale = $st->fetch();
            if (!$sale) {
                throw new RuntimeException("Sale #{$saleId} not found.");
            }
            if (in_array($sale['status'], ['voided', 'refunded'], true)) {
                throw new RuntimeException("Sale #{$saleId} is already {$sale['status']}.");
            }

            $itStmt = $pdo->prepare("SELECT * FROM sale_items WHERE sale_id = ?");
            $itStmt->execute([$saleId]);
            $items = $itStmt->fetchAll();

            foreach ($items as $it) {
                $restockQty = (float)($it['base_qty'] ?: $it['qty']);
                if ($restockQty > 0) {
                    InventoryService::recordMovement(
                        $pdo,
                        (int)$it['product_id'],
                        'stock_in',
                        $restockQty,
                        'void',
                        $saleId,
                        "Voided Sale #" . str_pad((string)$saleId, 5, '0', STR_PAD_LEFT) . " ({$reason})",
                        $userId,
                        !empty($sale['warehouse_id']) ? (int)$sale['warehouse_id'] : null,
                        !empty($it['variant_id']) ? (int)$it['variant_id'] : null,
                        $tenantId
                    );
                }
            }

            // Reverse ONLY the credit portion that was charged to customer's balance
            $creditPortion = (float)($sale['balance_due'] ?? 0);
            if ($creditPortion <= 0 && ($sale['status'] === 'outstanding' || $sale['payment_method'] === 'Outstanding')) {
                $creditPortion = (float)$sale['net_amount'];
            }
            if (!empty($sale['customer_id']) && $creditPortion > 0) {
                $pdo->prepare("
                    UPDATE customers
                    SET outstanding_balance = GREATEST(0, outstanding_balance - ?)
                    WHERE id = ? AND tenant_id = ?
                ")->execute([$creditPortion, (int)$sale['customer_id'], $tenantId]);
            }

            $pdo->prepare("
                UPDATE sales
                SET status = 'voided', voided_by = ?, void_reason = ?, voided_at = NOW()
                WHERE id = ? AND tenant_id = ?
            ")->execute([(int)$approver['id'], $reason, $saleId, $tenantId]);

            AuditService::log($pdo, 'sale.void', 'sale', $saleId, [
                'reason'      => $reason,
                'net_amount'  => (float)$sale['net_amount'],
                'credit_reversed' => $creditPortion,
                'approved_by' => $approver['username'] ?? $approver['full_name'],
            ], $userId, $tenantId);

            if ($startedTx) {
                $pdo->commit();
            }
        } catch (\Throwable $e) {
            if ($startedTx && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }
}
