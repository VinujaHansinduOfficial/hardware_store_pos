<?php
namespace App\Core;

use PDO;

class Auth
{
    private static ?array $cachedPermissions = null;

    public static function user(): ?array
    {
        if (session_status() === PHP_SESSION_NONE) {
            session_start();
        }
        return $_SESSION['auth_user'] ?? null;
    }

    public static function id(): ?int
    {
        $u = self::user();
        return $u ? (int)$u['id'] : null;
    }

    public static function activeBranchId(PDO $pdo): int
    {
        if (session_status() === PHP_SESSION_NONE) {
            session_start();
        }
        if (!empty($_SESSION['active_branch_id'])) {
            return (int)$_SESSION['active_branch_id'];
        }
        $u = self::user();
        if (!empty($u['branch_id'])) {
            $_SESSION['active_branch_id'] = (int)$u['branch_id'];
            return (int)$u['branch_id'];
        }
        $default = (int)($pdo->query("SELECT id FROM branches WHERE is_default = 1 AND is_active = 1 LIMIT 1")->fetchColumn()
            ?: $pdo->query("SELECT id FROM branches WHERE is_active = 1 ORDER BY id ASC LIMIT 1")->fetchColumn());
        $_SESSION['active_branch_id'] = $default;
        return $default;
    }

    public static function setActiveBranch(int $branchId): void
    {
        if (session_status() === PHP_SESSION_NONE) {
            session_start();
        }
        $_SESSION['active_branch_id'] = $branchId;
    }

    public static function check(): bool
    {
        return self::user() !== null;
    }

    public static function attempt(PDO $pdo, string $username, string $password): bool
    {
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
            return false;
        }

        if (session_status() === PHP_SESSION_NONE) {
            session_start();
        }
        session_regenerate_id(true);

        $_SESSION['auth_user'] = [
            'id'        => (int)$user['id'],
            'tenant_id' => (int)($user['tenant_id'] ?? 1),
            'branch_id' => !empty($user['branch_id']) ? (int)$user['branch_id'] : null,
            'role_id'   => (int)$user['role_id'],
            'role_name' => $user['role_name'],
            'full_name' => $user['full_name'],
            'username'  => $user['username'],
            'email'     => $user['email'],
        ];

        self::$cachedPermissions = null;

        $pdo->prepare("UPDATE users SET last_login = NOW() WHERE id = ?")->execute([$user['id']]);
        return true;
    }

    public static function logout(): void
    {
        if (session_status() === PHP_SESSION_NONE) {
            session_start();
        }
        unset($_SESSION['auth_user'], $_SESSION['auth_permissions']);
        self::$cachedPermissions = null;
        session_regenerate_id(true);
    }

    public static function permissions(PDO $pdo): array
    {
        $user = self::user();
        if (!$user) {
            return [];
        }
        if (self::$cachedPermissions !== null) {
            return self::$cachedPermissions;
        }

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
        if (!$user) {
            return false;
        }
        if (($user['role_name'] ?? '') === 'Admin') {
            return true;
        }
        return in_array($permission, self::permissions($pdo), true);
    }

    public static function requireLogin(): void
    {
        if (!self::check()) {
            $next = urlencode($_SERVER['REQUEST_URI'] ?? (BASE_URL . '/modules/dashboard/index.php'));
            header('Location: ' . BASE_URL . '/modules/auth/login.php?next=' . $next);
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

    public static function csrfToken(): string
    {
        if (session_status() === PHP_SESSION_NONE) {
            session_start();
        }
        if (empty($_SESSION['_csrf'])) {
            $_SESSION['_csrf'] = bin2hex(random_bytes(32));
        }
        return $_SESSION['_csrf'];
    }

    public static function verifyCsrf(?string $token): bool
    {
        if (session_status() === PHP_SESSION_NONE) {
            session_start();
        }
        return is_string($token) && isset($_SESSION['_csrf']) && hash_equals($_SESSION['_csrf'], $token);
    }
}
