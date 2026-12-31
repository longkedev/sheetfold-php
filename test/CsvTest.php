<?php

declare(strict_types=1);

use function Sheetfold\parseCsv;

test('csv: quotes, doubled quotes, embedded newline, CRLF and BOM', function (): void {
    $text = "\xEF\xBB\xBFid,name,note\r\n1,\"cust \"\"A\"\"\",\"line1\nline2\"\r\n2,b,\r\n3,,\" x \"\r\n";
    $rows = iterator_to_array(parseCsv($text), false);
    assert_same([
        ['id', 'name', 'note'],
        ['1', 'cust "A"', "line1\nline2"],
        ['2', 'b', ''],
        ['3', '', ' x '],
    ], $rows);
});

test('csv: tsv delimiter, no trailing newline, stream resource', function (): void {
    $dir = temp_dir('csv');
    try {
        $path = $dir . '/data.tsv';
        file_put_contents($path, "a\tb\n1\t2");
        $fh = fopen($path, 'rb');
        $rows = iterator_to_array(parseCsv($fh, ['delimiter' => "\t"]), false);
        fclose($fh);
        assert_same([['a', 'b'], ['1', '2']], $rows);
    } finally {
        remove_dir($dir);
    }
});

test('csv: empty input yields nothing', function (): void {
    assert_same([], iterator_to_array(parseCsv(''), false));
});
