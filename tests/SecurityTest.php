<?php
declare(strict_types=1);

namespace Tests;

use App\Core\Auth;
use App\Core\Security;

class SecurityTest extends TestBase
{
    public function testSanitizeNextUrlBlocksOpenRedirects(): void
    {
        $fallback = '/hardware-store-pos/modules/dashboard/index.php';

        $this->assertSame($fallback, Security::sanitizeNextUrl('//evil.com', $fallback));
        $this->assertSame($fallback, Security::sanitizeNextUrl('//evil.com/phish', $fallback));
        $this->assertSame($fallback, Security::sanitizeNextUrl('https://evil.com/login', $fallback));
        $this->assertSame($fallback, Security::sanitizeNextUrl('http://evil.com', $fallback));
        $this->assertSame($fallback, Security::sanitizeNextUrl('/\\evil.com', $fallback));
        $this->assertSame($fallback, Security::sanitizeNextUrl("/ok\r\nLocation: //evil.com", $fallback));

        $valid = '/hardware-store-pos/modules/sales/pos.php?quote_id=5';
        $this->assertSame($valid, Security::sanitizeNextUrl($valid, $fallback));
    }

    public function testCsrfTokenVerification(): void
    {
        $token = Auth::csrfToken();
        $this->assertTrue(strlen($token) >= 32);
        $this->assertTrue(Auth::verifyCsrf($token));
        $this->assertFalse(Auth::verifyCsrf('tampered-token'));
        $this->assertFalse(Auth::verifyCsrf(null));
    }

    public function testLoginRateLimitingLocksOutAfterFiveFailures(): void
    {
        $pdo = $this->pdo();
        $testUser = 'lockout_test_' . bin2hex(random_bytes(4));

        try {
            $this->assertFalse(Auth::isRateLimited($pdo, $testUser));
            for ($i = 0; $i < 5; $i++) {
                $ok = Auth::attempt($pdo, $testUser, 'wrong-password-' . $i);
                $this->assertFalse($ok);
            }
            $this->assertTrue(Auth::isRateLimited($pdo, $testUser));
        } finally {
            $pdo->prepare("DELETE FROM login_attempts WHERE username = ?")->execute([$testUser]);
            $pdo->prepare("DELETE FROM audit_logs WHERE action = 'auth.login_failed' AND details_json LIKE ?")
                ->execute(['%' . $testUser . '%']);
        }
    }
}
