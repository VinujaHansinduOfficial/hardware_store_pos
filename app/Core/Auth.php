<?php
namespace App\Core;

use App\Services\AuditService;
use PDO;

class Auth
{
    private static ?array $cachedPermissions = null;
    public const MAX_LOGIN_ATTEMPTS = 5;
    public const LOCKOUT_MINUTES    = 15;

    public static function user(): ?array
    {
        return $_SESSION['auth_user'] ?? null;
    }

    public static function id(): ?int
    {
        $u = self::user();
        return $u ? (int)$u['id'] : null;
    }

    public static function activeBranchId(PDO $pdo): int
    {
        $u = self::user();
        // If a non-Admin staff account is pinned to a specific branch, always enforce that branch scope
        if ($u && ($u['role_name'] ?? '') !== 'Admin' && !empty($u['assigned_branch_id'])) {
            $pinned = (int)$u['assigned_branch_id'];
            $_SESSION['active_branch_id'] = $pinned;
            return $pinned;
        }
        if (!empty($_SESSION['active_branch_id'])) {
            return (int)$_SESSION['active_branch_id'];
        }
        if (!empty($u['branch_id'])) {
            $_SESSION['active_branch_id'] = (int)$u['branch_id'];
            return (int)$u['branch_id'];
        }
        $tid = Tenant::activeId($pdo);
        $st = $pdo->prepare("SELECT id FROM branches WHERE tenant_id = ? AND is_active = 1 ORDER BY is_default DESC, id ASC LIMIT 1");
        $st->execute([$tid]);
        $default = (int)$st->fetchColumn();
        $_SESSION['active_branch_id'] = $default;
        return $default;
    }

    public static function setActiveBranch(int $branchId): void
    {
        $u = self::user();
        if ($u && ($u['role_name'] ?? '') !== 'Admin' && !empty($u['assigned_branch_id'])) {
            $_SESSION['active_branch_id'] = (int)$u['assigned_branch_id'];
            return;
        }
        $_SESSION['active_branch_id'] = $branchId;
    }

    public static function check(): bool
    {
        return self::user() !== null;
    }

