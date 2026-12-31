<?php

declare(strict_types=1);

/**
 * Memory benchmark: N rows x 12 columns, bounded-memory write and read-back.
 *
 *   php -d memory_limit=128M bench/bench.php [rows] [--keep]
 *
 * The point is not raw speed: it is that peak memory stays flat as N grows.
 */

use Sheetfold\Reader;
use Sheetfold\ImportSet;
use Sheetfold\SharedStrings;
use Sheetfold\Writer;

$root = dirname(__DIR__);
if (is_file($root . '/vendor/autoload.php')) {
    require $root . '/vendor/autoload.php';
} else {
    spl_autoload_register(static function (string $class) use ($root): void {
        if (str_starts_with($class, 'Sheetfold\\')) {
            $file = $root . '/src/' . str_replace('\\', '/', substr($class, 10)) . '.php';
            if (is_file($file)) {
                require $file;
            }
        }
    });
    require $root . '/src/functions.php';
}

$rowsArg = 1_000_000;
$keep = false;
$custom = null;
foreach (array_slice($argv, 1) as $arg) {
    if ($arg === '--keep') {
        $keep = true;
    } elseif (preg_match('/^\d+$/', $arg)) {
        $custom = (int) $arg;
    }
}
if ($custom !== null) {
    $rowsArg = $custom;
}
$rowsArg = (int) ($_ENV['BENCH_ROWS'] ?? $rowsArg);
if ($rowsArg <= 0) {
    fwrite(STDERR, "rows must be positive\n");
    exit(1);
}

$COLUMNS = 12;
$HEADER = [];
for ($c = 0; $c < $COLUMNS; $c++) {
    $HEADER[] = 'col' . ($c + 1);
}

function mb(int|float $bytes): string
{
    return number_format($bytes / 1048576, 1) . ' MB';
}

function reset_peak(): void
{
    if (function_exists('gc_collect_cycles')) {
        gc_collect_cycles();
    }
    if (function_exists('memory_reset_peak_usage')) {
        memory_reset_peak_usage();
    }
}

/**
 * 12 columns: id, 5 categorical strings, 2 unique strings, amount, qty, flag, timestamp.
 * @return \Generator<int, list<mixed>>
 */
function generate_rows(int $count): \Generator
{
    $cities = ['北京', '上海', '广州', '深圳', '杭州', '成都', '武汉', '西安'];
    $tags = ['new', 'active', 'paused', 'archived', 'pending', 'closed', 'retry', 'vip', 'trial', 'basic'];
    for ($i = 0; $i < $count; $i++) {
        yield [
            $i,
            'user-' . ($i % 50000),
            $cities[$i % 8],
            $tags[$i % 10],
            'order-' . ($i % 20000),
            'sku-' . ($i % 7000),
            $cities[($i + 3) % 8],
            'customer_' . $i . '@example.com',
            round(($i % 100000) / 100, 2),
            ($i * 7919) % 1000,
            $i % 2 === 0,
            'note ' . ($i % 1000),
        ];
    }
}

$dir = sys_get_temp_dir() . '/sheetfold-php-bench-' . bin2hex(random_bytes(4));
if (!is_dir($dir) && !mkdir($dir, 0777, true) && !is_dir($dir)) {
    fwrite(STDERR, "cannot create {$dir}\n");
    exit(1);
}

$memoryLimit = ini_get('memory_limit');
echo "sheetfold-php benchmark\n";
echo "PHP " . PHP_VERSION . "  memory_limit={$memoryLimit}\n";
echo "rows " . number_format($rowsArg) . " x {$COLUMNS} columns\n\n";

