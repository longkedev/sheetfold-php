<?php

declare(strict_types=1);

namespace Sheetfold;

/**
 * Streaming xlsx reader: memory stays flat regardless of sheet size.
 *
 * Strategy:
 *   Pass 1: xl/workbook.xml + xl/_rels/workbook.xml.rels (tiny, read as strings) and
 *           xl/sharedStrings.xml, pull-parsed with XMLReader straight out of the zip and stored
 *           in a SharedStrings table that spills to disk when it gets too big.
 *   Pass 2: the chosen worksheet is pull-parsed with XMLReader through ZipStream; only one row
 *           is ever in memory, and the generator yields rows as they are parsed.
 */
final class Reader
{
    public const MAX_ROWS_PER_SHEET = 1048576;
    private const LIBXML_FLAGS = LIBXML_NONET | LIBXML_COMPACT | LIBXML_PARSEHUGE;

    /**
     * Stream the rows of a worksheet.
     *
     * @param string|resource|\SplFileInfo $input
     * @param array{sheet?: int|string, limit?: int, memoryLimitStrings?: int, memoryLimitBytes?: int} $options
     * @return \Generator<int, array{rowNumber: int, values: list<mixed>}>
     */
    public static function readRows($input, array $options = []): \Generator
    {
        $mat = self::materialize($input);
        return self::rowsFromPath($mat['path'], $options, $mat['cleanup']);
    }

    /**
     * List the worksheets of a workbook without reading any data. Chartsheets, dialog sheets
     * and macro sheets carry no cell grid and are skipped.
     *
     * @param string|resource|\SplFileInfo $input
     * @return list<array{name: string, entry: string}>
     */
    public static function listSheets($input): array
    {
        $mat = self::materialize($input);
        try {
            $zip = self::openZip($mat['path']);
            try {
                $out = [];
                foreach (self::sheetEntries($zip) as $sheet) {
                    if ($sheet['type'] === 'worksheet') {
                        $out[] = ['name' => $sheet['name'], 'entry' => $sheet['entry']];
                    }
                }
                return $out;
            } finally {
                $zip->close();
            }
        } finally {
            ($mat['cleanup'])();
        }
    }

    /**
     * Resolve every sheet of the package to { name, entry, type } using the root relationships
     * (officeDocument target) and the workbook's own relationships. Handles workbooks whose
     * parts are named or placed differently (xl/workbook2.xml, workbook.xml at the root, ...).
     *
     * @return list<array{name: string, entry: string, type: string}>
     */
    private static function sheetEntries(\ZipArchive $zip): array
    {
        [$workbookPath, $relsPath, $dir] = self::workbookParts($zip);
        $workbook = (string) $zip->getFromName($workbookPath);
        $rels = (string) $zip->getFromName($relsPath);
        $sheets = self::parseWorkbookSheets($workbook);
        $map = self::parseRelationships($rels);
        $prefix = $dir === '.' ? '' : $dir . '/';
        $out = [];
        foreach ($sheets as $i => $sheet) {
            $rel = $sheet['rId'] !== null && isset($map[$sheet['rId']]) ? $map[$sheet['rId']] : null;
            $type = 'worksheet';
            if ($rel !== null) {
                $relType = strtolower($rel['type']);
                if (str_ends_with($relType, '/chartsheet')) {
                    $type = 'chartsheet';
                } elseif (str_ends_with($relType, '/dialogsheet')) {
                    $type = 'dialogsheet';
                } elseif (str_ends_with($relType, '/macrosheet') || str_ends_with($relType, '/intlmacrosheet')) {
                    $type = 'macrosheet';
                }
            }
            $entry = $rel !== null && $rel['target'] !== ''
                ? self::resolveTarget($rel['target'], $dir)
                : $prefix . 'worksheets/sheet' . ($i + 1) . '.xml';
            $out[] = ['name' => $sheet['name'], 'entry' => $entry, 'type' => $type];
        }
        return $out;
    }

