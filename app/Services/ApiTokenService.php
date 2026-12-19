<?php
namespace App\Services;

use App\Core\TenantScope;
use PDO;
use RuntimeException;

/**
 * Bearer API token generation, SHA-256 verification, scope enforcement,
 * and sliding-minute rate limiting for REST API v1.
 */
class ApiTokenService
{
    public const DEFAULT_SCOPES = [
        'products:read',
        'inventory:read',
        'customers:read',
        'sales:read',
        'quotations:read',
        'deliveries:read',
        'purchases:read',
    ];

    public const DEFAULT_RATE_LIMIT_PER_MIN = 60;

    /**
     * Generates a new random Bearer token. Plaintext is returned ONCE and never stored.
     */
    public static function generateToken(
        PDO $pdo,
        int $userId,
        string $name,
        array $scopes,
        ?int $tenantId = null
    ): array {
        $tid = $tenantId ?? TenantScope::id($pdo);
        $name = trim($name);
        if ($name === '') {
            throw new RuntimeException('Token label/name is required.');
        }

        $validScopes = array_values(array_intersect($scopes, self::DEFAULT_SCOPES));
        if (empty($validScopes)) {
            $validScopes = self::DEFAULT_SCOPES;
        }

        $plainToken = 'hpos_' . bin2hex(random_bytes(24));
        $hash = hash('sha256', $plainToken);

        $pdo->prepare("
            INSERT INTO api_tokens (tenant_id, user_id, name, token_hash, scopes, is_active)
            VALUES (?, ?, ?, ?, ?, 1)
        ")->execute([$tid, $userId, $name, $hash, implode(',', $validScopes)]);

        $id = (int)$pdo->lastInsertId();
        AuditService::log($pdo, 'api_token.create', 'api_token', $id, ['name' => $name, 'scopes' => $validScopes], $userId, $tid);

        return [
            'id'     => $id,
            'name'   => $name,
            'token'  => $plainToken,
            'scopes' => $validScopes,
        ];
    }

    /**
     * Authenticates a plaintext Bearer token and optionally asserts a required scope.
     * Returns the token record (with parsed 'scope_list' array) or null if invalid/inactive.
     */
    public static function authenticate(PDO $pdo, string $plainToken, ?string $requiredScope = null): ?array
    {
        $plainToken = trim($plainToken);
        if ($plainToken === '') {
            return null;
        }
        $hash = hash('sha256', $plainToken);

        $st = $pdo->prepare("SELECT * FROM api_tokens WHERE token_hash = ? AND is_active = 1 LIMIT 1");
        $st->execute([$hash]);
        $row = $st->fetch();
        if (!$row) {
            return null;
        }

        $scopes = array_filter(array_map('trim', explode(',', (string)$row['scopes'])));
        if ($requiredScope !== null && !in_array($requiredScope, $scopes, true)) {
            return null;
        }

        $pdo->prepare("UPDATE api_tokens SET last_used_at = NOW() WHERE id = ?")->execute([(int)$row['id']]);
        $row['scope_list'] = $scopes;
        return $row;
    }

    /**
     * Enforces per-token rate limit (requests per UTC minute window).
     * Returns ['allowed' => bool, 'remaining' => int, 'limit' => int, 'count' => int].
     */
    public static function checkRateLimit(PDO $pdo, string $tokenHash, int $maxPerMinute = self::DEFAULT_RATE_LIMIT_PER_MIN): array
    {
        $window = gmdate('Y-m-d H:i');

        $pdo->prepare("
            INSERT INTO api_rate_limits (token_hash, window_minute, hit_count)
            VALUES (?, ?, 1)
            ON DUPLICATE KEY UPDATE hit_count = hit_count + 1
        ")->execute([$tokenHash, $window]);

        $st = $pdo->prepare("SELECT hit_count FROM api_rate_limits WHERE token_hash = ? AND window_minute = ?");
        $st->execute([$tokenHash, $window]);
        $count = (int)$st->fetchColumn();

        return [
            'allowed'   => $count <= $maxPerMinute,
            'count'     => $count,
            'limit'     => $maxPerMinute,
            'remaining' => max(0, $maxPerMinute - $count),
        ];
    }

    public static function revokeToken(PDO $pdo, int $tokenId, int $actorUserId, ?int $tenantId = null): void
    {
        $tid = $tenantId ?? TenantScope::id($pdo);
        $st = $pdo->prepare("UPDATE api_tokens SET is_active = 0 WHERE id = ? AND tenant_id = ?");
        $st->execute([$tokenId, $tid]);
        if ($st->rowCount() > 0) {
            AuditService::log($pdo, 'api_token.revoke', 'api_token', $tokenId, [], $actorUserId, $tid);
        }
    }
}
