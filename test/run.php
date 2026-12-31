<?php

declare(strict_types=1);

require __DIR__ . '/bootstrap.php';

foreach (glob(__DIR__ . '/*Test.php') as $file) {
    require $file;
}

$failed = 0;
$passed = 0;
$t0 = microtime(true);
foreach (T::$tests as [$name, $fn]) {
    try {
        $fn();
        $passed++;
        echo "ok   {$name}\n";
    } catch (Throwable $e) {
        $failed++;
        echo "FAIL {$name}\n     " . get_class($e) . ': ' . $e->getMessage() . "\n";
        if (!($e instanceof AssertionError)) {
            echo '     at ' . $e->getFile() . ':' . $e->getLine() . "\n";
        }
    }
}
printf("\n%d tests, %d assertions, %d passed, %d failed in %.2fs\n", count(T::$tests), T::$assertions, $passed, $failed, microtime(true) - $t0);
exit($failed === 0 ? 0 : 1);