    public static function isRateLimited(PDO $pdo, string $username): bool
    {
        $ip = Security::clientIp();
        $st = $pdo->prepare("
            SELECT COUNT(*) FROM login_attempts
            WHERE (ip_address = ? OR username = ?)
              AND attempted_at >= DATE_SUB(NOW(), INTERVAL ? MINUTE)
        ");
        $st->execute([$ip, strtolower($username), self::LOCKOUT_MINUTES]);
        return (int)$st->fetchColumn() >= self::MAX_LOGIN_ATTEMPTS;
    }

    public static function recordFailedLogin(PDO $pdo, string $username): void
    {
        $ip = Security::clientIp();
        $pdo->prepare("INSERT INTO login_attempts (ip_address, username, attempted_at) VALUES (?, ?, NOW())")
            ->execute([$ip, strtolower($username)]);
        AuditService::log($pdo, 'login.failed', 'user', null, ['username' => $username], null, 1);
    }

    public static function clearLoginAttempts(PDO $pdo, string $username): void
    {
        $ip = Security::clientIp();
        $pdo->prepare("DELETE FROM login_attempts WHERE ip_address = ? OR username = ?")
            ->execute([$ip, strtolower($username)]);
    }

    public static function attempt(PDO $pdo, string $username, string $password): bool
    {
        if (self::isRateLimited($pdo, $username)) {
            return false;
        }

        $stmt = $pdo->prepare("
            SELECT u.*, r.name AS role_name
            FROM users u
            JOIN roles r ON r.id = u.role_id
            WHERE (u.username = ? OR u.email = ?) AND u.is_active = 1
            LIMIT 1
        ");
        $stmt->execute([$username, $username]);
        $user = $stmt->fetch();

        if (!$user || !password_verify($password, $user['password_hash'])) {
            self::recordFailedLogin($pdo, $username);
            return false;
        }

        // Block sign-in if the user's SaaS tenant has been suspended
        $userTenantId = (int)($user['tenant_id'] ?? 1);
        $tChk = $pdo->prepare("SELECT status FROM tenants WHERE id = ? LIMIT 1");
        $tChk->execute([$userTenantId]);
        if ($tChk->fetchColumn() === 'suspended') {
            AuditService::log($pdo, 'login.tenant_suspended', 'user', (int)$user['id'], ['username' => $username], null, $userTenantId);
            return false;
        }

        self::clearLoginAttempts($pdo, $username);

        if (PHP_SAPI !== 'cli' && session_status() === PHP_SESSION_ACTIVE) {
            session_regenerate_id(true);
        }

        $_SESSION['auth_user'] = [
            'id'                   => (int)$user['id'],
            'tenant_id'            => (int)($user['tenant_id'] ?? 1),
            'branch_id'            => !empty($user['branch_id']) ? (int)$user['branch_id'] : null,
            'assigned_branch_id'   => !empty($user['assigned_branch_id']) ? (int)$user['assigned_branch_id'] : null,
            'role_id'              => (int)$user['role_id'],
            'role_name'            => $user['role_name'],
            'full_name'            => $user['full_name'],
            'username'             => $user['username'],
            'email'                => $user['email'],
            'must_change_password' => (int)($user['must_change_password'] ?? 0),
        ];
        $_SESSION['active_tenant_id'] = (int)($user['tenant_id'] ?? 1);

        self::$cachedPermissions = null;

        $pdo->prepare("UPDATE users SET last_login = NOW() WHERE id = ?")->execute([$user['id']]);
        AuditService::log($pdo, 'login.success', 'user', (int)$user['id'], ['username' => $user['username']], (int)$user['id'], (int)($user['tenant_id'] ?? 1));
        return true;
    }

    public static function logout(?PDO $pdo = null): void
    {
        $uid = self::id();
        if ($pdo && $uid) {
            AuditService::log($pdo, 'logout', 'user', $uid);
        }
        unset($_SESSION['auth_user'], $_SESSION['auth_permissions'], $_SESSION['active_branch_id'], $_SESSION['active_tenant_id']);
        self::$cachedPermissions = null;
        if (PHP_SAPI !== 'cli' && session_status() === PHP_SESSION_ACTIVE) {
            session_regenerate_id(true);
        }
    }

    public static function permissions(PDO $pdo): array
    {
        $user = self::user();
        if (!$user) return [];
        if (self::$cachedPermissions !== null) return self::$cachedPermissions;

        $stmt = $pdo->prepare("
            SELECT p.code
            FROM permissions p
            JOIN role_permissions rp ON rp.permission_id = p.id
            WHERE rp.role_id = ?
        ");
        $stmt->execute([$user['role_id']]);
        self::$cachedPermissions = $stmt->fetchAll(PDO::FETCH_COLUMN);
        return self::$cachedPermissions;
    }

    public static function can(PDO $pdo, string $permission): bool
    {
        $user = self::user();
        if (!$user) return false;
        if (($user['role_name'] ?? '') === 'Admin') return true;
        return in_array($permission, self::permissions($pdo), true);
    }

    public static function requireLogin(): void
    {
        if (!self::check()) {
            $next = urlencode($_SERVER['REQUEST_URI'] ?? (BASE_URL . '/modules/dashboard/index.php'));
            header('Location: ' . BASE_URL . '/modules/auth/login.php?next=' . $next);
            exit;
        }
        $u = self::user();
        $uri = $_SERVER['REQUEST_URI'] ?? '';
        if (!empty($u['must_change_password']) && !str_contains($uri, 'change_password.php') && !str_contains($uri, 'logout.php')) {
            header('Location: ' . BASE_URL . '/modules/auth/change_password.php');
            exit;
        }
    }

    public static function requirePermission(PDO $pdo, string $permission): void
    {
        self::requireLogin();
        if (!self::can($pdo, $permission)) {
            http_response_code(403);
            Flash::set('danger', 'You do not have permission to access that section.');
            header('Location: ' . BASE_URL . '/modules/dashboard/index.php');
            exit;
        }
    }

    /**
     * Verifies a 4-6 digit Manager/Admin approval PIN for voids, high refunds, or discount overrides.
     */
    public static function verifyManagerPin(PDO $pdo, string $pin, ?int $tenantId = null): ?array
    {
        $pin = trim($pin);
        if ($pin === '') return null;
        $tid = $tenantId ?? Tenant::activeId($pdo);
        $st = $pdo->prepare("
            SELECT u.id, u.full_name, u.username, u.manager_pin_hash, r.name AS role_name
            FROM users u
            JOIN roles r ON r.id = u.role_id
            WHERE u.tenant_id = ? AND u.is_active = 1 AND r.name IN ('Admin', 'Manager') AND u.manager_pin_hash IS NOT NULL
        ");
        $st->execute([$tid]);
        foreach ($st->fetchAll() as $mgr) {
            if (password_verify($pin, $mgr['manager_pin_hash'])) {
                return ['id' => (int)$mgr['id'], 'username' => $mgr['username'], 'full_name' => $mgr['full_name'], 'role_name' => $mgr['role_name']];
            }
        }
        return null;
    }

    public static function maxDiscountPercent(PDO $pdo): float
    {
        $u = self::user();
        $role = $u['role_name'] ?? 'Cashier';
        if ($role === 'Admin') return 100.0;

        if (!empty($u['role_id'])) {
            try {
                $st = $pdo->prepare("SELECT max_discount_pct FROM roles WHERE id = ? LIMIT 1");
                $st->execute([(int)$u['role_id']]);
                $val = $st->fetchColumn();
                if ($val !== false) {
                    return max(0.0, min(100.0, (float)$val));
                }
            } catch (\Throwable $e) {
                // Fall back to store_settings
            }
        }

        $key = ($role === 'Manager') ? 'manager_max_discount_pct' : 'cashier_max_discount_pct';
        $fallback = ($role === 'Manager') ? 30.0 : 10.0;
        try {
            $st = $pdo->prepare("SELECT setting_value FROM store_settings WHERE tenant_id = ? AND setting_key = ? LIMIT 1");
            $st->execute([Tenant::activeId($pdo), $key]);
            $val = $st->fetchColumn();
            return $val !== false ? (float)$val : $fallback;
        } catch (\Throwable $e) {
            return $fallback;
        }
    }

    public static function csrfToken(): string
    {
        if (empty($_SESSION['_csrf'])) {
            $_SESSION['_csrf'] = bin2hex(random_bytes(32));
        }
        return $_SESSION['_csrf'];
    }

    public static function verifyCsrf(?string $token): bool
    {
        return is_string($token) && isset($_SESSION['_csrf']) && hash_equals($_SESSION['_csrf'], $token);
    }
}
