<?php

declare(strict_types=1);

error_reporting(E_ALL);
ini_set('display_errors', '1');

$root = dirname(__DIR__);
spl_autoload_register(static function (string $class) use ($root): void {
    if (str_starts_with($class, 'Sheetfold\\')) {
        $file = $root . '/src/' . str_replace('\\', '/', substr($class, 10)) . '.php';
        if (is_file($file)) {
            require $file;
        }
    }
});
require $root . '/src/functions.php';

final class T
{
    /** @var list<array{0: string, 1: callable}> */
    public static array $tests = [];
    public static int $assertions = 0;
}

function test(string $name, callable $fn): void
{
    T::$tests[] = [$name, $fn];
}

function ok(bool $cond, string $message = 'assertion failed'): void
{
    T::$assertions++;
    if (!$cond) {
        throw new AssertionError($message);
    }
}

/** @param mixed $expected @param mixed $actual */
function assert_same($expected, $actual, string $message = ''): void
{
    T::$assertions++;
    if ($expected !== $actual) {
        $e = var_export($expected, true);
        $a = var_export($actual, true);
        throw new AssertionError(($message !== '' ? $message . ': ' : '') . "expected {$e}, got {$a}");
    }
}

function assert_contains(string $needle, string $haystack, string $message = ''): void
{
    T::$assertions++;
    if (!str_contains($haystack, $needle)) {
        throw new AssertionError(($message !== '' ? $message . ': ' : '') . "expected to find '{$needle}' in '{$haystack}'");
    }
}

/** @return Throwable */
function assert_throws(callable $fn, string $class, ?string $pattern = null): Throwable
{
    T::$assertions++;
    try {
        $fn();
    } catch (Throwable $e) {
        if (!($e instanceof $class)) {
            throw new AssertionError('expected ' . $class . ', got ' . get_class($e) . ': ' . $e->getMessage());
        }
        if ($pattern !== null && !preg_match($pattern, $e->getMessage())) {
            throw new AssertionError("exception message does not match {$pattern}: " . $e->getMessage());
        }
        return $e;
    }
    throw new AssertionError('expected ' . $class . ' to be thrown, nothing was');
}

function temp_dir(string $tag = 'test'): string
{
    $dir = sys_get_temp_dir() . '/sheetfold-' . $tag . '-' . bin2hex(random_bytes(5));
    mkdir($dir, 0777, true);
    return $dir;
}

function remove_dir(string $dir): void
{
    if (!is_dir($dir)) {
        return;
    }
    $it = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($it as $file) {
        $file->isDir() ? @rmdir($file->getPathname()) : @unlink($file->getPathname());
    }
    @rmdir($dir);
}
