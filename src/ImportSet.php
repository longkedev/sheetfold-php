<?php

declare(strict_types=1);

namespace Sheetfold;

/**
 * Read a multi-part set produced by writeChunks (from this package or from the Node.js
 * edition — the manifest format sheetfold/1 is shared) as one logical, ordered row stream.
 */
final class ImportSet
{
    /** @return array<string, mixed> */
    public static function loadManifest(string $manifestPath): array
    {
        $raw = @file_get_contents($manifestPath);
        if ($raw === false) {
            throw new SheetfoldException("manifest not found: {$manifestPath}");
        }
        $data = json_decode($raw, true);
        if (!is_array($data) || !isset($data['parts']) || !is_array($data['parts'])) {
            throw new SheetfoldException("invalid manifest: {$manifestPath}");
        }
        return $data;
    }

    /**
     * Flatten a manifest into its sheet segments in logical order.
     * @param array<string, mixed> $manifest
     * @return list<array{part: string, sheet: string, rows: int, startIndex: int, firstDataRow: int}>
     */
    public static function segments(array $manifest): array
    {
        $out = [];
        foreach ($manifest['parts'] as $part) {
            foreach ($part['sheets'] as $sheet) {
                $out[] = [
                    'part' => $part['file'],
                    'sheet' => $sheet['name'],
                    'rows' => $sheet['rows'],
                    'startIndex' => $sheet['startIndex'],
                    'firstDataRow' => $sheet['firstDataRow'],
                ];
            }
        }
        return $out;
    }

    /**
     * Map a global 0-based data row index back to { part, sheet, rowNumber }.
     * @param array<string, mixed> $manifest
     * @return array{part: string, sheet: string, rowNumber: int}|null
     */
    public static function locateRow(array $manifest, int $index): ?array
    {
        foreach (self::segments($manifest) as $segment) {
            if ($index >= $segment['startIndex'] && $index < $segment['startIndex'] + $segment['rows']) {
                return [
                    'part' => $segment['part'],
                    'sheet' => $segment['sheet'],
                    'rowNumber' => $segment['firstDataRow'] + ($index - $segment['startIndex']),
                ];
            }
        }
        return null;
    }

    public static function sha256File(string $filePath): string
    {
        $digest = hash_file('sha256', $filePath);
        if ($digest === false) {
            throw new SheetfoldException("cannot hash {$filePath}");
        }
        return $digest;
    }

    /**
     * Verify sizes, hashes and row counts of a manifest on disk. Returns problems (empty = ok).
     * @param string|array<string, mixed> $manifestOrPath
     * @return list<string>
     */
    public static function verifySet($manifestOrPath): array
    {
        $isPath = is_string($manifestOrPath);
        $manifest = $isPath ? self::loadManifest($manifestOrPath) : $manifestOrPath;
        $baseDir = $isPath ? dirname((string) realpath($manifestOrPath)) : (getcwd() ?: '.');
        $problems = [];
        $total = 0;
        foreach ($manifest['parts'] as $part) {
            $filePath = $baseDir . DIRECTORY_SEPARATOR . $part['file'];
            $total += (int) $part['rows'];
            if (!is_file($filePath)) {
                $problems[] = $part['file'] . ': missing';
                continue;
            }
            $size = filesize($filePath);
            if (isset($part['bytes']) && $size !== $part['bytes']) {
                $problems[] = $part['file'] . ": size {$size} != {$part['bytes']}";
            }
            if (!empty($part['sha256'])) {
                if (self::sha256File($filePath) !== $part['sha256']) {
                    $problems[] = $part['file'] . ': sha256 mismatch';
                }
            }
        }
        if (isset($manifest['totalRows']) && $total !== (int) $manifest['totalRows']) {
            $problems[] = "totalRows {$total} != {$manifest['totalRows']}";
        }
        return $problems;
    }

    /**
     * Stream all parts of a manifest as one logical sequence of rows.
     *
     * @param string|array<string, mixed> $manifestOrPath
     * @param array{verify?: bool, baseDir?: string, skipHeader?: bool, readOptions?: array<string, mixed>} $options
     * @return \Generator<int, array{index: int, rowNumber: int, values: list<mixed>, part: string, sheet: string}>
     */
    public static function rows($manifestOrPath, array $options = []): \Generator
    {
        $isPath = is_string($manifestOrPath);
        $manifest = $isPath ? self::loadManifest($manifestOrPath) : $manifestOrPath;
        $baseDir = $options['baseDir'] ?? ($isPath ? dirname((string) realpath($manifestOrPath)) : (getcwd() ?: '.'));
        $skipHeader = $options['skipHeader'] ?? ($manifest['hasHeader'] ?? false);
        $readOptions = $options['readOptions'] ?? [];

        foreach (self::segments($manifest) as $segment) {
            $filePath = $baseDir . DIRECTORY_SEPARATOR . $segment['part'];
            if (!empty($options['verify'])) {
                $expected = null;
                foreach ($manifest['parts'] as $part) {
                    if ($part['file'] === $segment['part']) {
                        $expected = $part['sha256'] ?? null;
                        break;
                    }
                }
                if ($expected !== null && self::sha256File($filePath) !== $expected) {
                    throw new SheetfoldException("sheetfold: {$segment['part']} failed sha256 verification");
                }
            }
            $localIndex = 0;
            $rowOptions = ['sheet' => $segment['sheet']] + $readOptions;
            foreach (Reader::readRows($filePath, $rowOptions) as $row) {
                if ($skipHeader && $row['rowNumber'] === 1) {
                    continue;
                }
                yield [
                    'index' => $segment['startIndex'] + $localIndex,
                    'rowNumber' => $row['rowNumber'],
                    'values' => $row['values'],
                    'part' => $segment['part'],
                    'sheet' => $segment['sheet'],
                ];
                $localIndex++;
            }
        }
    }
}
