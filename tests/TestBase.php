<?php
declare(strict_types=1);

namespace Tests;

use PDO;
use RuntimeException;

if (class_exists(\PHPUnit\Framework\TestCase::class)) {
    abstract class TestBase extends \PHPUnit\Framework\TestCase
    {
        protected function pdo(): PDO
        {
            return $GLOBALS['TEST_PDO'];
        }
    }
} else {
    abstract class TestBase
    {
        private ?string $expectedExceptionClass = null;

        protected function pdo(): PDO
        {
            return $GLOBALS['TEST_PDO'];
        }

        protected function setUp(): void {}
        protected function tearDown(): void {}

        public function runSetUp(): void { $this->expectedExceptionClass = null; $this->setUp(); }
        public function runTearDown(): void { $this->tearDown(); }
        public function getExpectedException(): ?string { return $this->expectedExceptionClass; }

        protected function expectException(string $class): void
        {
            $this->expectedExceptionClass = $class;
        }

        protected function assertSame(mixed $expected, mixed $actual, string $msg = ''): void
        {
            if ($expected !== $actual) {
                throw new RuntimeException($msg ?: sprintf('Failed asserting %s === %s', var_export($actual, true), var_export($expected, true)));
            }
        }

        protected function assertEquals(mixed $expected, mixed $actual, string $msg = ''): void
        {
            if ($expected != $actual) {
                throw new RuntimeException($msg ?: sprintf('Failed asserting %s == %s', var_export($actual, true), var_export($expected, true)));
            }
        }

        protected function assertTrue(bool $cond, string $msg = ''): void
        {
            if (!$cond) throw new RuntimeException($msg ?: 'Failed asserting true.');
        }

        protected function assertFalse(bool $cond, string $msg = ''): void
        {
            if ($cond) throw new RuntimeException($msg ?: 'Failed asserting false.');
        }

        protected function assertNull(mixed $val, string $msg = ''): void
        {
            if ($val !== null) throw new RuntimeException($msg ?: 'Failed asserting null.');
        }

        protected function assertNotNull(mixed $val, string $msg = ''): void
        {
            if ($val === null) throw new RuntimeException($msg ?: 'Failed asserting not null.');
        }

        protected function assertStringContainsString(string $needle, string $haystack, string $msg = ''): void
        {
            if (!str_contains($haystack, $needle)) {
                throw new RuntimeException($msg ?: "Failed asserting '{$haystack}' contains '{$needle}'.");
            }
        }
    }
}
