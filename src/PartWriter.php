<?php

declare(strict_types=1);

namespace Sheetfold;

/**
 * One xlsx part under construction: sheets are streamed to temp XML files (plain fwrite, no DOM)
 * and appended to the zip as they close, so memory does not grow with rows or unique strings.
 */
final class PartWriter
{
    private \ZipArchive $zip;
    private string $tmpDir;
    private int $sheetSeq = 0;
    /** @var resource|null */
    private $fh = null;
    private string $buf = '';
    private bool $closed = false;

    /** @var list<array{name: string, entry: string, rows: int, startIndex: int, firstDataRow: int}> */
    public array $sheets = [];
    public int $rows = 0;
    /** @var array{name: string, entry: string, tmp: string, rows: int, startIndex: int, firstDataRow: int}|null */
    public ?array $current = null;

    private const FLUSH_AT = 262144;
    private const WORKSHEET_PROLOG = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        . '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData>';
    private const WORKSHEET_EPILOG = '</sheetData></worksheet>';

    public function __construct(private string $path, private int $level = 1, private bool $compress = true)
    {
        $zip = new \ZipArchive();
        $res = $zip->open($path, \ZipArchive::CREATE | \ZipArchive::OVERWRITE);
        if ($res !== true) {
            throw new SheetfoldException("writeChunks: cannot create {$path} (zip error {$res})");
        }
        $this->zip = $zip;
        $this->tmpDir = sys_get_temp_dir() . '/sheetfold-part-' . bin2hex(random_bytes(8));
        if (!mkdir($this->tmpDir, 0700, true)) {
            throw new SheetfoldException('writeChunks: cannot create a temp directory');
        }
    }

    public function openSheet(string $name, ?array $header, int $startIndex): void
    {
        $this->sheetSeq++;
        $entry = 'xl/worksheets/sheet' . $this->sheetSeq . '.xml';
        $tmp = $this->tmpDir . '/sheet' . $this->sheetSeq . '.xml';
        $this->fh = fopen($tmp, 'wb');
        if ($this->fh === false) {
            throw new SheetfoldException("writeChunks: cannot write {$tmp}");
        }
        $this->current = [
            'name' => $name,
            'entry' => $entry,
            'tmp' => $tmp,
            'rows' => 0,
            'startIndex' => $startIndex,
            'firstDataRow' => $header !== null ? 2 : 1,
        ];
        $head = self::WORKSHEET_PROLOG;
        if ($header !== null) {
            $head .= Writer::serializeRow(1, array_values($header));
        }
        $this->write($head);
    }

    public function addRow(array $values): void
    {
        $rowNumber = $this->current['firstDataRow'] + $this->current['rows'];
        $this->current['rows']++;
        $this->rows++;
        $this->write(Writer::serializeRow($rowNumber, $values));
    }

    public function closeSheet(): void
    {
        $this->write(self::WORKSHEET_EPILOG);
        $this->flush();
        fclose($this->fh);
        $this->fh = null;

        $sheet = $this->current;
        $this->current = null;
        if (!$this->zip->addFile($sheet['tmp'], $sheet['entry'])) {
            throw new SheetfoldException("writeChunks: cannot add {$sheet['entry']} to the archive");
        }
        if ($this->compress) {
            $this->zip->setCompressionName($sheet['entry'], \ZipArchive::CM_DEFLATE, $this->level);
        } else {
            $this->zip->setCompressionName($sheet['entry'], \ZipArchive::CM_STORE);
        }
        $this->sheets[] = [
            'name' => $sheet['name'],
            'entry' => $sheet['entry'],
            'rows' => $sheet['rows'],
            'startIndex' => $sheet['startIndex'],
            'firstDataRow' => $sheet['firstDataRow'],
        ];
        // NOTE: libzip reads files added with addFile() only on close(), so the temp
        // worksheet must stay on disk until finish() (cleanupTemp runs after zip->close()).
    }

