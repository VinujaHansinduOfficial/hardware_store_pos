<?php
declare(strict_types=1);

/**
 * Zero-dependency CLI test runner compatible with PHPUnit test classes.
 * Runs cleanly on local XAMPP PHP 8 without requiring Composer.
 */
require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/TestBase.php';

$testFiles = glob(__DIR__ . '/*Test.php') ?: [];
sort($testFiles);

$passed = 0;
$failed = 0;
$failures = [];

echo "=== Hardware Store POS Automated Test Suite ===\n\n";

foreach ($testFiles as $file) {
    require_once $file;
    $className = 'Tests\\' . basename($file, '.php');
    if (!class_exists($className)) {
        continue;
    }

    $ref = new ReflectionClass($className);
    foreach ($ref->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
        if (!str_starts_with($method->getName(), 'test')) {
            continue;
        }

        $label = basename($file, '.php') . '::' . $method->getName();
        $instance = new $className();
        $instance->runSetUp();

        try {
            $method->invoke($instance);
            $expected = $instance->getExpectedException();
            if ($expected !== null) {
                throw new RuntimeException("Expected exception {$expected} was not thrown.");
            }
            $passed++;
            echo "  [PASS] {$label}\n";
        } catch (Throwable $e) {
            $expected = $instance->getExpectedException();
            if ($expected !== null && $e instanceof $expected) {
                $passed++;
                echo "  [PASS] {$label}\n";
            } else {
                $failed++;
                echo "  [FAIL] {$label} -> {$e->getMessage()}\n";
                $failures[] = "{$label}: {$e->getMessage()}";
            }
        } finally {
            $instance->runTearDown();
        }
    }
}

echo "\nSummary: {$passed} passed, {$failed} failed.\n";
exit($failed > 0 ? 1 : 0);
