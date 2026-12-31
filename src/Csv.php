<?php

declare(strict_types=1);

namespace Sheetfold;

/** Streaming CSV parser (RFC 4180 style: quotes, doubled quotes, embedded newlines, CRLF, BOM). */
final class Csv
{
    /**
     * @param resource|string $source stream resource, or a string containing CSV text
     * @param array{delimiter?: string} $options
     * @return \Generator<int, list<string>>
     */
    public static function parse($source, array $options = []): \Generator
    {
        $delimiter = $options['delimiter'] ?? ',';
        $field = '';
        $fields = [];
        $inQuotes = false;
        $any = false;
        $first = true;

        if (is_resource($source)) {
            $chunks = (static function () use ($source): \Generator {
                while (!feof($source)) {
                    $data = fread($source, 65536);
                    if ($data === false || $data === '') {
                        break;
                    }
                    yield $data;
                }
            })();
        } elseif (is_string($source)) {
            $chunks = [$source];
        } else {
            throw new \TypeError('parseCsv: source must be a stream resource or a string');
        }

        foreach ($chunks as $text) {
            if ($first) {
                if (str_starts_with($text, "\xEF\xBB\xBF")) {
                    $text = substr($text, 3);
                }
                $first = false;
            }
            $len = strlen($text);
            for ($i = 0; $i < $len; $i++) {
                $ch = $text[$i];
                if ($inQuotes) {
                    if ($ch === '"') {
                        if ($i + 1 < $len && $text[$i + 1] === '"') {
                            $field .= '"';
                            $i++;
                        } else {
                            $inQuotes = false;
                        }
                    } else {
                        $field .= $ch;
                    }
                } elseif ($ch === '"' && $field === '') {
                    $inQuotes = true;
                    $any = true;
                } elseif ($ch === $delimiter) {
                    $fields[] = $field;
                    $field = '';
                    $any = true;
                } elseif ($ch === "\r") {
                    // handled by the following \n
                } elseif ($ch === "\n") {
                    if ($any || $field !== '' || $fields !== []) {
                        $fields[] = $field;
                        yield $fields;
                        $fields = [];
                        $field = '';
                        $any = false;
                    }
                } else {
                    $field .= $ch;
                    $any = true;
                }
            }
        }
        if ($any || $field !== '' || $fields !== []) {
            $fields[] = $field;
            yield $fields;
        }
    }
}