    /**
     * Locate the workbook part and its relationships file. The OPC spec puts the workbook path
     * in `_rels/.rels` (officeDocument relationship); files that omit it fall back to
     * `xl/workbook.xml`.
     *
     * @return array{0: string, 1: string, 2: string} [workbookPath, relsPath, baseDir]
     */
    private static function workbookParts(\ZipArchive $zip): array
    {
        $workbookPath = null;
        $rootRels = $zip->getFromName('_rels/.rels');
        if ($rootRels !== false) {
            foreach (self::parseRelationships($rootRels) as $rel) {
                if (str_ends_with(strtolower($rel['type']), '/officedocument') && $rel['target'] !== '') {
                    $candidate = ltrim(str_replace('\\', '/', $rel['target']), '/');
                    if ($zip->locateName($candidate) !== false) {
                        $workbookPath = $candidate;
                    }
                    break;
                }
            }
        }
        if ($workbookPath === null) {
            foreach (['xl/workbook.xml', 'workbook.xml'] as $candidate) {
                if ($zip->locateName($candidate) !== false) {
                    $workbookPath = $candidate;
                    break;
                }
            }
        }
        if ($workbookPath === null) {
            throw new SheetfoldException('sheetfold: no workbook part found in the package');
        }
        $dir = dirname($workbookPath);
        $relsPath = ($dir === '.' ? '' : $dir . '/') . '_rels/' . basename($workbookPath) . '.rels';
        return [$workbookPath, $relsPath, $dir];
    }

    /**
     * @param string|resource|\SplFileInfo $input
     * @return array{path: string, cleanup: callable}
     */
    private static function materialize($input): array
    {
        $path = null;
        $cleanup = static function (): void {
        };
        if (is_string($input)) {
            if (!is_file($input)) {
                throw new SheetfoldException("readRows: file not found: {$input}");
            }
            $path = $input;
        } elseif ($input instanceof \SplFileInfo) {
            $path = $input->getPathname();
        } elseif (is_resource($input)) {
            $tmp = tempnam(sys_get_temp_dir(), 'sheetfold-input-');
            if ($tmp === false) {
                throw new SheetfoldException('readRows: cannot create a temp file');
            }
            $out = fopen($tmp, 'wb');
            stream_copy_to_stream($input, $out);
            fclose($out);
            $path = $tmp;
            $cleanup = static function () use ($tmp): void {
                @unlink($tmp);
            };
        } else {
            throw new \TypeError('readRows: input must be a file path, SplFileInfo or stream resource');
        }

        try {
            self::assertSupported($path);
        } catch (\Throwable $e) {
            $cleanup();
            throw $e;
        }
        return ['path' => $path, 'cleanup' => $cleanup];
    }

    public static function assertSupported(string $path): void
    {
        $format = Format::detect($path);
        if (!Format::isSupported($format)) {
            throw new UnsupportedFormatException('sheetfold: ' . Format::message($path, $format), $format);
        }
    }

    private static function openZip(string $path): \ZipArchive
    {
        $zip = new \ZipArchive();
        $res = $zip->open($path, \ZipArchive::RDONLY);
        if ($res !== true) {
            throw new SheetfoldException("sheetfold: cannot open workbook {$path} (zip error {$res})");
        }
        return $zip;
    }

    private static function openEntry(\ZipArchive $zip, string $entry): \XMLReader
    {
        $fp = $zip->getStream($entry);
        if ($fp === false) {
            throw new SheetfoldException("sheetfold: missing entry {$entry}");
        }
        $reader = new \XMLReader();
        if (!$reader->open(ZipStream::uri($fp), null, self::LIBXML_FLAGS)) {
            fclose($fp);
            throw new SheetfoldException("sheetfold: cannot parse {$entry}");
        }
        return $reader;
    }

