# sheetfold-php

Bounded-memory xlsx streaming for PHP, with **automatic splitting into parts (files & sheets)**, a manifest, and row-level addressing for error receipts. Reads and writes the **same `sheetfold/1` part sets** as the Node.js edition [`sheetfold`](https://github.com/longkedev/sheetfold), so a set written by one runtime can be imported by the other.

> The pain it targets: importing/exporting millions of rows without hitting `memory_limit`, and without a human manually cutting one big file into fixed-size chunks and importing them one by one.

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
bin/sheetfold split big.csv --out ./out --rows-per-file 500000 --rows-per-sheet 200000
bin/sheetfold verify ./out/manifest.json     # hashes, sizes, row counts, index continuity
bin/sheetfold read ./out/part-0001.xlsx --limit 5
```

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
php test/run.php                              # 18 tests, no PHPUnit required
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
