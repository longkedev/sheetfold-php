<?php

declare(strict_types=1);

use function Sheetfold\importSet;
use function Sheetfold\listSheets;
use function Sheetfold\locateRow;
use function Sheetfold\readRows;
use function Sheetfold\verifySet;
use function Sheetfold\writeChunks;

test('round trip: types, escapes, sparse cells, header', function (): void {
    $dir = temp_dir('rt');
    try {
        $rows = [
            ['id', 'name', 'score', 'active', 'when', 'note'],
            [1, '张三 & "李四"', 98.5, true, new DateTimeImmutable('2026-01-15T08:30:00Z'), '<b>hi</b>'],
            [2, '', -0.5, false, null, "line1\nline2"],
            [3, 'emoji 😀', 0, true, null, str_repeat('x', 100)],
            [4, null, null, null, null, null],
        ];
        $manifest = writeChunks(array_slice($rows, 1), ['outDir' => $dir, 'header' => $rows[0]]);
        assert_same('sheetfold/1', $manifest['format']);
        assert_same(4, $manifest['totalRows']);
        assert_same(true, $manifest['hasHeader']);
        assert_same(['id', 'name', 'score', 'active', 'when', 'note'], $manifest['columns']);
        assert_same(1, count($manifest['parts']));
        assert_same('part-0001.xlsx', $manifest['parts'][0]['file']);
        assert_same(hash_file('sha256', $dir . '/part-0001.xlsx'), $manifest['parts'][0]['sha256']);
        assert_same(filesize($dir . '/part-0001.xlsx'), $manifest['parts'][0]['bytes']);

        $read = [];
        foreach (readRows($dir . '/part-0001.xlsx') as $row) {
            $read[$row['rowNumber']] = $row['values'];
        }
        assert_same(5, count($read));
        assert_same(['id', 'name', 'score', 'active', 'when', 'note'], $read[1]);
        assert_same([1, '张三 & "李四"', 98.5, true, 46037.3541666667, '<b>hi</b>'], $read[2]);
        assert_same([2, null, -0.5, false, null, "line1\nline2"], $read[3]);
        assert_same([3, 'emoji 😀', 0, true, null, str_repeat('x', 100)], $read[4]);
        assert_same([4], $read[5]);

        assert_same([['name' => 'Sheet1', 'entry' => 'xl/worksheets/sheet1.xml']], listSheets($dir . '/part-0001.xlsx'));
        assert_same([], verifySet($dir . '/manifest.json'));

        $manifestOnDisk = json_decode((string) file_get_contents($dir . '/manifest.json'), true);
        assert_same($manifest['totalRows'], $manifestOnDisk['totalRows']);
        assert_same($manifest['parts'][0]['sha256'], $manifestOnDisk['parts'][0]['sha256']);
    } finally {
        remove_dir($dir);
    }
});

test('writeChunks splits across files and sheets in logical order', function (): void {
    $dir = temp_dir('split');
    try {
        $header = ['k', 'v'];
        $data = [];
        for ($i = 0; $i < 25; $i++) {
            $data[] = [$i, "v{$i}"];
        }
        $manifest = writeChunks($data, [
            'outDir' => $dir,
            'rowsPerFile' => 10,
            'rowsPerSheet' => 4,
            'header' => $header,
        ]);
        assert_same(25, $manifest['totalRows']);
        assert_same(3, count($manifest['parts']));
        assert_same([10, 10, 5], array_column($manifest['parts'], 'rows'));
        assert_same([3, 3, 2], array_map(static fn ($p) => count($p['sheets']), $manifest['parts']));

        $segments = Sheetfold\ImportSet::segments($manifest);
        assert_same(8, count($segments));
        assert_same([0, 4, 8, 10, 14, 18, 20, 24], array_column($segments, 'startIndex'));
        assert_same([4, 4, 2, 4, 4, 2, 4, 1], array_column($segments, 'rows'));
        assert_same([2, 2, 2, 2, 2, 2, 2, 2], array_column($segments, 'firstDataRow'));

        assert_same(['part' => 'part-0001.xlsx', 'sheet' => 'Sheet1', 'rowNumber' => 2], locateRow($manifest, 0));
        assert_same(['part' => 'part-0001.xlsx', 'sheet' => 'Sheet1_2', 'rowNumber' => 2], locateRow($manifest, 4));
        assert_same(['part' => 'part-0002.xlsx', 'sheet' => 'Sheet1_4', 'rowNumber' => 2], locateRow($manifest, 10));
        assert_same(['part' => 'part-0003.xlsx', 'sheet' => 'Sheet1_8', 'rowNumber' => 2], locateRow($manifest, 24));
        assert_same(null, locateRow($manifest, 25));
        assert_same(null, locateRow($manifest, -1));

        $rows = [];
        foreach (importSet($dir . '/manifest.json') as $row) {
            $rows[] = $row;
        }
        assert_same(25, count($rows));
        foreach ($rows as $i => $row) {
            assert_same($i, $row['index']);
            assert_same([$i, "v{$i}"], $row['values']);
            assert_same(locateRow($manifest, $i)['part'], $row['part']);
            assert_same(locateRow($manifest, $i)['sheet'], $row['sheet']);
        }

        $names = array_map(static fn ($s) => $s['name'], listSheets($dir . '/part-0001.xlsx'));
        assert_same(['Sheet1', 'Sheet1_2', 'Sheet1_3'], $names);

        // without skipHeader the header row of every sheet shows up too
        $withHeader = 0;
        foreach (importSet($dir . '/manifest.json', ['skipHeader' => false]) as $row) {
            $withHeader++;
            if ($row['rowNumber'] === 1) {
                assert_same(['k', 'v'], $row['values']);
            }
        }
        assert_same(25 + 8, $withHeader);
    } finally {
        remove_dir($dir);
    }
});

