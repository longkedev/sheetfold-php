<?php

declare(strict_types=1);

namespace Sheetfold;

/** Minimal XML helpers shared by the reader and the writer. */
final class Xml
{
    public static function decode(string $value): string
    {
        if (!str_contains($value, '&')) {
            return $value;
        }
        return html_entity_decode($value, ENT_QUOTES | ENT_XML1, 'UTF-8');
    }

    /**
     * Decode raw XML character data: entity references are decoded, `<![CDATA[...]]>` wrappers
     * are unwrapped (their payload is literal text, so it must not be entity-decoded again).
     */
    public static function decodeText(string $raw): string
    {
        if (!str_contains($raw, '<![CDATA[')) {
            return self::decode($raw);
        }
        $out = '';
        $pos = 0;
        while (($start = strpos($raw, '<![CDATA[', $pos)) !== false) {
            $out .= self::decode(substr($raw, $pos, $start - $pos));
            $end = strpos($raw, ']]>', $start + 9);
            if ($end === false) {
                $out .= substr($raw, $start + 9);
                return $out;
            }
            $out .= substr($raw, $start + 9, $end - $start - 9);
            $pos = $end + 3;
        }
        return $out . self::decode(substr($raw, $pos));
    }

    public static function escape(string $value): string
    {
        // XML 1.0 forbids most control characters outright
        if (preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', $value)) {
            $value = (string) preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', '', $value);
        }
        return htmlspecialchars($value, ENT_QUOTES | ENT_XML1, 'UTF-8');
    }

    /** Read one attribute out of a raw attribute string, e.g. `r="A1" t="s"`. */
    public static function attr(string $attrs, string $name): ?string
    {
        if (preg_match('/(?:^|\s)' . preg_quote($name, '/') . '="([^"]*)"/', $attrs, $m)) {
            return self::decode($m[1]);
        }
        return null;
    }

    /** 0-based column index -> letters (0 -> A, 26 -> AA). */
    public static function columnName(int $index): string
    {
        $n = $index + 1;
        $out = '';
        while ($n > 0) {
            $rem = ($n - 1) % 26;
            $out = chr(65 + $rem) . $out;
            $n = intdiv($n - 1, 26);
        }
        return $out;
    }

    /** Cell reference (A1, BC12) -> 0-based column index. */
    public static function columnIndex(string $ref): int
    {
        $n = 0;
        $len = strlen($ref);
        for ($i = 0; $i < $len; $i++) {
            $code = ord($ref[$i]);
            if ($code < 65 || $code > 90) {
                break;
            }
            $n = $n * 26 + ($code - 64);
        }
        return $n - 1;
    }

    /** Concatenate every <t> inside a string item, skipping phonetic runs (<rPh>). */
    public static function textOf(string $inner): string
    {
        // fast path: a single <t> run (inline strings, the common case)
        $first = strpos($inner, '<t');
        if ($first === false) {
            return '';
        }
        $gt = strpos($inner, '>', $first);
        if ($gt !== false && strpos($inner, '<t', $first + 2) === false && !str_contains($inner, '<rPh') && !str_contains($inner, '<![CDATA[')) {
            $last = strrpos($inner, '</t>');
            if ($last !== false && $last > $gt) {
                return self::decode(substr($inner, $gt + 1, $last - $gt - 1));
            }
            return '';
        }
        $body = $inner;
        if (str_contains($body, '<rPh')) {
            $body = (string) preg_replace('/<rPh\b.*?<\/rPh>/s', '', $body);
        }
        if (!preg_match_all('/<t\b[^>]*>(.*?)<\/t>/s', $body, $m)) {
            return '';
        }
        $out = '';
        foreach ($m[1] as $text) {
            $out .= self::decodeText($text);
        }
        return $out;
    }
}