    /**
     * @param array{sheet?: int|string, limit?: int, memoryLimitStrings?: int, memoryLimitBytes?: int} $options
     * @return \Generator<int, array{rowNumber: int, values: list<mixed>}>
     */
    private static function rowsFromPath(string $path, array $options, callable $cleanup): \Generator
    {
        $sheet = $options['sheet'] ?? 0;
        $limit = $options['limit'] ?? PHP_INT_MAX;
        $memoryLimitStrings = $options['memoryLimitStrings'] ?? 300000;
        $memoryLimitBytes = $options['memoryLimitBytes'] ?? 50331648;

        $zip = null;
        $sst = null;
        $reader = null;
        try {
            $zip = self::openZip($path);

            [$workbookPath, $relsPath, $workbookDir] = self::workbookParts($zip);
            $workbook = (string) $zip->getFromName($workbookPath);
            $date1904 = (bool) preg_match('/<workbookPr\b[^>]*\bdate1904="(?:1|true)"/i', $workbook);

            $allSheets = self::sheetEntries($zip);
            $worksheets = array_values(array_filter($allSheets, static fn ($s) => $s['type'] === 'worksheet'));

            // resolve the worksheet entry
            $entry = null;
            if (is_int($sheet)) {
                if (!isset($worksheets[$sheet])) {
                    throw new SheetfoldException('sheetfold: sheet index ' . $sheet . ' out of range (workbook has ' . count($worksheets) . ' worksheets)');
                }
                $entry = $worksheets[$sheet]['entry'];
            } else {
                $found = null;
                foreach ($worksheets as $s) {
                    if ($s['name'] === $sheet) {
                        $found = $s;
                        break;
                    }
                }
                if ($found === null) {
                    foreach ($allSheets as $s) {
                        if ($s['name'] === $sheet) {
                            throw new SheetfoldException('sheetfold: sheet "' . $sheet . '" is a ' . $s['type'] . ', not a worksheet (it has no cells)');
                        }
                    }
                    $names = implode(', ', array_map(static fn ($s) => $s['name'], $worksheets));
                    throw new SheetfoldException('sheetfold: sheet "' . $sheet . '" not found (available: ' . $names . ')');
                }
                $entry = $found['entry'];
            }

            // shared strings (only when the workbook has them)
            $sst = new SharedStrings($memoryLimitStrings, $memoryLimitBytes);
            $sstEntry = self::sharedStringsEntry($zip, $workbookDir, basename($workbookPath));
            if ($sstEntry !== null) {
                $sstReader = self::openEntry($zip, $sstEntry);
                try {
                    while (true) {
                        if ($sstReader->nodeType === \XMLReader::ELEMENT && $sstReader->localName === 'si') {
                            $sst->add(Xml::textOf($sstReader->readOuterXml()));
                            if (!$sstReader->next()) {
                                break;
                            }
                        } elseif (!$sstReader->read()) {
                            break;
                        }
                    }
                } finally {
                    $sstReader->close();
                }
            }

            if ($limit <= 0) {
                return;
            }

            $emitted = 0;
            $lastRowNumber = 0;
            foreach (self::rowFragments($zip, $entry) as $fragment) {
                $row = self::parseRow($fragment, $sst, $lastRowNumber, $date1904);
                if ($row === null) {
                    continue;
                }
                $lastRowNumber = $row['rowNumber'];
                yield $row;
                if (++$emitted >= $limit) {
                    break;
                }
            }
        } finally {
            if ($sst !== null) {
                $sst->cleanup();
            }
            if ($zip !== null) {
                $zip->close();
            }
            $cleanup();
        }
    }

    /** @return list<array{name: string, rId: ?string}> */
    private static function parseWorkbookSheets(string $xml): array
    {
        $sheets = [];
        if (preg_match_all('/<sheet\b([^>]*?)\/?>/', $xml, $m)) {
            foreach ($m[1] as $attrs) {
                $sheets[] = [
                    'name' => Xml::attr($attrs, 'name') ?? 'Sheet' . (count($sheets) + 1),
                    'rId' => Xml::attr($attrs, 'r:id') ?? Xml::attr($attrs, 'id'),
                ];
            }
        }
        return $sheets;
    }

    /** @return array<string, array{target: string, type: string}> */
    private static function parseRelationships(string $xml): array
    {
        $rels = [];
        if (preg_match_all('/<Relationship\b([^>]*?)\/?>/', $xml, $m)) {
            foreach ($m[1] as $attrs) {
                $id = Xml::attr($attrs, 'Id');
                if ($id !== null) {
                    $rels[$id] = [
                        'target' => Xml::attr($attrs, 'Target') ?? '',
                        'type' => Xml::attr($attrs, 'Type') ?? '',
                    ];
                }
            }
        }
        return $rels;
    }

    /** Resolve a relationship target against the directory of the part that owns it. */
    private static function resolveTarget(string $target, string $baseDir): string
    {
        $target = str_replace('\\', '/', $target);
        if (str_starts_with($target, '/')) {
            $target = ltrim($target, '/');
        } elseif ($baseDir !== '.' && $baseDir !== '' && !str_starts_with($target, $baseDir . '/') && !str_starts_with($target, 'xl/')) {
            $target = $baseDir . '/' . preg_replace('~^\./~', '', $target);
        }
        if ($baseDir === '.' && str_starts_with($target, 'xl/') && !str_starts_with($target, './')) {
            return $target;
        }
        return $target;
    }

