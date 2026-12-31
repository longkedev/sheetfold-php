<?php

declare(strict_types=1);

use Sheetfold\Format;
use Sheetfold\UnsupportedFormatException;
use function Sheetfold\listSheets;
use function Sheetfold\readRows;
use function Sheetfold\writeChunks;

function zip_fixture(string $path, array $entries): void
{
    $zip = new ZipArchive();
    $zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE);
    foreach ($entries as $name => $content) {
        $zip->addFromString($name, $content);
    }
    $zip->close();
}

test('format: legacy xls (OLE2 + Workbook stream) is rejected with a conversion hint', function (): void {
    $dir = temp_dir('fmt');
    try {
        $ole = str_repeat("\0", 4096);
        $ole = substr_replace($ole, "\xD0\xCF\x11\xE0\xA1\xB1\x1A\xE1", 0, 8);
        $ole = substr_replace($ole, "W\0o\0r\0k\0b\0o\0o\0k\0", 512, 16);
        $file = $dir . '/old.xls';
        file_put_contents($file, $ole);
        assert_same('xls', Format::detect($file));
        $e = assert_throws(static fn () => readRows($file), UnsupportedFormatException::class, '/\.xls.*65,536 rows.*convert-to xlsx/s');
        assert_same('xls', $e->format);
        assert_throws(static fn () => listSheets($file), UnsupportedFormatException::class);
    } finally {
        remove_dir($dir);
    }
});

test('format: xlsx / xlsm / xlsb / ods / docx are told apart by the zip central directory', function (): void {
    $dir = temp_dir('fmt2');
    try {
        $ods = $dir . '/book.ods';
        zip_fixture($ods, [
            'mimetype' => 'application/vnd.oasis.opendocument.spreadsheet',
            'content.xml' => '<office:document-content/>',
        ]);
        assert_same('ods', Format::detect($ods));
        assert_throws(static fn () => readRows($ods), UnsupportedFormatException::class, '/OpenDocument spreadsheet/');

        $docx = $dir . '/letter.docx';
        zip_fixture($docx, ['word/document.xml' => '<w:document/>']);
        assert_same('docx', Format::detect($docx));
        assert_throws(static fn () => readRows($docx), UnsupportedFormatException::class, '/not a spreadsheet/');

        $xlsm = $dir . '/macro.xlsm';
        zip_fixture($xlsm, ['xl/workbook.xml' => '<workbook/>', 'xl/vbaProject.bin' => 'x']);
        assert_same('xlsm', Format::detect($xlsm));
        ok(Format::isSupported('xlsm'));

        $xlsb = $dir . '/binary.xlsb';
        zip_fixture($xlsb, ['xl/workbook.bin' => 'x', 'xl/worksheets/sheet1.bin' => 'y']);
        assert_same('xlsb', Format::detect($xlsb));
        assert_throws(static fn () => readRows($xlsb), UnsupportedFormatException::class, '/Excel binary workbook/');

        $plainZip = $dir . '/other.zip';
        zip_fixture($plainZip, ['readme.txt' => 'hi']);
        assert_same('zip', Format::detect($plainZip));
        assert_throws(static fn () => readRows($plainZip), UnsupportedFormatException::class, '/not an Excel workbook/');
    } finally {
        remove_dir($dir);
    }
});

test('format: text disguised as .xls (html / rtf / csv) is reported as text', function (): void {
    $dir = temp_dir('fmt3');
    try {
        $html = $dir . '/fake.xls';
        file_put_contents($html, '<html><body><table><tr><td>1</td></tr></table></body></html>');
        assert_same('html', Format::detect($html));
        assert_throws(static fn () => readRows($html), UnsupportedFormatException::class, '/HTML text.*sheetfold split/');

        $rtf = $dir . '/fake-rtf.xls';
        file_put_contents($rtf, '{\rtf1\ansi hello}');
        assert_same('rtf', Format::detect($rtf));

        $spreadsheetml = $dir . '/sm.xml';
        file_put_contents($spreadsheetml, '<?xml version="1.0"?><Workbook xmlns="urn:schemas-microsoft-com:office:spreadsheet"/>');
        assert_same('spreadsheetml', Format::detect($spreadsheetml));

        $csv = $dir . '/data.csv';
        file_put_contents($csv, "id,name\n1,alice\n2,bob\n");
        assert_same('csv', Format::detect($csv));
        assert_throws(static fn () => readRows($csv), UnsupportedFormatException::class, '/plain CSV text.*sheetfold split/');

        $tsv = $dir . '/data.tsv';
        file_put_contents($tsv, "id\tname\n1\talice\n");
        assert_same('tsv', Format::detect($tsv));

        $empty = $dir . '/zero.xlsx';
        file_put_contents($empty, '');
        assert_same('empty', Format::detect($empty));
        assert_throws(static fn () => readRows($empty), UnsupportedFormatException::class, '/is empty/');

        $binary = $dir . '/blob.bin';
        file_put_contents($binary, "\x01\x02\x00\x03\x04");
        assert_same('binary', Format::detect($binary));
    } finally {
        remove_dir($dir);
    }
});

test('format: a real xlsx passes, and paths with # and spaces work (custom zip stream)', function (): void {
    $dir = temp_dir('fmt4');
    $weirdDir = $dir . '/dir #1';
    mkdir($weirdDir);
    try {
        $manifest = writeChunks([[1, 'a'], [2, 'b']], ['outDir' => $dir, 'header' => ['id', 'name']]);
        $file = $dir . '/' . $manifest['parts'][0]['file'];
        assert_same('xlsx', Format::detect($file));

        $copy = $weirdDir . '/part #1.xlsx';
        copy($file, $copy);
        $rows = iterator_to_array(readRows($copy), false);
        assert_same([['id', 'name'], [1, 'a'], [2, 'b']], array_column($rows, 'values'));
    } finally {
        remove_dir($dir);
    }
});

test('format: stream input with the wrong format fails and leaves no temp file behind', function (): void {
    $ole = str_repeat("\0", 2048);
    $ole = substr_replace($ole, "\xD0\xCF\x11\xE0\xA1\xB1\x1A\xE1", 0, 8);
    $ole = substr_replace($ole, "B\0o\0o\0k\0", 64, 8);
    $before = count(glob(sys_get_temp_dir() . '/sheetfold-input-*') ?: []);
    $fh = fopen('php://memory', 'r+b');
    fwrite($fh, $ole);
    rewind($fh);
    $e = assert_throws(static fn () => readRows($fh), UnsupportedFormatException::class, '/legacy Excel 97-2003/');
    fclose($fh);
    assert_same('xls', $e->format);
    $after = count(glob(sys_get_temp_dir() . '/sheetfold-input-*') ?: []);
    assert_same($before, $after);
});
