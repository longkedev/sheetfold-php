<?php

declare(strict_types=1);

use function Sheetfold\listSheets;
use function Sheetfold\readRows;

/** Build a minimal xlsx that uses a shared-string table (like Excel / PhpSpreadsheet do). */
function build_sst_fixture(string $path, array $rows, array $strings): void
{
    $zip = new ZipArchive();
    $zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE);
    $zip->addFromString('[Content_Types].xml', '<?xml version="1.0" encoding="UTF-8"?>'
        . '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
        . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
        . '<Default Extension="xml" ContentType="application/xml"/>'
        . '<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
        . '<Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>'
        . '</Types>');
    $zip->addFromString('_rels/.rels', '<?xml version="1.0" encoding="UTF-8"?>'
        . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
        . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>'
        . '</Relationships>');
    $zip->addFromString('xl/workbook.xml', '<?xml version="1.0" encoding="UTF-8"?>'
        . '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" '
        . 'xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
        . '<sheets><sheet name="Data" sheetId="1" r:id="rId1"/><sheet name="Other" sheetId="2" r:id="rId2"/></sheets></workbook>');
    $zip->addFromString('xl/_rels/workbook.xml.rels', '<?xml version="1.0" encoding="UTF-8"?>'
        . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
        . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/>'
        . '<Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="/xl/worksheets/sheet2.xml"/>'
        . '</Relationships>');
    $sst = '<?xml version="1.0" encoding="UTF-8"?>'
        . '<sst xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" count="' . count($strings) . '" uniqueCount="' . count($strings) . '">';
    foreach ($strings as $s) {
        $sst .= $s;
    }
    $sst .= '</sst>';
    $zip->addFromString('xl/sharedStrings.xml', $sst);

    $sheet = '<?xml version="1.0" encoding="UTF-8"?>'
        . '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData>';
    foreach ($rows as $r) {
        $sheet .= $r;
    }
    $sheet .= '</sheetData></worksheet>';
    $zip->addFromString('xl/worksheets/sheet1.xml', $sheet);
    $zip->addFromString('xl/worksheets/sheet2.xml', '<?xml version="1.0" encoding="UTF-8"?>'
        . '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData>'
        . '<row r="1"><c r="A1" t="s"><v>0</v></c></row></sheetData></worksheet>');
    $zip->close();
}

function sst_strings_fixture(): array
{
    return [
        '<si><t>alpha</t></si>',
        '<si><r><t>rich </t></r><r><t xml:space="preserve">text</t></r></si>',
        '<si><t>漢字 &amp; 😀</t><rPh sb="0" eb="2"><t>かんじ</t></rPh></si>',
        '<si><t/></si>',
    ];
}

test('sharedStrings: simple, rich text runs, phonetic runs skipped, entities, empty string', function (): void {
    $dir = temp_dir('sst');
    try {
        $file = $dir . '/sst.xlsx';
        build_sst_fixture($file, [
            '<row r="1"><c r="A1" t="s"><v>0</v></c><c r="B1" t="s"><v>1</v></c><c r="C1" t="s"><v>2</v></c>'
            . '<c r="D1" t="inlineStr"><is><t>inline</t></is></c><c r="E1" t="b"><v>1</v></c>'
            . '<c r="F1" t="e"><v>#DIV/0!</v></c><c r="G1" t="str"><v>formula result</v></c>'
            . '<c r="H1"><v>3.14</v></c><c r="J1" t="s"><v>3</v></c><c r="K1"><v>7</v></c></row>',
        ], sst_strings_fixture());

        assert_same([
            ['name' => 'Data', 'entry' => 'xl/worksheets/sheet1.xml'],
            ['name' => 'Other', 'entry' => 'xl/worksheets/sheet2.xml'],
        ], listSheets($file));

        $rows = iterator_to_array(readRows($file), false);
        assert_same(1, count($rows));
        assert_same(1, $rows[0]['rowNumber']);
        assert_same(
            ['alpha', 'rich text', '漢字 & 😀', 'inline', true, '#DIV/0!', 'formula result', 3.14, null, '', 7],
            $rows[0]['values']
        );

        $other = iterator_to_array(readRows($file, ['sheet' => 'Other']), false);
        assert_same([['alpha']], array_column($other, 'values'));
        $byIndex = iterator_to_array(readRows($file, ['sheet' => 1]), false);
        assert_same([['alpha']], array_column($byIndex, 'values'));
    } finally {
        remove_dir($dir);
    }
});

test('sharedStrings: spilling to disk keeps results identical', function (): void {
    $dir = temp_dir('sst-spill');
    try {
        $file = $dir . '/sst.xlsx';
        $row = '<row r="1"><c r="A1" t="s"><v>0</v></c><c r="B1" t="s"><v>1</v></c><c r="C1" t="s"><v>2</v></c><c r="D1" t="s"><v>3</v></c></row>';
        build_sst_fixture($file, [$row], sst_strings_fixture());

        foreach ([[300000, 50331648], [2, 50331648], [300000, 1]] as [$limitStrings, $limitBytes]) {
            $rows = iterator_to_array(readRows($file, ['memoryLimitStrings' => $limitStrings, 'memoryLimitBytes' => $limitBytes]), false);
            assert_same([['alpha', 'rich text', '漢字 & 😀', '']], array_column($rows, 'values'));
        }
    } finally {
        remove_dir($dir);
    }
});

test('sharedStrings: 5000 unique strings with a 50-string budget (spill path, random access)', function (): void {
    $dir = temp_dir('sst-many');
    try {
        $file = $dir . '/many.xlsx';
        $strings = [];
        $rows = [];
        $n = 5000;
        for ($i = 0; $i < $n; $i++) {
            $strings[] = '<si><t>string-' . $i . '-ünïcode</t></si>';
        }
        // reference indices in a scrambled order so the LRU cache / seeks are exercised
        $order = range(0, $n - 1);
        mt_srand(42);
        for ($i = $n - 1; $i > 0; $i--) {
            $j = mt_rand(0, $i);
            [$order[$i], $order[$j]] = [$order[$j], $order[$i]];
        }
        for ($r = 0; $r < $n; $r++) {
            $a = $order[$r];
            $b = $order[($r + 137) % $n];
            $rows[] = '<row r="' . ($r + 1) . '"><c r="A' . ($r + 1) . '" t="s"><v>' . $a . '</v></c><c r="B' . ($r + 1) . '" t="s"><v>' . $b . '</v></c></row>';
        }
        build_sst_fixture($file, $rows, $strings);

        $read = iterator_to_array(readRows($file, ['memoryLimitStrings' => 50]), false);
        assert_same($n, count($read));
        assert_same(['string-' . $order[0] . '-ünïcode', 'string-' . $order[137] . '-ünïcode'], $read[0]['values']);
        assert_same(['string-' . $order[4999] . '-ünïcode', 'string-' . $order[(4999 + 137) % $n] . '-ünïcode'], $read[4999]['values']);
        $flat = 0;
        foreach ($read as $row) {
            foreach ($row['values'] as $v) {
                ok(is_string($v) && str_starts_with($v, 'string-'), 'every cell must resolve to a string');
                $flat++;
            }
        }
        assert_same($n * 2, $flat);
    } finally {
        remove_dir($dir);
    }
});
