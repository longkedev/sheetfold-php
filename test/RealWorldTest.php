<?php

declare(strict_types=1);

use Sheetfold\Format;
use function Sheetfold\{listSheets, readRows, writeChunks};

/** Build a minimal but spec-shaped xlsx package, merging $overrides on top. */
function rw_fixture(string $path, array $overrides = []): void
{
    $entries = [
        '_rels/.rels' => '<?xml version="1.0" encoding="UTF-8"?>'
            . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>'
            . '</Relationships>',
        'xl/workbook.xml' => '<?xml version="1.0" encoding="UTF-8"?>'
            . '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
            . '<sheets><sheet name="Sheet1" sheetId="1" r:id="rId1"/></sheets></workbook>',
        'xl/_rels/workbook.xml.rels' => '<?xml version="1.0" encoding="UTF-8"?>'
            . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/>'
            . '</Relationships>',
        'xl/worksheets/sheet1.xml' => '<?xml version="1.0" encoding="UTF-8"?>'
            . '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData>'
            . '<row r="1"><c r="A1" t="inlineStr"><is><t>hello</t></is></c></row>'
            . '</sheetData></worksheet>',
    ];
    foreach ($overrides as $name => $content) {
        if ($content === null) {
            unset($entries[$name]);
        } else {
            $entries[$name] = $content;
        }
    }
    $zip = new ZipArchive();
    $zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE);
    foreach ($entries as $name => $content) {
        $zip->addFromString($name, $content);
    }
    $zip->close();
}

function rw_sheet(string $rowsXml, string $extra = ''): string
{
    return '<?xml version="1.0" encoding="UTF-8"?>'
        . '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData>'
        . $rowsXml
        . '</sheetData>' . $extra . '</worksheet>';
}

test('real-world: CDATA sections are unwrapped in inline strings, shared strings and numeric values', function (): void {
    $dir = temp_dir('cdata');
    try {
        $file = $dir . '/cdata.xlsx';
        rw_fixture($file, [
            'xl/_rels/workbook.xml.rels' => '<?xml version="1.0" encoding="UTF-8"?>'
                . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
                . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/>'
                . '<Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/sharedStrings" Target="sharedStrings.xml"/>'
                . '</Relationships>',
            'xl/sharedStrings.xml' => '<?xml version="1.0" encoding="UTF-8"?>'
                . '<sst xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
                . '<si><t><![CDATA[from sst & <raw>]]></t></si></sst>',
            'xl/worksheets/sheet1.xml' => rw_sheet(
                '<row r="1">'
                . '<c r="A1" t="inlineStr"><is><t><![CDATA[Hello & <world>]]></t></is></c>'
                . '<c r="B1"><v><![CDATA[42]]></v></c>'
                . '<c r="C1" t="str"><v><![CDATA[a &amp; b]]></v></c>'
                . '<c r="D1" t="s"><v>0</v></c>'
                . '</row>'
            ),
        ]);
        $rows = iterator_to_array(readRows($file), false);
        assert_same(
            ['Hello & <world>', 42, 'a &amp; b', 'from sst & <raw>'],
            array_values($rows[0]['values']),
            'CDATA payload is literal text; entities outside CDATA are decoded'
        );
    } finally {
        remove_dir($dir);
    }
});

test('real-world: ISO 8601 date cells (t="d") become Excel serial numbers, honouring date1904', function (): void {
    $dir = temp_dir('isodate');
    try {
        $rowsXml = '<row r="1">'
            . '<c r="A1" t="d"><v>2021-01-01</v></c>'
            . '<c r="B1" t="d"><v>2021-01-01T10:10:10</v></c>'
            . '<c r="C1" t="d"><v>10:10:10</v></c>'
            . '<c r="D1" t="d"><v>not-a-date</v></c>'
            . '</row>';
        $file = $dir . '/iso.xlsx';
        rw_fixture($file, ['xl/worksheets/sheet1.xml' => rw_sheet($rowsXml)]);
        $values = array_values(iterator_to_array(readRows($file), false)[0]['values']);
        ok(abs($values[0] - 44197) < 1e-9, 'date-only serial');
        ok(abs($values[1] - 44197.4237268519) < 1e-6, 'datetime serial');
        ok(abs($values[2] - 0.4237268519) < 1e-6, 'time-only fraction of a day');
        assert_same('not-a-date', $values[3], 'unparseable ISO date is returned verbatim');

        $file1904 = $dir . '/iso1904.xlsx';
        rw_fixture($file1904, [
            'xl/workbook.xml' => '<?xml version="1.0" encoding="UTF-8"?>'
                . '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
                . '<workbookPr date1904="1"/>'
                . '<sheets><sheet name="Sheet1" sheetId="1" r:id="rId1"/></sheets></workbook>',
            'xl/worksheets/sheet1.xml' => rw_sheet('<row r="1"><c r="A1" t="d"><v>2021-01-01</v></c></row>'),
        ]);
        $v1904 = array_values(iterator_to_array(readRows($file1904), false)[0]['values']);
        ok(abs($v1904[0] - 42735) < 1e-9, '1904 date system serial (44197 - 1462)');
    } finally {
        remove_dir($dir);
    }
});