    /** @return array{bytes: int, sha256: string} */
    public function finish(): array
    {
        $sheetNames = array_map(static fn ($s) => $s['name'], $this->sheets);
        $this->zip->addFromString('xl/workbook.xml', self::workbookXml($sheetNames));
        $this->zip->addFromString('xl/_rels/workbook.xml.rels', self::workbookRelsXml(count($sheetNames)));
        $this->zip->addFromString('xl/styles.xml', self::STYLES_XML);
        $this->zip->addFromString('[Content_Types].xml', self::contentTypesXml(count($sheetNames)));
        $this->zip->addFromString('_rels/.rels', self::ROOT_RELS_XML);
        foreach (['xl/workbook.xml', 'xl/_rels/workbook.xml.rels', 'xl/styles.xml', '[Content_Types].xml', '_rels/.rels'] as $name) {
            $this->zip->setCompressionName($name, \ZipArchive::CM_DEFLATE, $this->level);
        }
        if (!$this->zip->close()) {
            throw new SheetfoldException("writeChunks: cannot finish {$this->path}");
        }
        $this->closed = true;
        $this->cleanupTemp();
        return [
            'bytes' => (int) filesize($this->path),
            'sha256' => (string) hash_file('sha256', $this->path),
        ];
    }

    public function abort(): void
    {
        if ($this->fh !== null) {
            fclose($this->fh);
            $this->fh = null;
        }
        if (!$this->closed) {
            @$this->zip->close();
            $this->closed = true;
            @unlink($this->path);
        }
        $this->cleanupTemp();
    }

    private function write(string $text): void
    {
        $this->buf .= $text;
        if (strlen($this->buf) >= self::FLUSH_AT) {
            $this->flush();
        }
    }

    private function flush(): void
    {
        if ($this->buf !== '' && $this->fh !== null) {
            $written = fwrite($this->fh, $this->buf);
            if ($written === false) {
                throw new SheetfoldException('writeChunks: failed writing a worksheet');
            }
        }
        $this->buf = '';
    }

    private function cleanupTemp(): void
    {
        foreach ((array) @glob($this->tmpDir . '/*') as $file) {
            if (is_string($file)) {
                @unlink($file);
            }
        }
        @rmdir($this->tmpDir);
    }

    private static function contentTypesXml(int $sheetCount): string
    {
        $xml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
            . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
            . '<Default Extension="xml" ContentType="application/xml"/>'
            . '<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
            . '<Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>';
        for ($i = 1; $i <= $sheetCount; $i++) {
            $xml .= '<Override PartName="/xl/worksheets/sheet' . $i . '.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>';
        }
        return $xml . '</Types>';
    }

    private static function workbookXml(array $sheetNames): string
    {
        $xml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" '
            . 'xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets>';
        foreach ($sheetNames as $i => $name) {
            $xml .= '<sheet name="' . Xml::escape($name) . '" sheetId="' . ($i + 1) . '" r:id="rId' . ($i + 1) . '"/>';
        }
        return $xml . '</sheets></workbook>';
    }

    private static function workbookRelsXml(int $sheetCount): string
    {
        $xml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">';
        for ($i = 1; $i <= $sheetCount; $i++) {
            $xml .= '<Relationship Id="rId' . $i . '" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet' . $i . '.xml"/>';
        }
        $xml .= '<Relationship Id="rId' . ($sheetCount + 1) . '" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/>';
        return $xml . '</Relationships>';
    }

    private const STYLES_XML = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        . '<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
        . '<numFmts count="1"><numFmt numFmtId="164" formatCode="yyyy-mm-dd hh:mm:ss"/></numFmts>'
        . '<fonts count="1"><font><sz val="11"/><name val="Calibri"/></font></fonts>'
        . '<fills count="2"><fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill></fills>'
        . '<borders count="1"><border><left/><right/><top/><bottom/><diagonal/></border></borders>'
        . '<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>'
        . '<cellXfs count="2"><xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/><xf numFmtId="164" fontId="0" fillId="0" borderId="0" xfId="0" applyNumberFormat="1"/></cellXfs>'
        . '<cellStyles count="1"><cellStyle name="Normal" xfId="0" builtinId="0"/></cellStyles>'
        . '</styleSheet>';

    private const ROOT_RELS_XML = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
        . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>'
        . '</Relationships>';
}
