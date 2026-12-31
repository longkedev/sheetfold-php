<?php

declare(strict_types=1);

use function Sheetfold\importSet;
use function Sheetfold\locateRow;
use function Sheetfold\verifySet;

test('interop: reads a part set written by the Node.js edition (same sheetfold/1 manifest)', function (): void {
    $manifestPath = __DIR__ . '/fixtures/js-set/manifest.json';
    $manifest = Sheetfold\ImportSet::loadManifest($manifestPath);
    assert_same('sheetfold/1', $manifest['format']);
    assert_same(10, $manifest['totalRows']);
    assert_same(2, count($manifest['parts']));
    assert_same([], verifySet($manifestPath));

    $rows = [];
    foreach (importSet($manifestPath) as $row) {
        $rows[] = $row;
    }
    assert_same(10, count($rows));
    foreach ($rows as $i => $row) {
        assert_same($i, $row['index']);
        $amount = $i * 1.25;
        if ($amount == (int) $amount) {
            $amount = (int) $amount; // whole numbers arrive as ints
        }
        assert_same([$i, 'user ' . $i, '城市 ' . ($i % 3), $amount], $row['values']);
    }
    assert_same('part-0001.xlsx', $rows[0]['part']);
    assert_same('Sheet1', $rows[0]['sheet']);
    assert_same(2, $rows[0]['rowNumber']);
    assert_same('part-0001.xlsx', $rows[5]['part']);
    assert_same('Sheet1_2', $rows[5]['sheet']);
    assert_same('part-0002.xlsx', $rows[6]['part']);
    assert_same('Sheet1_3', $rows[6]['sheet']);
    assert_same(['part' => 'part-0002.xlsx', 'sheet' => 'Sheet1_3', 'rowNumber' => 3], locateRow($manifest, 7));
});