    /** Resolve xl/sharedStrings.xml through the workbook relationships (fallback: conventional path). */
    private static function sharedStringsEntry(\ZipArchive $zip, string $baseDir, string $workbookBase = 'workbook.xml'): ?string
    {
        $prefix = $baseDir === '.' ? '' : $baseDir . '/';
        $relsPath = $prefix . '_rels/' . $workbookBase . '.rels';
        $rels = $zip->getFromName($relsPath);
        if ($rels !== false) {
            foreach (self::parseRelationships($rels) as $rel) {
                if (str_ends_with(strtolower($rel['type']), '/sharedstrings') && $rel['target'] !== '') {
                    $candidate = self::resolveTarget($rel['target'], $baseDir);
                    if ($zip->locateName($candidate) !== false) {
                        return $candidate;
                    }
                }
            }
        }
        foreach ([$prefix . 'sharedStrings.xml', 'xl/sharedStrings.xml'] as $candidate) {
            if ($zip->locateName($candidate) !== false) {
                return $candidate;
            }
        }
        return null;
    }

    /** ISO 8601 date/time cell (t="d") -> Excel serial number in the workbook's date system. */
    private static function isoDateToSerial(string $raw, bool $date1904): int|float|string
    {
        try {
            $dt = new \DateTimeImmutable($raw);
        } catch (\Throwable) {
            return $raw;
        }
        // time-only value ("10:10:10"): fraction of a day, no date part
        if (preg_match('/^\d{1,2}:\d{2}(?::\d{2}(?:\.\d+)?)?$/', trim($raw))) {
            [$h, $m] = array_map('intval', explode(':', trim($raw)));
            $rest = substr_count(trim($raw), ':') === 2 ? (float) substr(trim($raw), strrpos(trim($raw), ':') + 1) : 0.0;
            return round(($h * 3600 + $m * 60 + $rest) / 86400, 10);
        }
        $utc = $dt->setTimezone(new \DateTimeZone('UTC'));
        $seconds = $utc->getTimestamp() + ((int) $utc->format('u')) / 1000000;
        $epoch = $date1904 ? 24107 : 25569; // serial of 1970-01-01
        $serial = $seconds / 86400 + $epoch;
        return round($serial, 10);
    }

    /**
     * Yield raw `<row ...>...</row>` (or self-closing `<row .../>`) fragments from a worksheet
     * entry, streaming in fixed-size chunks so memory is bounded by one row plus a chunk.
     *
     * This deliberately avoids XMLReader::readOuterXml(), which serialises every row subtree
     * back to text and costs ~4x more CPU than scanning for row boundaries on the decompressed
     * byte stream (cell text is XML-escaped, so a literal `</row>` can only be a real tag).
     *
     * @param \ZipArchive $zip
     * @return \Generator<int, string>
     */
    private static function rowFragments(\ZipArchive $zip, string $entry, int $chunkSize = 262144): \Generator
    {
        $fh = $zip->getStream($entry);
        if ($fh === false) {
            throw new SheetfoldException("sheetfold: cannot open {$entry}");
        }
        $buf = '';
        $pos = 0;
        $eof = false;
        try {
            while (true) {
                $start = strpos($buf, '<row', $pos);
                if ($start === false) {
                    if ($eof) {
                        return;
                    }
                    // '<row' could straddle the chunk boundary: keep the last 3 bytes
                    $buf = strlen($buf) > 3 ? substr($buf, -3) : $buf;
                    $pos = 0;
                    $chunk = fread($fh, $chunkSize);
                    if ($chunk === false || $chunk === '') {
                        $eof = true;
                        continue;
                    }
                    $buf .= $chunk;
                    continue;
                }
                $next = $buf[$start + 4] ?? '';
                if ($next === '') {
                    if ($eof) {
                        return;
                    }
                    $buf = substr($buf, $start);
                    $pos = 0;
                    $chunk = fread($fh, $chunkSize);
                    if ($chunk === false || $chunk === '') {
                        $eof = true;
                        continue;
                    }
                    $buf .= $chunk;
                    continue;
                }
                if ($next !== ' ' && $next !== "\t" && $next !== "\r" && $next !== "\n" && $next !== '>' && $next !== '/') {
                    // e.g. <rowBreaks> — not a row element
                    $pos = $start + 4;
                    continue;
                }
                $gt = strpos($buf, '>', $start);
                if ($gt === false) {
                    if ($eof) {
                        return;
                    }
                    $buf = substr($buf, $start);
                    $pos = 0;
                    $chunk = fread($fh, $chunkSize);
                    if ($chunk === false || $chunk === '') {
                        $eof = true;
                        continue;
                    }
                    $buf .= $chunk;
                    continue;
                }
                if ($buf[$gt - 1] === '/') {
                    yield substr($buf, $start, $gt - $start + 1);
                    $pos = $gt + 1;
                    continue;
                }
                $close = strpos($buf, '</row>', $gt);
                if ($close === false) {
                    if ($eof) {
                        return;
                    }
                    $buf = substr($buf, $start);
                    $pos = 0;
                    $chunk = fread($fh, $chunkSize);
                    if ($chunk === false || $chunk === '') {
                        $eof = true;
                        continue;
                    }
                    $buf .= $chunk;
                    continue;
                }
                $frag = substr($buf, $start, $close + 6 - $start);
                $pos = $close + 6;
                yield $frag;
            }
        } finally {
            fclose($fh);
        }
    }

