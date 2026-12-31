<?php

declare(strict_types=1);

/**
 * Convenience functions mirroring the Node.js API:
 *
 *   readRows($input, $options)      : Generator<array{rowNumber: int, values: list<mixed>}>
 *   writeChunks($rows, $options)    : array (manifest)
 *   importSet($manifest, $options)  : Generator<array{index, rowNumber, values, part, sheet}>
 *   listSheets($input)              : list<array{name: string, entry: string}>
 *   verifySet($manifest)            : list<string>
 *   locateRow($manifest, $index)    : ?array{part, sheet, rowNumber}
 *   parseCsv($source, $options)     : Generator<list<string>>
 */

namespace Sheetfold;

/**
 * @param string|resource|\SplFileInfo $input
 * @param array<string, mixed> $options
 * @return \Generator<int, array{rowNumber: int, values: list<mixed>}>
 */
function readRows($input, array $options = []): \Generator
{
    return Reader::readRows($input, $options);
}

/**
 * @param string|resource|\SplFileInfo $input
 * @return list<array{name: string, entry: string}>
 */
function listSheets($input): array
{
    return Reader::listSheets($input);
}

/**
 * @param iterable<array<int, mixed>> $rows
 * @param array<string, mixed> $options
 * @return array<string, mixed>
 */
function writeChunks(iterable $rows, array $options = []): array
{
    return Writer::writeChunks($rows, $options);
}

/**
 * @param string|array<string, mixed> $manifestOrPath
 * @param array<string, mixed> $options
 * @return \Generator<int, array{index: int, rowNumber: int, values: list<mixed>, part: string, sheet: string}>
 */
function importSet($manifestOrPath, array $options = []): \Generator
{
    return ImportSet::rows($manifestOrPath, $options);
}

/**
 * @param string|array<string, mixed> $manifestOrPath
 * @return list<string>
 */
function verifySet($manifestOrPath): array
{
    return ImportSet::verifySet($manifestOrPath);
}

/**
 * @param array<string, mixed> $manifest
 * @return array{part: string, sheet: string, rowNumber: int}|null
 */
function locateRow(array $manifest, int $index): ?array
{
    return ImportSet::locateRow($manifest, $index);
}

/**
 * @param resource|string $source
 * @param array{delimiter?: string} $options
 * @return \Generator<int, list<string>>
 */
function parseCsv($source, array $options = []): \Generator
{
    return Csv::parse($source, $options);
}
