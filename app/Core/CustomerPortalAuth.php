<?php
namespace App\Core;

use PDO;
use RuntimeException;

/**
 * Isolated authentication and session context for Customer Portal users.
 * Strictly separated from staff Auth sessions and enforces per-customer data ownership.
 */
class CustomerPortalAuth
{
    private const SESSION_KEY = 'portal_customer';

    public static function current(): ?array
    {
        return $_SESSION[self::SESSION_KEY] ?? null;
    }

    public static function customerId(): ?int
    {
        $c = self::current();
        return $c ? (int)$c['customer_id'] : null;
    }

    public static function tenantId(): int
    {
        $c = self::current();
        return $c ? (int)$c['tenant_id'] : 1;
    }

    public static function register(
        PDO $pdo,
        int $tenantId,
        string $name,
        string $email,
        string $phone,
        string $password,
        string $address = ''
    ): array {
        $name  = trim($name);
        $email = strtolower(trim($email));
        $phone = trim($phone);

        if ($name === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new RuntimeException('Valid full name and email address are required.');
        }
        if (strlen($password) < 8) {
            throw new RuntimeException('Password must be at least 8 characters long.');
        }

        $chk = $pdo->prepare("SELECT id FROM customer_accounts WHERE tenant_id = ? AND email = ? LIMIT 1");
        $chk->execute([$tenantId, $email]);
        if ($chk->fetch()) {
            throw new RuntimeException('An account with this email already exists.');
        }

        $startedTx = !$pdo->inTransaction();
        if ($startedTx) $pdo->beginTransaction();
        try {
            // Link to existing customer record by email/phone if present, else create a new customer profile
            $find = $pdo->prepare("SELECT id FROM customers WHERE tenant_id = ? AND (email = ? OR (phone <> '' AND phone = ?)) LIMIT 1");
            $find->execute([$tenantId, $email, $phone]);
            $customerId = (int)$find->fetchColumn();

            if ($customerId <= 0) {
                $pdo->prepare("
                    INSERT INTO customers (tenant_id, name, phone, email, address, customer_type, is_active)
                    VALUES (?, ?, ?, ?, ?, 'retail', 1)
                ")->execute([$tenantId, $name, $phone ?: null, $email, trim($address) ?: null]);
                $customerId = (int)$pdo->lastInsertId();
            }

            $hash = password_hash($password, PASSWORD_DEFAULT);
            $pdo->prepare("
                INSERT INTO customer_accounts (tenant_id, customer_id, email, password_hash, is_active, last_login)
                VALUES (?, ?, ?, ?, 1, NOW())
            ")->execute([$tenantId, $customerId, $email, $hash]);
            $accountId = (int)$pdo->lastInsertId();

            if ($startedTx) $pdo->commit();

            $sessionData = [
                'account_id'  => $accountId,
                'customer_id' => $customerId,
                'tenant_id'   => $tenantId,
                'name'        => $name,
                'email'       => $email,
            ];
            if (PHP_SAPI !== 'cli' && session_status() === PHP_SESSION_ACTIVE) {
                session_regenerate_id(true);
            }
            $_SESSION[self::SESSION_KEY] = $sessionData;
            return $sessionData;
        } catch (\Throwable $e) {
            if ($startedTx && $pdo->inTransaction()) $pdo->rollBack();
            throw $e;
        }
    }

    public static function attempt(PDO $pdo, int $tenantId, string $email, string $password): ?array
    {
        $email = strtolower(trim($email));
        $st = $pdo->prepare("
            SELECT ca.*, c.name AS customer_name
            FROM customer_accounts ca
            JOIN customers c ON c.id = ca.customer_id
            WHERE ca.tenant_id = ? AND ca.email = ? AND ca.is_active = 1
            LIMIT 1
        ");
        $st->execute([$tenantId, $email]);
        $row = $st->fetch();
        if (!$row || !password_verify($password, (string)$row['password_hash'])) {
            return null;
        }

        $pdo->prepare("UPDATE customer_accounts SET last_login = NOW() WHERE id = ?")->execute([(int)$row['id']]);
        if (PHP_SAPI !== 'cli' && session_status() === PHP_SESSION_ACTIVE) {
            session_regenerate_id(true);
        }

        $sessionData = [
            'account_id'  => (int)$row['id'],
            'customer_id' => (int)$row['customer_id'],
            'tenant_id'   => (int)$row['tenant_id'],
            'name'        => (string)$row['customer_name'],
            'email'       => (string)$row['email'],
        ];
        $_SESSION[self::SESSION_KEY] = $sessionData;
        return $sessionData;
    }

    public static function logout(): void
    {
        unset($_SESSION[self::SESSION_KEY]);
    }

    /**
     * Strict customer-level data isolation guard: ensures a customer can NEVER view another customer's record.
     */
    public static function assertOwnsRecord(PDO $pdo, string $table, int $recordId, int $customerId, int $tenantId): array
    {
        $allowed = ['sales', 'quotations', 'online_orders', 'deliveries', 'customer_support_tickets'];
        if (!in_array($table, $allowed, true)) {
            throw new RuntimeException('Unsupported portal resource table.');
        }
        $st = $pdo->prepare("SELECT * FROM `{$table}` WHERE id = ? AND customer_id = ? AND tenant_id = ? LIMIT 1");
        $st->execute([$recordId, $customerId, $tenantId]);
        $row = $st->fetch();
        if (!$row) {
            throw new RuntimeException('Record not found or access denied.');
        }
        return $row;
    }
}
