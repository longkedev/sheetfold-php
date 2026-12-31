<?php

declare(strict_types=1);

namespace Sheetfold;

/**
 * Identify what a spreadsheet-looking file actually is by magic bytes (and, for zip
 * containers, the central directory) — never by the file extension. Old systems routinely
 * ship HTML tables, RTF or plain text renamed to .xls, so the extension is only a hint.
 */
final class Format
{
    private const OLE2 = "\xD0\xCF\x11\xE0\xA1\xB1\x1A\xE1";

    /**
     * @return string one of xlsx, xlsm, xlsb, xls, ods, docx, pptx, doc, ppt, ole2, csv, tsv,
     *                html, rtf, spreadsheetml, xml, zip, empty, binary
     */
    public static function detect(string $path): string
    {
        $size = @filesize($path);
        if ($size === false) {
            throw new SheetfoldException("file not found: {$path}");
        }
        if ($size === 0) {
            return 'empty';
        }
        $fh = fopen($path, 'rb');
        if ($fh === false) {
            throw new SheetfoldException("cannot open: {$path}");
        }
        try {
            $head = (string) fread($fh, min($size, 512));
            if (strlen($head) >= 8 && substr($head, 0, 8) === self::OLE2) {
                return self::classifyOle2($fh, $size);
            }
            if (strlen($head) >= 4 && substr($head, 0, 2) === 'PK') {
                $names = self::zipEntryNames($fh, $size);
                $class = self::classifyZip($names);
                if ($class === 'zip' && $names !== null && in_array('_rels/.rels', $names, true)) {
                    // workbook parts that are not at the conventional xl/workbook.xml path
                    $class = self::classifyZipPackage($path, $names);
                }
                return $class;
            }
            if (str_contains($head, "\0")) {
                return 'binary';
            }
            return self::classifyText($head);
        } finally {
            fclose($fh);
        }
    }

    public static function isSupported(string $format): bool
    {
        return $format === 'xlsx' || $format === 'xlsm';
    }

    /** Human explanation for a rejected file; caller throws it. */
    public static function message(string $path, string $format): string
    {
        switch ($format) {
            case 'xls':
            case 'ole2':
                return $path . ' is a legacy Excel 97-2003 binary (' . ($format === 'xls' ? 'BIFF8 .xls' : 'OLE2 compound file') . '), which sheetfold does not read. '
                    . 'An .xls sheet holds at most 65,536 rows x 256 columns, so it cannot carry the large datasets sheetfold exists for. '
                    . 'Convert it once: `soffice --headless --convert-to xlsx --outdir out ' . $path . '`, then pass the .xlsx.';
            case 'xlsb':
                return $path . ' is an Excel binary workbook (.xlsb): same zip container as .xlsx, but worksheets are binary records, not XML. '
                    . 'Convert it once: `soffice --headless --convert-to xlsx --outdir out ' . $path . '`.';
            case 'ods':
                return $path . ' is an OpenDocument spreadsheet (.ods), not supported yet. '
                    . 'Convert it once: `soffice --headless --convert-to xlsx --outdir out ' . $path . '`.';
            case 'doc':
            case 'ppt':
            case 'docx':
            case 'pptx':
                return $path . " is a {$format} document, not a spreadsheet.";
            case 'html':
            case 'rtf':
            case 'spreadsheetml':
            case 'xml':
                return $path . ' is really ' . strtoupper($format) . ' text (common for "xls" exports from old systems), not a zip-based workbook. '
                    . 'Save/export it as CSV and use `sheetfold split ' . $path . ' --format csv`, or open it in Excel and save as .xlsx.';
            case 'csv':
            case 'tsv':
                return $path . ' is plain ' . strtoupper($format) . ' text, not .xlsx. '
                    . 'Use `sheetfold split ' . $path . ' --out out` (the importer path), or Sheetfold\\parseCsv() from the API.';
            case 'empty':
                return $path . ' is empty.';
            case 'zip':
                return $path . ' is a zip archive but not an Excel workbook (no xl/workbook.xml inside).';
            case 'binary':
                return $path . ' is binary data that matches no known spreadsheet format.';
            default:
                return $path . " has an unsupported format ({$format}). sheetfold reads .xlsx and .xlsm.";
        }
    }

    /** @param resource $fh @return list<string>|null */
    private static function zipEntryNames($fh, int $size): ?array
    {
        $tailLen = min($size, 65560);
        fseek($fh, $size - $tailLen);
        $tail = (string) fread($fh, $tailLen);
        $eocd = -1;
        for ($i = strlen($tail) - 22; $i >= 0; $i--) {
            if (unpack('V', substr($tail, $i, 4))[1] === 0x06054b50) {
                $eocd = $i;
                break;
            }
        }
        if ($eocd === -1) {
            return null;
        }
        $meta = unpack('vdisk/vcdDisk/ventriesDisk/ventriesTotal/VcdSize/VcdOffset', substr($tail, $eocd + 4, 16));
        $cdSize = $meta['cdSize'];
        $cdOffset = $meta['cdOffset'];
        if ($cdOffset === 0xFFFFFFFF || $cdSize === 0xFFFFFFFF || $cdOffset + $cdSize > $size || $cdSize > (4 << 20)) {
            return null; // zip64 or an absurd directory: caller falls back to "zip"
        }
        fseek($fh, $cdOffset);
        $cd = (string) fread($fh, $cdSize);
        $names = [];
        $p = 0;
        $len = strlen($cd);
        while ($p + 46 <= $len && unpack('V', substr($cd, $p, 4))[1] === 0x02014b50) {
            $h = unpack('vnameLen/vextraLen/vcommentLen', substr($cd, $p + 28, 6));
            $names[] = substr($cd, $p + 46, $h['nameLen']);
            $p += 46 + $h['nameLen'] + $h['extraLen'] + $h['commentLen'];
        }
        return $names;
    }