test('writeChunks without header, empty input, invalid rows', function (): void {
    $dir = temp_dir('rt2');
    try {
        $manifest = writeChunks([[1, 2], [3, 4]], ['outDir' => $dir]);
        assert_same(false, $manifest['hasHeader']);
        assert_same(null, $manifest['columns']);
        assert_same(2, $manifest['totalRows']);
        assert_same(1, $manifest['parts'][0]['sheets'][0]['firstDataRow']);
        $rows = iterator_to_array(readRows($dir . '/part-0001.xlsx'), false);
        assert_same([[1, 2], [3, 4]], array_column($rows, 'values'));
        assert_same([1, 2], array_column($rows, 'rowNumber'));

        $empty = writeChunks([], ['outDir' => $dir . '/empty']);
        assert_same(0, $empty['totalRows']);
        assert_same([], $empty['parts']);
        ok(is_file($dir . '/empty/manifest.json'));

        assert_throws(static function () use ($dir): void {
            writeChunks([1, 2, 3], ['outDir' => $dir . '/bad']);
        }, TypeError::class);
        assert_throws(static function () use ($dir): void {
            writeChunks([[1]], ['outDir' => $dir . '/bad2', 'rowsPerFile' => 0]);
        }, Sheetfold\SheetfoldException::class);
    } finally {
        remove_dir($dir);
    }
});

test('verifySet reports tampering, missing parts and count mismatches', function (): void {
    $dir = temp_dir('verify');
    try {
        $manifest = writeChunks([[1, 'a'], [2, 'b'], [3, 'c']], ['outDir' => $dir, 'header' => ['id', 'name']]);
        assert_same([], verifySet($dir . '/manifest.json'));

        $writeManifest = static function (array $m, string $name) use ($dir): string {
            $path = $dir . '/' . $name;
            file_put_contents($path, json_encode($m));
            return $path;
        };

        $badSha = $manifest;
        $badSha['parts'][0]['sha256'] = str_repeat('0', 64);
        assert_same(['part-0001.xlsx: sha256 mismatch'], verifySet($writeManifest($badSha, 'sha.json')));

        $badBytes = $manifest;
        $badBytes['parts'][0]['bytes'] = 1;
        ok(str_contains(verifySet($writeManifest($badBytes, 'bytes.json'))[0], 'size '));

        $badTotal = $manifest;
        $badTotal['totalRows'] = 99;
        assert_same(['totalRows 3 != 99'], verifySet($writeManifest($badTotal, 'total.json')));

        $badFile = $manifest;
        $badFile['parts'][0]['file'] = 'nope.xlsx';
        assert_same(['nope.xlsx: missing'], verifySet($writeManifest($badFile, 'file.json')));

        // importSet({verify:true}) refuses a tampered part
        $copyDir = $dir . '/tampered';
        mkdir($copyDir);
        copy($dir . '/manifest.json', $copyDir . '/manifest.json');
        file_put_contents($copyDir . '/part-0001.xlsx', file_get_contents($dir . '/part-0001.xlsx') . 'x');
        $caught = false;
        try {
            foreach (importSet($copyDir . '/manifest.json', ['verify' => true]) as $row) {
                // iterate
            }
        } catch (Sheetfold\SheetfoldException $e) {
            $caught = str_contains($e->getMessage(), 'failed sha256 verification');
        }
        ok($caught, 'tampered part must fail verification while importing');
    } finally {
        remove_dir($dir);
    }
});

test('readRows accepts a stream resource and enforces the 32,767 char cell limit', function (): void {
    $dir = temp_dir('rt3');
    try {
        writeChunks([[str_repeat('y', 40000)]], ['outDir' => $dir]);
        $fh = fopen($dir . '/part-0001.xlsx', 'rb');
        $rows = iterator_to_array(readRows($fh), false);
        fclose($fh);
        assert_same(1, count($rows));
        assert_same(32767, strlen($rows[0]['values'][0]));
    } finally {
        remove_dir($dir);
    }
});

test('readRows validates options: unknown sheet name and out-of-range index', function (): void {
    $dir = temp_dir('rt4');
    try {
        writeChunks([[1]], ['outDir' => $dir]);
        $file = $dir . '/part-0001.xlsx';
        assert_throws(static function () use ($file): void {
            iterator_to_array(readRows($file, ['sheet' => 'Missing']), false);
        }, Sheetfold\SheetfoldException::class, '/sheet "Missing" not found/');
        assert_throws(static function () use ($file): void {
            iterator_to_array(readRows($file, ['sheet' => 3]), false);
        }, Sheetfold\SheetfoldException::class, '/out of range/');
        assert_same([], iterator_to_array(readRows($file, ['limit' => 0]), false));
    } finally {
        remove_dir($dir);
    }
});
