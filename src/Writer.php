<?php

declare(strict_types=1);

namespace Sheetfold;

/**
 * Bounded-memory xlsx writer with automatic splitting into parts (files) and sheets.
 *
 * Every cell is written as inlineStr / number / boolean / date serial: there is no shared
 * string table at all, so memory does not grow with the number of unique strings either.
 */
final class Writer
{
    public const VERSION = '0.1.0';
    private const MAX_CELL_CHARS = 32767;
    private const EXCEL_EPOCH_OFFSET_DAYS = 25569; // 1970-01-01 in Excel serial days

    /**
     * @param iterable<array<int, mixed>> $rows
     * @param array{outDir: string, rowsPerFile?: int, rowsPerSheet?: int, prefix?: string, sheetName?: string,
     *              header?: ?array, compress?: bool, level?: int, manifestName?: ?string, onProgress?: ?callable} $options
     * @return array<string, mixed> manifest
     */
    public static function writeChunks(iterable $rows, array $options = []): array
    {
        $outDir = $options['outDir'] ?? null;
        if (!is_string($outDir) || $outDir === '') {
            throw new SheetfoldException('writeChunks: outDir is required');
        }
        $rowsPerFile = (int) ($options['rowsPerFile'] ?? 500000);
        $rowsPerSheet = (int) ($options['rowsPerSheet'] ?? 500000);
        if ($rowsPerFile <= 0 || $rowsPerSheet <= 0) {
            throw new SheetfoldException('writeChunks: rowsPerFile/rowsPerSheet must be positive');
        }
        $prefix = (string) ($options['prefix'] ?? 'part');
        $sheetName = (string) ($options['sheetName'] ?? 'Sheet1');
        $header = $options['header'] ?? null;
        if ($header !== null) {
            $header = array_values((array) $header);
        }
        $compress = (bool) ($options['compress'] ?? true);
        $level = max(0, min(9, (int) ($options['level'] ?? 1)));
        $manifestName = $options['manifestName'] ?? 'manifest.json';
        $onProgress = $options['onProgress'] ?? null;

        if (!is_dir($outDir) && !@mkdir($outDir, 0777, true) && !is_dir($outDir)) {
            throw new SheetfoldException("writeChunks: cannot create directory {$outDir}");
        }

        $parts = [];
        $part = null;
        $partIndex = 0;
        $sheetIndex = 0;
        $totalRows = 0;
        $fileName = '';

        $openPart = static function () use (&$part, &$partIndex, &$fileName, $outDir, $prefix, $compress, $level): void {
            $partIndex++;
            $fileName = $prefix . '-' . str_pad((string) $partIndex, 4, '0', STR_PAD_LEFT) . '.xlsx';
            $part = new PartWriter($outDir . DIRECTORY_SEPARATOR . $fileName, $level, $compress);
        };

        $closePart = static function () use (&$part, &$parts, &$fileName): void {
            if ($part === null) {
                return;
            }
            if ($part->current !== null) {
                $part->closeSheet();
            }
            $summary = $part->finish();
            $parts[] = [
                'file' => $fileName,
                'bytes' => $summary['bytes'],
                'sha256' => $summary['sha256'],
                'rows' => $part->rows,
                'sheets' => $part->sheets,
            ];
            $part = null;
        };

        try {
            foreach ($rows as $values) {
                if (!is_array($values)) {
                    throw new \TypeError('writeChunks: each row must be an array');
                }
                if ($part === null) {
                    $openPart();
                }
                if ($part->current === null) {
                    $part->openSheet(self::sheetNameFor($sheetName, $sheetIndex), $header, $totalRows);
                    $sheetIndex++;
                }
                $part->addRow($values);
                $totalRows++;

                if ($part->current['rows'] >= $rowsPerSheet) {
                    $part->closeSheet();
                    if ($part->rows >= $rowsPerFile) {
                        $closePart();
                    }
                } elseif ($part->rows >= $rowsPerFile) {
                    $closePart();
                }
                if ($onProgress !== null && $totalRows % 100000 === 0) {
                    $onProgress(['parts' => count($parts) + ($part !== null ? 1 : 0), 'rows' => $totalRows]);
                }
            }
        } catch (\Throwable $e) {
            if ($part !== null) {
                $part->abort();
            }
            throw $e;
        }

        if ($part !== null) {
            $closePart();
        }

        $manifest = [
            'format' => 'sheetfold/1',
            'version' => self::VERSION,
            'createdAt' => (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->format('Y-m-d\TH:i:s.v\Z'),
            'rowsPerFile' => $rowsPerFile,
            'rowsPerSheet' => $rowsPerSheet,
            'hasHeader' => $header !== null,
            'columns' => $header !== null
                ? array_map(static fn ($v) => $v === null ? null : (string) $v, $header)
                : null,
            'totalRows' => $totalRows,
            'parts' => $parts,
        ];
        if ($manifestName !== null && $manifestName !== '') {
            $json = json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            if ($json === false) {
                throw new SheetfoldException('writeChunks: cannot encode manifest: ' . json_last_error_msg());
            }
            file_put_contents($outDir . DIRECTORY_SEPARATOR . $manifestName, $json . "\n");
        }
        return $manifest;
    }

    public static function sheetNameFor(string $base, int $index): string
    {
        $safe = (string) preg_replace('/[\\\\\/?*\[\]:]/', '_', $base);
        if (function_exists('mb_substr')) {
            $safe = mb_substr($safe, 0, 24, 'UTF-8');
        } else {
            $safe = substr($safe, 0, 24);
        }
        if ($safe === '') {
            $safe = 'Sheet';
        }
        return $index === 0 ? $safe : $safe . '_' . ($index + 1);
    }

    /** @param list<mixed> $values */
    public static function serializeRow(int $rowNumber, array $values): string
    {
        $xml = '<row r="' . $rowNumber . '">';
        $c = 0;
        foreach ($values as $value) {
            $ref = Xml::columnName($c) . $rowNumber;
            $c++;
            if ($value === null || $value === '') {
                continue;
            }
            if (is_int($value)) {
                $xml .= '<c r="' . $ref . '"><v>' . $value . '</v></c>';
            } elseif (is_bool($value)) {
                $xml .= '<c r="' . $ref . '" t="b"><v>' . ($value ? '1' : '0') . '</v></c>';
            } elseif (is_float($value)) {
                if (!is_finite($value)) {
                    continue;
                }
                $xml .= '<c r="' . $ref . '"><v>' . json_encode($value) . '</v></c>';
            } elseif ($value instanceof \DateTimeInterface) {
                $xml .= '<c r="' . $ref . '" s="1"><v>' . self::dateToSerial($value) . '</v></c>';
            } else {
                if (is_object($value) && method_exists($value, '__toString')) {
                    $text = (string) $value;
                } elseif (is_scalar($value)) {
                    $text = (string) $value;
                } else {
                    throw new \TypeError('writeChunks: row values must be scalars, dates or stringable objects');
                }
                if (function_exists('mb_strlen')) {
                    if (mb_strlen($text, 'UTF-8') > self::MAX_CELL_CHARS) {
                        $text = mb_substr($text, 0, self::MAX_CELL_CHARS, 'UTF-8');
                    }
                } elseif (strlen($text) > self::MAX_CELL_CHARS) {
                    $text = substr($text, 0, self::MAX_CELL_CHARS);
                }
                $xml .= '<c r="' . $ref . '" t="inlineStr"><is><t xml:space="preserve">' . Xml::escape($text) . '</t></is></c>';
            }
        }
        return $xml . '</row>';
    }

    public static function dateToSerial(\DateTimeInterface $date): string
    {
        $serial = ((int) $date->format('U')) / 86400
            + ((int) $date->format('u')) / 86400000000
            + self::EXCEL_EPOCH_OFFSET_DAYS;
        return rtrim(rtrim(sprintf('%.10F', $serial), '0'), '.');
    }
}
