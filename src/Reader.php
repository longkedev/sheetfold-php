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
     * List the sheets of a workbook without reading any worksheet data.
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
                $workbook = (string) $zip->getFromName('xl/workbook.xml');
                $rels = (string) $zip->getFromName('xl/_rels/workbook.xml.rels');
                $sheets = self::parseWorkbookSheets($workbook);
                $map = self::parseRelationships($rels);
                $out = [];
                foreach ($sheets as $i => $sheet) {
                    $target = $sheet['rId'] !== null && isset($map[$sheet['rId']]) ? $map[$sheet['rId']] : null;
                    $out[] = [
                        'name' => $sheet['name'],
                        'entry' => $target !== null ? self::resolveTarget($target) : 'xl/worksheets/sheet' . ($i + 1) . '.xml',
                    ];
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

            $workbook = (string) $zip->getFromName('xl/workbook.xml');
            $rels = (string) $zip->getFromName('xl/_rels/workbook.xml.rels');
            $sheets = self::parseWorkbookSheets($workbook);
            $map = self::parseRelationships($rels);

            // resolve the worksheet entry
            $entry = null;
            if (is_int($sheet)) {
                $ordered = [];
                foreach ($sheets as $i => $s) {
                    $target = $s['rId'] !== null && isset($map[$s['rId']]) ? $map[$s['rId']] : null;
                    $ordered[] = $target !== null ? self::resolveTarget($target) : 'xl/worksheets/sheet' . ($i + 1) . '.xml';
                }
                if (!isset($ordered[$sheet])) {
                    throw new SheetfoldException('sheetfold: sheet index ' . $sheet . ' out of range (workbook has ' . count($ordered) . ' sheets)');
                }
                $entry = $ordered[$sheet];
            } else {
                $found = null;
                foreach ($sheets as $s) {
                    if ($s['name'] === $sheet) {
                        $found = $s;
                        break;
                    }
                }
                if ($found === null) {
                    $names = implode(', ', array_map(static fn ($s) => $s['name'], $sheets));
                    throw new SheetfoldException('sheetfold: sheet "' . $sheet . '" not found (available: ' . $names . ')');
                }
                $target = $found['rId'] !== null && isset($map[$found['rId']]) ? $map[$found['rId']] : null;
                $entry = $target !== null ? self::resolveTarget($target) : 'xl/worksheets/sheet1.xml';
            }

            // shared strings (only when the workbook has them)
            $sst = new SharedStrings($memoryLimitStrings, $memoryLimitBytes);
            if ($zip->locateName('xl/sharedStrings.xml') !== false) {
                $sstReader = self::openEntry($zip, 'xl/sharedStrings.xml');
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
                $row = self::parseRow($fragment, $sst, $lastRowNumber);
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

    /** @return array<string, string> */
    private static function parseRelationships(string $xml): array
    {
        $rels = [];
        if (preg_match_all('/<Relationship\b([^>]*?)\/?>/', $xml, $m)) {
            foreach ($m[1] as $attrs) {
                $id = Xml::attr($attrs, 'Id');
                $target = Xml::attr($attrs, 'Target');
                if ($id !== null && $target !== null) {
                    $rels[$id] = $target;
                }
            }
        }
        return $rels;
    }

    private static function resolveTarget(string $target): string
    {
        if (str_starts_with($target, '/')) {
            return substr($target, 1);
        }
        if (str_starts_with($target, 'xl/')) {
            return $target;
        }
        return 'xl/' . preg_replace('~^\./~', '', $target);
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
    private static function parseRow(string $fragment, SharedStrings $sst, int $prevRowNumber): ?array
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
                        $raw = Xml::decode(substr($inner, $vStart + 3, $vEnd - $vStart - 3));
                        if ($type === 's') {
                            $value = $sst->get((int) $raw);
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
