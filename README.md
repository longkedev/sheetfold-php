# sheetfold-php

Bounded-memory xlsx streaming for PHP, with **automatic splitting into parts (files & sheets)**, a manifest, and row-level addressing for error receipts. Reads and writes the **same `sheetfold/1` part sets** as the Node.js edition [`sheetfold`](https://github.com/longkedev/sheetfold), so a set written by one runtime can be imported by the other.

> The pain it targets: importing/exporting millions of rows without hitting `memory_limit`, and without a human manually cutting one big file into fixed-size chunks and importing them one by one.

## Install

Requires **PHP 8.1+** with `ext-zip`, `ext-xmlreader`, `ext-json` and `ext-zlib` (`ext-mbstring` is optional, used to truncate cells at Excel's 32,767-character limit by UTF-8 characters instead of bytes). No Composer dependencies.

```bash
# Not on Packagist yet — install from GitHub:
composer config repositories.sheetfold-php vcs https://github.com/longkedev/sheetfold-php
composer require longkedev/sheetfold-php:@dev
# once published: composer require longkedev/sheetfold-php
```

Without Composer, register the bundled autoloader:

```php
spl_autoload_register(static function (string $class): void {
    if (str_starts_with($class, 'Sheetfold\\')) {
        require __DIR__ . '/sheetfold-php/src/' . str_replace('\\', '/', substr($class, 10)) . '.php';
    }
});
require __DIR__ . '/sheetfold-php/src/functions.php';
```

## Quick start

```php
use function Sheetfold\{writeChunks, importSet, locateRow};

// Export: 1,000,000 rows -> part-0001.xlsx, part-0002.xlsx + manifest.json
$manifest = writeChunks($rows, [
    'outDir'       => './out',
    'rowsPerFile'  => 500_000,
    'rowsPerSheet' => 200_000,
    'header'       => ['id', 'name', 'city', 'amount'],
]);

// Import: read all parts back as one ordered stream of rows
foreach (importSet('./out/manifest.json') as $row) {
    // $row['index']     : 0-based global row index across all parts
    // $row['rowNumber'] : row number inside its own sheet
    // $row['part']      : which part file the row lives in
    // $row['sheet']     : which sheet inside that part
    // $row['values']    : list<mixed>
}
```

```bash
php bin/sheetfold split big.csv --out ./out --rows-per-file 500000 --rows-per-sheet 200000
php bin/sheetfold verify ./out/manifest.json     # hashes, sizes, row counts, index continuity
php bin/sheetfold read ./out/part-0001.xlsx --limit 5
```

With Composer installed the binary is `vendor/bin/sheetfold`.

## Usage

### 1. Split a CSV / JSONL file into importable parts (CLI, no code)

```bash
php bin/sheetfold split orders.csv \
  --out ./orders-parts \
  --rows-per-file 500000 \
  --rows-per-sheet 200000

# output:
# rows      : 1000000
# parts     : 2
# sheets    : 6
# bytes     : 86097000
# elapsed   : 18.7s
# manifest  : /abs/path/orders-parts/manifest.json
```

The first row of a CSV is used as the header (written as row 1 of every sheet, excluded from data counts). Pass `--no-header` for a headerless CSV. `.tsv` input is split on tabs automatically; `.jsonl` / `.ndjson` / `.json` input is read one JSON array or object per line (object keys of the first line become the header). `--format csv|jsonl` overrides the extension. The input and every output are streamed through temp files; memory does not grow with the row count.

### 2. Export rows from your application

`writeChunks(iterable $rows, array $options): array` accepts arrays, generators, iterators or any `Traversable` yielding a list of cell values, writes the part files and `manifest.json`, and returns the manifest array:

```php
use function Sheetfold\writeChunks;

function orderRows(PDO $pdo, int $batch = 5000): Generator
{
    $lastId = 0;
    for (;;) {
        $stmt = $pdo->prepare(
            'SELECT id, customer, city, amount, created_at
               FROM orders WHERE id > ? ORDER BY id LIMIT ' . $batch
        );
        $stmt->execute([$lastId]);
        $rows = $stmt->fetchAll(PDO::FETCH_NUM);
        if ($rows === []) {
            return;
        }
        foreach ($rows as $r) {
            $lastId = (int) $r[0];
            // PDO often returns numeric columns as strings — cast if you want numeric cells.
            yield [(int) $r[0], (string) $r[1], (string) $r[2], (float) $r[3], $r[4]];
        }
    }
}

$manifest = writeChunks(orderRows($pdo), [
    'outDir'       => './export/orders',
    'header'       => ['id', 'customer', 'city', 'amount', 'created_at'],
    'rowsPerFile'  => 500_000,   // close a part file at 500k data rows
    'rowsPerSheet' => 200_000,   // start a new worksheet inside it every 200k rows
    'onProgress'   => static function (array $p): void {
        fwrite(STDERR, sprintf("%d rows, %d part(s) open\n", $p['rows'], $p['parts']));
    },
]);

printf("%d rows in %d part(s)\n", $manifest['totalRows'], count($manifest['parts']));
foreach ($manifest['parts'] as $part) {
    printf("  %s: %d rows, %d bytes, %d sheet(s)\n", $part['file'], $part['rows'], $part['bytes'], count($part['sheets']));
}
```

Cell value handling on write:

| PHP value | Written as |
|---|---|
| `int` | numeric cell |
| finite `float` | numeric cell (`INF`/`NAN` are skipped) |
| `bool` | boolean cell (`t="b"`) |
| `DateTimeInterface` (`DateTime`, `DateTimeImmutable`, Carbon, …) | Excel serial number with a `yyyy-mm-dd hh:mm:ss` format applied |
| `string`, `Stringable` object, other scalars | inline string (`t="inlineStr"`), truncated to Excel's 32,767-character limit |
| `null`, `''` | empty cell (omitted from XML) |
| other arrays / objects | `TypeError` |

A numeric string such as `'42'` stays a string (it is written as `inlineStr` and reads back as a string); cast to `int`/`float` first if you want a number. Rows may have different lengths and the `header` need not match the data width. Each part stays at or below `rowsPerFile` rows; a sheet is closed when it reaches `rowsPerSheet` rows or when its part file is closed. If a row source or value throws mid-write, the current part is aborted and its partial file is removed; no `manifest.json` is written.

### 3. Read an existing `.xlsx` / `.xlsm` without loading it

```php
use function Sheetfold\{readRows, listSheets};

foreach (listSheets('big.xlsx') as $sheet) {
    echo $sheet['name'], "\t", $sheet['entry'], "\n";
    // ['name' => 'Sheet1', 'entry' => 'xl/worksheets/sheet1.xml']
}

foreach (readRows('big.xlsx', ['sheet' => 'Sheet1', 'limit' => 5]) as $row) {
    var_dump($row['rowNumber'], $row['values']);
}

// whole sheet, bounded memory
$count = 0;
foreach (readRows('big.xlsx', ['sheet' => 0]) as $row) {
    $count++;
    // ... handle $row['values']
}
```

`$row` is `['rowNumber' => int, 'values' => list<mixed>]`:

- `values` is a **list padded with `null`** up to the highest populated column of that row; empty cells inside the row are `null`. Missing trailing cells are not included. Check cells with `$row['values'][$i] ?? null`.
- Numbers come back as `int` or `float`, booleans as `bool`, inline/shared strings as `string`.
- Dates come back as **Excel serial numbers** (a float), both for numeric date cells and ISO 8601 `t="d"` cells; number formats are not applied on read. Convert with `\PhpOffice\PhpSpreadsheet\Shared\Date::excelToDateTimeObject()` or your own epoch math if needed.
- Error values (`#DIV/0!`, `#N/A`, …) come back as strings; formula cells yield their cached value (formulas and styles are not preserved).
- `rowNumber` is the **original 1-based sheet row number**, so sparse sheets keep their real positions (a single cell at row 1,048,576 yields one row with `rowNumber: 1048576`, not a million rows).
- A `readRows` call is a generator: if you `break` early, the generator is destroyed and its `finally` block closes the zip, frees the shared-string spill file and removes any input temp copy. If you keep the generator in a variable, `unset($gen)` when done.

`$input` may be a file path, a `SplFileInfo`, or a stream resource (`fopen(...)`, `php://input`, an S3/HTTP stream wrapper). Resources are copied once to a temp file because reading needs two passes over the zip. Sheet selection: `sheet => 0` (default) is the first worksheet, or pass the exact worksheet name; chartsheets, dialog sheets and macro sheets are not listed and reading one by name throws a descriptive `Sheetfold\SheetfoldException`.

### 4. Re-import a part set as one logical table

```php
use Sheetfold\ImportSet;
use Sheetfold\UnsupportedFormatException;
use function Sheetfold\{importSet, verifySet, locateRow};

$manifestPath = './out/manifest.json';

$problems = verifySet($manifestPath);           // list<string>, empty = OK
if ($problems !== []) {
    throw new RuntimeException('part set is damaged: ' . implode('; ', $problems));
}

$manifest = ImportSet::loadManifest($manifestPath);
$errors = [];

foreach (importSet($manifestPath) as $row) {
    try {
        $stmt->execute($row['values']);
    } catch (Throwable $e) {
        // locateRow maps a global row index back to part / sheet / rowNumber
        $where = locateRow($manifest, $row['index']);
        $errors[] = [
            'index'     => $row['index'],
            'part'      => $where['part'] ?? null,
            'sheet'     => $where['sheet'] ?? null,
            'rowNumber' => $where['rowNumber'] ?? null,
            'error'     => $e->getMessage(),
        ];
    }
}

file_put_contents('import-errors.json', json_encode($errors, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
printf("checked %d rows, %d failed\n", $manifest['totalRows'], count($errors));
```

`importSet($manifestOrPath, $options)` accepts a manifest path or a decoded manifest array, and yields `['index' => int, 'rowNumber' => int, 'values' => list<mixed>, 'part' => string, 'sheet' => string]`:

| Option | Default | Meaning |
|---|---|---|
| `verify` | `false` | Verify each part's sha256 before reading it (throws `SheetfoldException` on mismatch). |
| `baseDir` | directory of the manifest (or `getcwd()` for an array manifest) | Where the `part-*.xlsx` files live. |
| `skipHeader` | `$manifest['hasHeader'] ?? false` | Skip row 1 of each sheet (the header). Set `false` to receive header rows as data. |
| `readOptions` | `[]` | Extra options forwarded to `Reader::readRows` for each sheet (`memoryLimitStrings`, `memoryLimitBytes`). Do not pass `sheet`; it is set per segment. |

`verifySet($manifestOrPath): array` checks that every part file exists, matches its recorded byte size and sha256, and that `totalRows` equals the sum of part row counts. It returns a list of human-readable problems (empty means OK); the `sheetfold verify` CLI additionally streams every row to confirm index continuity. `locateRow(array $manifest, int $index): ?array` returns `['part' => ..., 'sheet' => ..., 'rowNumber' => ...]` or `null`; `rowNumber` is the row number inside that part's sheet — exactly what an error receipt needs so an operator can open the right workbook at the right row.

`importSet` reads parts sequentially in manifest order (one row in memory at a time). To stream just one part directly, use `readRows('part-0001.xlsx', ['sheet' => 'Sheet1'])`.

### 5. Low-level helpers

| Function / class | Purpose |
|---|---|
| `Sheetfold\parseCsv($source, ['delimiter' => ','])` | Generator of `list<string>` from a stream resource or a string. Handles quotes, doubled quotes, embedded newlines, CRLF and a UTF-8 BOM. |
| `Sheetfold\Format::detect(string $path): string` | Real format from magic bytes: `xlsx`, `xlsm`, `xls`, `xlsb`, `ods`, `csv`, `tsv`, `html`, `rtf`, `spreadsheetml`, `xml`, `docx`, `pptx`, `zip`, `ole2`, `empty`, `binary`, …. |
| `Sheetfold\SharedStrings` | Shared-string table used internally; constructor `new SharedStrings(int $limitStrings = 300000, int $limitBytes = 50331648)`; methods `add(string)`, `get(int): ?string`, `count()`, `spilled()`, `cleanup()`. Spills to a temp file when over budget. |
| `Sheetfold\ImportSet::loadManifest($path)`, `segments($manifest)`, `sha256File($path)` | Manifest loading, flattened sheet segments, file hashing. |
| `Sheetfold\Reader`, `Sheetfold\Writer`, `Sheetfold\PartWriter` | Class-level equivalents of the helper functions if you prefer static calls. |

### 6. Errors and unsupported formats

- **`Sheetfold\UnsupportedFormatException`** (extends `SheetfoldException`) is thrown for `.xls`, `.xlsb`, `.ods`, and files whose real content is HTML / RTF / CSV / XML renamed to `.xls`; its readonly property `$e->format` holds the detected format, and the message explains how to convert (`soffice --headless --convert-to xlsx`). Catch it to branch:

```php
try {
    foreach (readRows($upload) as $row) { /* ... */ }
} catch (UnsupportedFormatException $e) {
    http_response_code(415);
    echo json_encode(['error' => 'unsupported', 'format' => $e->format, 'hint' => $e->getMessage()]);
}
```

- **`Sheetfold\SheetfoldException`** covers missing files, a missing workbook part, a bad sheet name/index, a bad manifest or a corrupt zip package.
- **`TypeError`** is thrown for invalid argument types (e.g. `writeChunks` row not an array, a cell value that is an array, `parseCsv` source neither string nor resource).
- To inspect a format without exceptions call `Sheetfold\Format::detect($path)` first. See "Formats" below for the full read/refuse table.

See the [Manifest format](#manifest-format-sheetfold1) section for the exact `manifest.json` schema shared with the Node.js edition.

## CLI reference

```bash
php bin/sheetfold split <input.csv|input.tsv|input.jsonl> [options]
  --out <dir>             output directory (default: <input>-sheetfold)
  --rows-per-file <n>     max data rows per xlsx file (default 500000)
  --rows-per-sheet <n>    max data rows per worksheet (default 500000)
  --prefix <name>         file prefix, produces <name>-0001.xlsx (default "part")
  --sheet-name <name>     base sheet name (default "Sheet1"; later sheets get _2, _3, …)
  --level <0-9>           deflate level (default 1; 0 = store)
  --format <csv|jsonl>    force input format (default: by extension; .tsv = tab CSV)
  --no-header             CSV has no header row

php bin/sheetfold read <file.xlsx> [--sheet <name|index>] [--limit <n>] [--json]
  tab-separated rows to stdout; --json prints one JSON array per row;
  a summary line ("rows: N") goes to stderr

php bin/sheetfold sheets <file.xlsx>
  prints "<sheet name>\t<zip entry>" for each worksheet

php bin/sheetfold verify <manifest.json>
  checks sizes, sha256 and reads every row to confirm gap-free indexes;
  exits 1 with "FAIL …" lines on any problem
```

## Common recipes

**Replacing the manual split-and-import workflow.** Run `bin/sheetfold split` on the CSV/JSONL export from the old system, keep `manifest.json` together with the `part-*.xlsx` files, and let the importer call `importSet` once. It recovers the original global order, so the importer needs no "which file was I on?" state; `verifySet` tells you whether a part was truncated or altered in transit.

**Error receipts an operator can act on.** Record `{ index, part, sheet, rowNumber }` for each rejected row, either from the `importSet` row itself or via `locateRow`. `part` + `sheet` + `rowNumber` open the exact cell in the split workbook; `index` is the row's position in the original unsplit table.

```php
use function Sheetfold\importSet;

$out = fopen('rejected.csv', 'wb');
fputcsv($out, ['index', 'part', 'sheet', 'rowNumber', 'error']);
foreach (importSet('./out/manifest.json') as $row) {
    if (($error = validateRow($row['values'])) !== null) {
        fputcsv($out, [$row['index'], $row['part'], $row['sheet'], $row['rowNumber'], $error]);
    }
}
fclose($out);
```

**Cross-runtime handoff.** `sheetfold-php` and the Node.js edition [`sheetfold`](https://github.com/longkedev/sheetfold) read and write the same `sheetfold/1` manifest and the same part files. A PHP exporter can feed a Node importer (or the reverse) with no conversion step — ship `manifest.json` and the `part-*.xlsx` files together and keep their relative layout (use `baseDir` if you relocate them).

**Tuning memory.** Peak memory is flat with row count (about 2 MB for the 1M-row benchmark at a 128 MB `memory_limit`). The only growth vector is the number of *unique* shared strings in an input workbook: lower `memoryLimitStrings` / `memoryLimitBytes` in `readRows` options to spill the shared-string table to the temp directory sooner. `writeChunks` never builds a shared-string table at all (it writes inline strings). Streams passed to `readRows` are copied once to a temp file because the zip is read in two passes; pass a file path to avoid that copy.

## What's in the box

| Piece | What it does |
|---|---|
| `readRows($input, $options)` | Streams rows out of any `.xlsx` / `.xlsm` (Excel, WPS, ExcelJS, PhpSpreadsheet, LibreOffice files; shared strings included). Never loads the worksheet; memory is one row plus a 256 KB chunk. Handles CDATA sections, ISO 8601 date cells (`t="d"`), rich-text runs and phonetic runs. |
| `SharedStrings` | Shared-string table that spills to a temp file once it exceeds a budget, so high-cardinality columns no longer mean OOM. |
| `writeChunks($rows, $options)` | Streams rows into `.xlsx` parts. Writes `inlineStr` only (no shared-string table at all) and builds the zip from per-sheet temp files. |
| `importSet($manifest)` | Reads every part of a manifest as one logical stream with global `index` and original `rowNumber`. |
| `verifySet($manifest)`, `locateRow($manifest, $index)` | Integrity check (sha256 + sizes + counts) and index → `{ part, sheet, rowNumber }` for error receipts. |
| `parseCsv($source)` | Streaming CSV parser (quotes, doubled quotes, embedded newlines, CRLF, BOM). |
| `bin/sheetfold` | `split` / `read` / `sheets` / `verify`. |

## Requirements

- PHP **8.1+**
- `ext-zip`, `ext-xmlreader`, `ext-json`, `ext-zlib` (bundled with most builds)
- `ext-mbstring` optional (used to truncate cells at Excel's 32,767-character limit)

No Composer dependencies. `composer.json` is provided for PSR-4 autoloading and the `bin` entry.

## Benchmark

`php -d memory_limit=128M bench/bench.php` — 1,000,000 rows × 12 columns, mixed types, 3 unique strings per row, PHP 8.3.20 on macOS x64, 128 MB memory limit:

| Phase | Time | Throughput | Peak memory | Output |
|---|---|---|---|---|
| Write (split 2 parts, 5 sheets) | 20–21 s | ~48–50k rows/s | **2.0 MB** | 82.0 MB (86 B/row) |
| Verify (`verifySet`) | 0.6 s | — | — | 2 parts, hashes OK |
| Read back (`importSet`) | 28–36 s* | 28–36k rows/s | **2.0 MB** | 1,000,000 rows, 0 mismatches |
| Shared strings, 1M unique (50k budget) | 6–7 s | ~140–180k strings/s | 15.4 MB | spilled to disk, lookups OK |

\* Timings vary with host load (shared 8-core machine). Peak memory is flat at ~2 MB regardless of row count; it is not a multiple of the data size. The 128 MB `memory_limit` is never approached.

Interop checks:

- Generated parts pass `unzip -t`.
- `openpyxl` (independent implementation) opens them and reads the expected sheets and values.
- ExcelJS reads them; PHP reads part sets written by the Node.js edition (`test/InteropTest.php`, fixture in `test/fixtures/js-set`).
- **Microsoft Excel 16.115** opens a generated workbook with dates, inline strings, control characters, emoji and sparse cells without a repair prompt.
- **LibreOffice 25.2 Calc** opens a 100k-row split (25,000-row sheets) and re-saves it: 360,024 cells compared against the original, 0 differences.

## Real-world conformance

Tested against 53 real-world `.xlsx` files (the public regression corpora of `tafia/calamine` and `qax-os/excelize`: Excel/WPS/LibreOffice exports, merged cells, shared formulas, rich text, error values, dates, chartsheets, non-standard package layouts):

- **46/53 matched openpyxl cell-for-cell** (sheet names, values, dates normalised as serials, booleans, error strings), including a 1,638-row / 15,770-cell real dataset. 0 mismatches.
- **7/53 were skipped by the oracle** (openpyxl itself fails or times out on them: invalid workbook relationship, corrupt zip local header, huge sparse ranges). sheetfold read all 7 with plausible values; the Node edition agrees on 6 of 7 (the seventh is a deliberately corrupted zip: libzip tolerates it, fflate does not).
- **LibreOffice-generated files**: a 100,000-row `.xlsx` written by LibreOffice (shared strings, styles, dates) reads back with 100,001 rows and exact checksum in 4.6 s at 8 MB peak memory.

Bugs this testing found and fixed: CDATA sections in `<t>`/`<v>` were returned literally; ISO 8601 `t="d"` cells were strings instead of serials (now converted, including `date1904` and time-only values); chartsheets were listed/read as worksheets (now skipped by `listSheets`, clear error when read by name); workbooks whose part is not `xl/workbook.xml` (renamed `workbook2.xml`, root-level `workbook.xml`) were rejected.

## Formats: what is read, what is refused, and why

| Input | Behaviour |
|---|---|
| `.xlsx` / `.xlsm` | **Read.** Both are the same OOXML zip (`xl/workbook.xml` + worksheets); `.xlsm` macro parts are simply ignored. |
| `.xls` (Excel 97-2003, BIFF8) | **Refused** with `UnsupportedFormatException` (`->format === 'xls'`). Different binary container (OLE2 + BIFF records) and capped at **65,536 rows × 256 columns** — it cannot hold the data this library exists for. Convert once: `soffice --headless --convert-to xlsx`. |
| `.xlsb` | **Refused.** OOXML zip, but worksheets are binary BIFF12 records, not XML. |
| `.ods` | **Refused (not yet).** Zip + `content.xml`; demand is thin. Convert with `soffice --convert-to xlsx`. |
| HTML / RTF / XML / CSV / TSV renamed to `.xls` | **Detected and refused** with the real format in the message. These are the classic exports of old ERP/BI systems. CSV/TSV should go through `parseCsv` or `bin/sheetfold split`. |

The format is detected from magic bytes (and the zip central directory), never from the extension, so a mislabelled file produces an actionable error instead of an empty result. `Sheetfold\Format::detect($path)` is available for callers that want to branch on it.

## Honest limitations (v0.1)

- **`.xlsx` / `.xlsm` only** — `.xls`, `.xlsb`, `.ods` are detected and rejected with a conversion hint (see above).
- **Values only** — no styles, charts, images, merged cells, formula preservation. Dates are read back as serial numbers (numeric cells and ISO 8601 `t="d"` cells alike); dates written by `writeChunks` are serial numbers with a date format applied.
- **Chartsheets / dialog sheets / macro sheets are not worksheets** — `listSheets` skips them; reading one by name raises an error. Sparse rows keep their original `rowNumber`, so a single cell at row 1,048,576 costs one row, not a million.
- **Strings are truncated at 32,767 chars** (Excel's cell limit); longer input is truncated, not rejected.
- **Splitting is per sheet part**, not aware of Excel's 1,048,576-row hard limit; keep `rowsPerSheet` ≤ 1,048,576.
- **Reading a part twice** — one pass for `sharedStrings.xml` (if present), one for the worksheet. Input paths or streams are supported; streams are copied to a temp file first.
- **No real-world Excel/WPS interop test in CI yet** — verified with `unzip -t`, `openpyxl` and ExcelJS.
- **PHP 8.1+ only** (readonly properties, enums-era syntax); not tested on PHP 7.x.

## Development

```bash
composer validate --no-check-publish
php test/run.php                              # 23 tests, no PHPUnit required
php -d memory_limit=128M bench/bench.php      # 1M rows
php -d memory_limit=128M bench/bench.php 200000 --keep
```

## Manifest format (`sheetfold/1`)

Shared with the Node.js edition; both implementations read and write it:

```json
{
  "format": "sheetfold/1",
  "version": "0.1.0",
  "createdAt": "2026-12-31T02:23:19.911Z",
  "rowsPerFile": 500000,
  "rowsPerSheet": 200000,
  "hasHeader": true,
  "columns": ["id", "name"],
  "totalRows": 1000000,
  "parts": [
    {
      "file": "part-0001.xlsx",
      "bytes": 41000000,
      "sha256": "…",
      "rows": 500000,
      "sheets": [
        { "name": "Sheet1", "entry": "xl/worksheets/sheet1.xml", "rows": 200000, "startIndex": 0, "firstDataRow": 2 }
      ]
    }
  ]
}
```

## License

MIT