    /** @param list<string>|null $names */
    private static function classifyZip(?array $names): string
    {
        if ($names === null) {
            return 'zip';
        }
        $set = array_flip($names);
        if (isset($set['xl/workbook.xml'])) {
            foreach ($names as $name) {
                if (str_ends_with($name, 'vbaProject.bin')) {
                    return 'xlsm';
                }
            }
            return 'xlsx';
        }
        if (isset($set['xl/workbook.bin'])) {
            return 'xlsb';
        }
        if (isset($set['word/document.xml'])) {
            return 'docx';
        }
        if (isset($set['ppt/presentation.xml'])) {
            return 'pptx';
        }
        if (isset($set['content.xml']) && (isset($set['mimetype']) || isset($set['styles.xml']))) {
            return 'ods';
        }
        return 'zip';
    }

    /**
     * For zip archives that are not the conventional layout: follow the package-level
     * officeDocument relationship (`_rels/.rels`) to find out whether a workbook (.xml/.bin)
     * is inside, regardless of its name or directory.
     *
     * @param list<string> $names
     */
    private static function classifyZipPackage(string $path, array $names): string
    {
        $zip = new \ZipArchive();
        if ($zip->open($path, \ZipArchive::RDONLY) !== true) {
            return 'zip';
        }
        try {
            $rels = $zip->getFromName('_rels/.rels');
            if ($rels === false) {
                return 'zip';
            }
            $target = null;
            if (preg_match_all('/<Relationship\b([^>]*?)\/?>/', $rels, $m)) {
                foreach ($m[1] as $attrs) {
                    if (preg_match('/\bType="([^"]*)"/', $attrs, $tm) && str_ends_with(strtolower($tm[1]), '/officedocument')
                        && preg_match('/\bTarget="([^"]*)"/', $attrs, $tg)) {
                        $target = ltrim(str_replace('\\', '/', $tg[1]), '/');
                        break;
                    }
                }
            }
            if ($target === null) {
                return 'zip';
            }
            $lower = strtolower($target);
            if (str_ends_with($lower, '.bin')) {
                return 'xlsb';
            }
            if (str_ends_with($lower, '.xml')) {
                foreach ($names as $name) {
                    if (str_ends_with($name, 'vbaProject.bin')) {
                        return 'xlsm';
                    }
                }
                return 'xlsx';
            }
            return 'zip';
        } finally {
            $zip->close();
        }
    }

    /** @param resource $fh */
    private static function classifyOle2($fh, int $size): string
    {
        // OLE2 holds .xls, .doc and .ppt alike; directory streams are stored as UTF-16LE names.
        fseek($fh, 0);
        $probe = (string) fread($fh, min($size, 64 << 10));
        $needles = ["W\0o\0r\0k\0b\0o\0o\0k\0", "B\0o\0o\0k\0"];
        if (str_contains($probe, "W\0o\0r\0d\0D\0o\0c\0u\0m\0e\0n\0t\0")) {
            return 'doc';
        }
        if (str_contains($probe, "P\0o\0w\0e\0r\0P\0o\0i\0n\0t\0 \0D\0o\0c\0u\0m\0e\0n\0t\0")) {
            return 'ppt';
        }
        foreach ($needles as $needle) {
            if (str_contains($probe, $needle)) {
                return 'xls';
            }
        }
        return 'ole2';
    }

    private static function classifyText(string $head): string
    {
        $text = ltrim(preg_replace('/^\xEF\xBB\xBF/', '', $head) ?? $head);
        if (str_starts_with($text, '{\\rtf')) {
            return 'rtf';
        }
        if (str_starts_with($text, '<')) {
            $lower = strtolower(substr($text, 0, 4096));
            if (str_contains($lower, 'urn:schemas-microsoft-com:office:spreadsheet')) {
                return 'spreadsheetml';
            }
            if (str_starts_with($lower, '<?xml') || str_starts_with($lower, '<!doctype') || str_contains($lower, '<html') || str_contains($lower, '<table')) {
                return 'html';
            }
            return 'xml';
        }
        $newline = strpos($text, "\n");
        $firstLine = $newline === false ? $text : substr($text, 0, $newline);
        return substr_count($firstLine, "\t") > substr_count($firstLine, ',') ? 'tsv' : 'csv';
    }
}
