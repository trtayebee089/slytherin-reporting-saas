<?php

namespace App\Support;

/**
 * CSV for downloads. Text that a spreadsheet would treat as a formula (=, +, -, @, tab, CR) is
 * prefixed with an apostrophe; real numbers are written as numbers so they stay numeric.
 */
final class CsvWriter
{
    public static function cell(mixed $v): string
    {
        if ($v === null) {
            return '';
        }
        if (is_int($v) || is_float($v)) {
            return (string) $v;
        }
        $s = (string) $v;
        if ($s !== '' && preg_match('/^[=+\-@\t\r]/', $s)) {
            $s = "'".$s;
        }

        return preg_match('/[",\r\n]/', $s) ? '"'.str_replace('"', '""', $s).'"' : $s;
    }

    /** @param iterable<list<mixed>> $rows */
    public static function build(array $header, iterable $rows): string
    {
        $out = "\xEF\xBB\xBF".implode(',', array_map([self::class, 'cell'], $header))."\r\n";
        foreach ($rows as $row) {
            $out .= implode(',', array_map([self::class, 'cell'], $row))."\r\n";
        }

        return $out;
    }
}