    /** @return array{rowNumber: int, values: list<mixed>}|null */
    private static function parseRow(string $fragment, SharedStrings $sst, int $prevRowNumber, bool $date1904 = false): ?array
    {
        $start = strpos($fragment, '<row');
        if ($start === false) {
            return null;
        }
        $fragment = substr($fragment, $start);
        if (!preg_match('/^<row\b([^>]*?)\/?>/s', $fragment, $m)) {
            return null;
        }
        $rowNumber = (int) (Xml::attr($m[1], 'r') ?? 0);
        if ($rowNumber <= 0) {
            $rowNumber = $prevRowNumber + 1;
        }
        $values = [];
        if (!str_ends_with($m[0], '/>')) {
            if (preg_match_all('/<c\b([^>]*?)(?:\/>|>(.*?)<\/c>)/s', $fragment, $cells, PREG_SET_ORDER)) {
                $nextCol = 0;
                foreach ($cells as $cell) {
                    $attrs = $cell[1];
                    $inner = $cell[2] ?? '';
                    $ref = null;
                    $type = null;
                    if (preg_match_all('/(?:^|\s)([A-Za-z_:][\w:.-]*)="([^"]*)"/', $attrs, $am, PREG_SET_ORDER)) {
                        foreach ($am as $a) {
                            if ($a[1] === 'r') {
                                $ref = $a[2];
                            } elseif ($a[1] === 't') {
                                $type = $a[2];
                            }
                        }
                    }
                    $index = $ref !== null ? Xml::columnIndex($ref) : $nextCol;
                    $nextCol = $index + 1;
                    $has = false;
                    $value = null;
                    if ($type === 'inlineStr') {
                        $value = Xml::textOf($inner);
                        $has = true;
                    } elseif (($vStart = strpos($inner, '<v>')) !== false && ($vEnd = strpos($inner, '</v>', $vStart + 3)) !== false) {
                        $raw = Xml::decodeText(substr($inner, $vStart + 3, $vEnd - $vStart - 3));
                        if ($type === 's') {
                            $value = $sst->get((int) $raw);
                            $has = true;
                        } elseif ($type === 'd') {
                            $value = self::isoDateToSerial($raw, $date1904);
                            $has = true;
                        } elseif ($type === 'b') {
                            $value = $raw === '1' || $raw === 'true';
                            $has = true;
                        } elseif ($type === 'e' || $type === 'str') {
                            $value = $raw;
                            $has = true;
                        } elseif ($raw === '') {
                            $value = '';
                            $has = true;
                        } elseif (is_numeric($raw)) {
                            $value = $raw + 0;
                            $has = true;
                        } else {
                            $value = $raw;
                            $has = true;
                        }
                    }
                    if ($has) {
                        $values[$index] = $value;
                    }
                }
            }
        }
        if ($values) {
            $max = max(array_keys($values));
            $padded = [];
            for ($i = 0; $i <= $max; $i++) {
                $padded[$i] = $values[$i] ?? null;
            }
            $values = $padded;
        }
        return ['rowNumber' => $rowNumber, 'values' => $values];
    }
}