test('real-world: chartsheets are skipped by listSheets and named with a clear error if read', function (): void {
    $dir = temp_dir('chartsheet');
    try {
        $file = $dir . '/chart.xlsx';
        rw_fixture($file, [
            'xl/workbook.xml' => '<?xml version="1.0" encoding="UTF-8"?>'
                . '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
                . '<sheets><sheet name="Data" sheetId="1" r:id="rId1"/><sheet name="Chart1" sheetId="2" r:id="rId2"/></sheets></workbook>',
            'xl/_rels/workbook.xml.rels' => '<?xml version="1.0" encoding="UTF-8"?>'
                . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
                . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/>'
                . '<Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/chartsheet" Target="chartsheets/sheet1.xml"/>'
                . '</Relationships>',
            'xl/chartsheets/sheet1.xml' => '<chartsheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"/>',
        ]);
        assert_same([['name' => 'Data', 'entry' => 'xl/worksheets/sheet1.xml']], listSheets($file));
        assert_throws(
            static fn () => iterator_to_array(readRows($file, ['sheet' => 'Chart1'])),
            Sheetfold\SheetfoldException::class,
            '/is a chartsheet, not a worksheet/'
        );
        // index 0 is the worksheet, index 1 does not exist
        assert_throws(
            static fn () => iterator_to_array(readRows($file, ['sheet' => 1])),
            Sheetfold\SheetfoldException::class,
            '/out of range/'
        );
    } finally {
        remove_dir($dir);
    }
});

test('real-world: workbook parts at non-standard paths are detected and read', function (): void {
    $dir = temp_dir('paths');
    try {
        // xl/workbook2.xml (renamed workbook part)
        $renamed = $dir . '/renamed.xlsx';
        rw_fixture($renamed, [
            '_rels/.rels' => '<?xml version="1.0" encoding="UTF-8"?>'
                . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
                . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook2.xml"/>'
                . '</Relationships>',
            'xl/workbook.xml' => null,
            'xl/workbook2.xml' => '<?xml version="1.0" encoding="UTF-8"?>'
                . '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
                . '<sheets><sheet name="Moved" sheetId="1" r:id="rId1"/></sheets></workbook>',
            'xl/_rels/workbook2.xml.rels' => '<?xml version="1.0" encoding="UTF-8"?>'
                . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
                . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="sheet1.xml"/>'
                . '</Relationships>',
            'xl/sheet1.xml' => rw_sheet('<row r="1"><c r="A1" t="inlineStr"><is><t>renamed</t></is></c></row>'),
        ]);
        assert_same('xlsx', Format::detect($renamed));
        assert_same([['name' => 'Moved', 'entry' => 'xl/sheet1.xml']], listSheets($renamed));
        assert_same(['renamed'], array_values(iterator_to_array(readRows($renamed), false)[0]['values']));

        // workbook.xml at the package root
        $root = $dir . '/root.xlsx';
        rw_fixture($root, [
            '_rels/.rels' => '<?xml version="1.0" encoding="UTF-8"?>'
                . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
                . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="workbook.xml"/>'
                . '</Relationships>',
            'xl/workbook.xml' => null,
            'xl/_rels/workbook.xml.rels' => null,
            'workbook.xml' => '<?xml version="1.0" encoding="UTF-8"?>'
                . '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
                . '<sheets><sheet name="Root" sheetId="1" r:id="rId1"/></sheets></workbook>',
            '_rels/workbook.xml.rels' => '<?xml version="1.0" encoding="UTF-8"?>'
                . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
                . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="sheet1.xml"/>'
                . '</Relationships>',
            'sheet1.xml' => rw_sheet('<row r="1"><c r="A1"><v>7</v></c></row>'),
            'xl/worksheets/sheet1.xml' => null,
        ]);
        assert_same('xlsx', Format::detect($root));
        assert_same([['name' => 'Root', 'entry' => 'sheet1.xml']], listSheets($root));
        assert_same([7], array_values(iterator_to_array(readRows($root), false)[0]['values']));
    } finally {
        remove_dir($dir);
    }
});

test('real-world: written parts carry standard local zip headers (no data descriptors)', function (): void {
    $dir = temp_dir('ziphdr');
    try {
        $manifest = writeChunks([[1, 'alpha'], [2, 'beta']], ['outDir' => $dir, 'header' => ['id', 'name']]);
        $bytes = (string) file_get_contents($dir . '/' . $manifest['parts'][0]['file']);
        assert_same(0x04034b50, unpack('V', substr($bytes, 0, 4))[1], 'local file header signature');
        $flags = unpack('v', substr($bytes, 6, 2))[1];
        assert_same(0, $flags & 0x08, 'bit 3 (data descriptor) must be clear');
        ok(unpack('V', substr($bytes, 14, 4))[1] !== 0, 'crc32 present in local header');
        ok(unpack('V', substr($bytes, 18, 4))[1] > 0, 'compressed size present in local header');
        ok(unpack('V', substr($bytes, 22, 4))[1] > 0, 'uncompressed size present in local header');
    } finally {
        remove_dir($dir);
    }
});