// ---------------------------------------------------------------- write
reset_peak();
$base = memory_get_usage(true);
$t0 = microtime(true);
$manifest = Writer::writeChunks(generate_rows($rowsArg), [
    'outDir' => $dir,
    'rowsPerFile' => 500000,
    'rowsPerSheet' => 200000,
    'header' => $HEADER,
    'level' => 1,
]);
$writeSec = microtime(true) - $t0;
$writePeak = memory_get_peak_usage(true);
$peakAfterWrite = memory_get_peak_usage(true);
$parts = count($manifest['parts']);
$bytes = 0;
foreach ($manifest['parts'] as $p) {
    $bytes += (int) $p['bytes'];
}
echo "write\n";
printf("  elapsed      : %.2fs  (%.0f rows/s)\n", $writeSec, $rowsArg / max($writeSec, 1e-9));
printf("  peak memory  : %s (baseline %s, memory_limit=%s)\n", mb($peakAfterWrite), mb($base), $memoryLimit);
printf("  output       : %s in %d part(s)\n", mb($bytes), $parts);
printf("  manifest     : totalRows=%d hasHeader=%s\n\n", $manifest['totalRows'], var_export($manifest['hasHeader'], true));

// ---------------------------------------------------------------- verify

$t0 = microtime(true);
$problems = ImportSet::verifySet($dir . '/manifest.json');
printf("verify\n");
printf("  problems     : %s\n", $problems === [] ? 'none' : implode('; ', $problems));
printf("  elapsed      : %.2fs\n\n", microtime(true) - $t0);

// ---------------------------------------------------------------- read back

$t1 = microtime(true);
$count = 0;
$sumId = 0;
$mismatch = 0;
$peek = 0;
foreach (ImportSet::rows($dir . '/manifest.json') as $row) {
    $values = $row['values'];
    if ($row['index'] !== $count) {
        $mismatch++;
    }
    if (($values[0] ?? null) !== $count) {
        $mismatch++;
    }
    if (($values[1] ?? null) !== 'user-' . ($count % 50000)) {
        $mismatch++;
    }
    if (($values[7] ?? null) !== 'customer_' . $count . '@example.com') {
        $mismatch++;
    }
    if (($values[2] ?? null) !== ['北京', '上海', '广州', '深圳', '杭州', '成都', '武汉', '西安'][$count % 8]) {
        $mismatch++;
    }
    $sumId += (int) $values[0];
    $count++;
    if ($peek === 0 && $count === 100) {
        $peek = memory_get_peak_usage(true);
    }
}
$readSec = microtime(true) - $t1;
$readPeak = memory_get_peak_usage(true);
echo "read (importSet over all parts)\n";
printf("  rows         : %d  mismatches: %d  sum(id)=%d\n", $count, $mismatch, $sumId);
printf("  elapsed      : %.2fs  (%.0f rows/s)\n", $readSec, $count / max($readSec, 1e-9));
printf("  peak memory  : %s (whole process)\n\n", mb($readPeak));

// ---------------------------------------------------------------- sharedStrings spill

$unique = 1000000;
$sst = new SharedStrings(50000);
$t2 = microtime(true);
for ($i = 0; $i < $unique; $i++) {
    $sst->add('shared string value ' . $i);
}
$addSec = microtime(true) - $t2;
$checksum = 0;
$checkMismatch = 0;
for ($i = 0; $i < $unique; $i += 999) {
    $s = $sst->get($i);
    if ($s !== 'shared string value ' . $i) {
        $checkMismatch++;
    }
    $checksum++;
}
echo "sharedStrings spill ({$unique} unique strings, in-memory budget 50000)\n";
printf("  spilled      : %s  count=%d\n", var_export($sst->spilled(), true), $sst->count());
printf("  elapsed      : %.2fs  (%.0f strings/s)\n", $addSec, $unique / max($addSec, 1e-9));
printf("  random reads : %d checked, %d mismatches\n", $checksum, $checkMismatch);
printf("  peak memory  : %s (whole process)\n", mb(memory_get_peak_usage(true)));
$sst->cleanup();

// ---------------------------------------------------------------- summary

echo "\nsummary\n";
printf("  write peak   : %s for %s rows\n", mb($peakAfterWrite), number_format($rowsArg));
printf("  read peak    : %s for %s rows\n", mb($readPeak), number_format($rowsArg));
if (!$keep) {
    foreach (glob($dir . '/*') ?: [] as $file) {
        @unlink($file);
    }
    @rmdir($dir);
} else {
    echo "  kept         : {$dir}\n";
}
