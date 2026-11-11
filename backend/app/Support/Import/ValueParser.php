<?php

namespace App\Support\Import;

use App\Enums\Marketplace;
use DateTimeImmutable;
use DateTimeInterface;
use InvalidArgumentException;

/**
 * Parses one imported cell into a canonical value or throws InvalidArgumentException with a
 * message for the user. Rules are deliberately strict (docs/data-feeder.md):
 * - money: "1234.56", "1,234.56", "$1,234.56", "(12.50)", "-12.5"; a comma is only accepted as a
 *   thousands separator ("1,234"), never as a decimal comma ("12,5" is rejected as ambiguous);
 * - integers: whole numbers only;
 * - dates: Excel dates, YYYY-MM-DD (time ignored), DD.MM.YYYY or with a month name
 *   (01-Jun-25, 1 Jun 2025, Jun 1, 2025; two-digit years are 20YY); slash dates are ambiguous
 *   between US and European order unless the batch states the format;
 * - empty cells are null (missing), an explicit 0 stays 0.
 */
final class ValueParser
{
    public const CURRENCIES = ['USD', 'CAD', 'MXN', 'BRL', 'GBP', 'EUR', 'SEK', 'PLN', 'TRY', 'AED', 'SAR', 'EGP', 'INR', 'JPY', 'SGD', 'AUD'];

    public static function isEmpty(mixed $v): bool
    {
        return $v === null || (is_string($v) && trim($v) === '');
    }

    /** @return string decimal string with up to 4 places, exact (no float rounding drift) */
    public static function money(mixed $v): string
    {
        if (is_int($v)) {
            return (string) $v;
        }
        if (is_float($v)) {
            if (! is_finite($v)) {
                throw new InvalidArgumentException('is not a number');
            }

            return self::normalizeDecimal(sprintf('%.6F', $v));
        }
        $s = trim((string) $v);
        $negative = false;
        if (preg_match('/^\((.*)\)$/', $s, $m)) {
            $negative = true;
            $s = $m[1];
        }
        $s = preg_replace('/[\s\x{00A0}]/u', '', $s) ?? $s;
        for ($i = 0; $i < 2; $i++) {
            // Sign and currency marks in either order: "-$12", "$-12", "CA$12", "12 EUR"; one sign at most
            if (str_starts_with($s, '-')) {
                if ($negative) {
                    throw new InvalidArgumentException('is not a number');
                }
                $negative = true;
                $s = substr($s, 1);
            }
            $s = preg_replace(['/^(?:[A-Z]{0,3}[$£€¥]|[A-Z]{3})/u', '/(?:[A-Z]{3}|[$£€¥])$/u'], '', $s) ?? $s;
        }
        if (preg_match('/^\d{1,3}(,\d{3})+(\.\d+)?$/', $s)) {
            $s = str_replace(',', '', $s);
        } elseif (str_contains($s, ',')) {
            throw new InvalidArgumentException('uses a comma as decimal separator (ambiguous); export with "." decimals');
        }
        if (! preg_match('/^\d+(\.\d+)?$/', $s)) {
            throw new InvalidArgumentException('is not a number');
        }

        return ($negative && (float) $s != 0 ? '-' : '').self::normalizeDecimal($s);
    }

    private static function normalizeDecimal(string $s): string
    {
        $neg = str_starts_with($s, '-');
        $s = ltrim($s, '-');
        [$int, $frac] = array_pad(explode('.', $s, 2), 2, '');
        if (strlen(rtrim($frac, '0')) > 4) {
            // Amounts are stored with 4 decimals; round half up on the string
            $frac = substr(rtrim($frac, '0'), 0, 5);
            $rounded = bcadd($int.'.'.substr($frac, 0, 4), substr($frac, 4, 1) >= '5' ? '0.0001' : '0', 4);
            [$int, $frac] = explode('.', $rounded);
        }
        $int = ltrim($int, '0') ?: '0';
        $frac = rtrim(substr($frac, 0, 4), '0');

        return ($neg ? '-' : '').$int.($frac !== '' ? '.'.$frac : '');
    }

    /**
     * A ratio as a tool exported it: "5.56 %" → "0.0556", "-12.5%" → "-0.125". A plain number is
     * kept as a number (cost per click, average price): "16.0252380952" → "16.0252".
     */
    public static function ratio(mixed $v): string
    {
        $s = is_string($v) ? trim($v) : $v;
        $percent = is_string($s) && str_ends_with($s, '%');
        if ($percent) {
            $s = rtrim(substr($s, 0, -1));
        }
        $n = self::money($s);
        $value = $percent ? bcdiv($n, '100', 8) : $n;
        // Round half away from zero to 6 decimals, then drop trailing zeros
        $rounded = bcadd($value, (str_starts_with($value, '-') ? '-' : '').'0.0000005', 6);
        $out = rtrim(rtrim($rounded, '0'), '.');

        return $out === '-0' || $out === '' ? '0' : $out;
    }

    public static function integer(mixed $v): int
    {
        if (is_int($v)) {
            return $v;
        }
        if (is_float($v) && floor($v) == $v && abs($v) < 1e15) {
            return (int) $v;
        }
        $s = str_replace(',', '', trim((string) $v));
        if (preg_match('/^-?\d+(\.0+)?$/', $s)) {
            return (int) $s;
        }
        throw new InvalidArgumentException('is not a whole number');
    }

    /** @param 'auto'|'m/d/Y'|'d/m/Y' $format */
    public static function date(mixed $v, string $format = 'auto'): string
    {
        if ($v instanceof DateTimeInterface) {
            return $v->format('Y-m-d');
        }
        // A numeric XLSX cell in a date column is an Excel day number whose date formatting was lost
        // (pasted as values); only whole numbers for 1982–2119, so amounts are never read as dates
        if ((is_int($v) || (is_float($v) && floor($v) === $v)) && $v >= 30000 && $v <= 80000) {
            return (new DateTimeImmutable('1899-12-30'))->modify('+'.(int) $v.' days')->format('Y-m-d');
        }
        $s = trim((string) $v);
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})(?:[ T]\d{2}:\d{2}(?::\d{2}(?:\.\d+)?)?(?:Z|[+-]\d{2}:?\d{2})?)?$/', $s, $m)) {
            return self::checked((int) $m[1], (int) $m[2], (int) $m[3], $s);
        }
        if (preg_match('/^(\d{1,2})\.(\d{1,2})\.(\d{4})$/', $s, $m)) {
            return self::checked((int) $m[3], (int) $m[2], (int) $m[1], $s);
        }
        // Month names are unambiguous: 01-Jun-25, 1 Jun 2025, Jun 1, 2025 (two-digit years are 20YY)
        if (preg_match('/^(\d{1,2})[- ]([A-Za-z]{3,9})[- ,]+(\d{2}|\d{4})$/', $s, $m)) {
            return self::checked(self::year($m[3]), self::month($m[2], $s), (int) $m[1], $s);
        }
        if (preg_match('/^([A-Za-z]{3,9})\.? (\d{1,2}),? (\d{4})$/', $s, $m)) {
            return self::checked((int) $m[3], self::month($m[1], $s), (int) $m[2], $s);
        }
        if (preg_match('/^(\d{1,2})\/(\d{1,2})\/(\d{4})$/', $s, $m)) {
            return match ($format) {
                'm/d/Y' => self::checked((int) $m[3], (int) $m[1], (int) $m[2], $s),
                'd/m/Y' => self::checked((int) $m[3], (int) $m[2], (int) $m[1], $s),
                default => throw new InvalidArgumentException("\"$s\" is ambiguous (US or European order?); choose the date format"),
            };
        }
        throw new InvalidArgumentException("\"$s\" is not a recognised date (use YYYY-MM-DD)");
    }

    private static function year(string $y): int
    {
        return strlen($y) === 2 ? 2000 + (int) $y : (int) $y;
    }

    private static function month(string $name, string $raw): int
    {
        $months = ['jan' => 1, 'feb' => 2, 'mar' => 3, 'apr' => 4, 'may' => 5, 'jun' => 6, 'jul' => 7, 'aug' => 8, 'sep' => 9, 'oct' => 10, 'nov' => 11, 'dec' => 12];
        $key = strtolower(substr($name, 0, 3));
        $full = ['january', 'february', 'march', 'april', 'may', 'june', 'july', 'august', 'september', 'october', 'november', 'december', 'sept'];
        if (! isset($months[$key]) || (strlen($name) > 3 && ! in_array(strtolower($name), $full, true))) {
            throw new InvalidArgumentException("\"$raw\" is not a recognised date (use YYYY-MM-DD)");
        }

        return $months[$key];
    }

    private static function checked(int $y, int $m, int $d, string $raw): string
    {
        if (! checkdate($m, $d, $y) || $y < 2000 || $y > 2100) {
            throw new InvalidArgumentException("\"$raw\" is not a valid date");
        }

        return (new DateTimeImmutable(sprintf('%04d-%02d-%02d', $y, $m, $d)))->format('Y-m-d');
    }

    public static function currency(mixed $v): string
    {
        $s = strtoupper(trim((string) $v));
        if (! in_array($s, self::CURRENCIES, true)) {
            throw new InvalidArgumentException("\"$s\" is not a supported currency code");
        }

        return $s;
    }

    /** Amazon market code from a code or a country name ("Germany (EUR)" → DE) */
    public static function market(mixed $v): string
    {
        $raw = trim((string) $v);
        $s = strtoupper(preg_replace('/\s*\([A-Z]{3}\)\s*$/i', '', $raw) ?? $raw);
        $s = $s === 'GB' ? 'UK' : $s;
        if (array_key_exists($s, config('data_feeder.markets'))) {
            return $s;
        }
        $alias = config('data_feeder.market_aliases')[strtolower($s)] ?? null;
        if ($alias) {
            return $alias;
        }
        throw new InvalidArgumentException("\"$raw\" is not a recognised Amazon marketplace");
    }

    /** One of the dashboard's marketplaces (US, UK, CA, AU); blank means "all" */
    public static function dashboardMarketplace(mixed $v): ?string
    {
        if (self::isEmpty($v) || strtoupper(trim((string) $v)) === 'ALL') {
            return null;
        }
        $code = self::market($v);
        if (! in_array($code, Marketplace::codes(), true)) {
            throw new InvalidArgumentException("\"$code\" is not one of this dashboard's marketplaces (US, UK, CA, AU)");
        }

        return $code;
    }

    public static function asin(mixed $v): string
    {
        $s = strtoupper(trim((string) $v));
        if (! preg_match('/^[A-Z0-9]{10}$/', $s)) {
            throw new InvalidArgumentException("\"$s\" is not a valid ASIN");
        }

        return $s;
    }

    /** An ASIN, or null for the "no product" markers exports use ("NA", "N/A", "-", "None") */
    public static function asinOrNone(mixed $v): ?string
    {
        return in_array(strtoupper(trim((string) $v)), ['NA', 'N/A', '-', 'NONE'], true) ? null : self::asin($v);
    }

    public static function text(mixed $v, int $max = 500): string
    {
        $s = trim((string) $v);
        if (mb_strlen($s) > $max) {
            throw new InvalidArgumentException("is longer than $max characters");
        }

        return $s;
    }

    /** An http(s) URL (product images) */
    public static function url(mixed $v): string
    {
        $s = self::text($v, 500);
        if (! filter_var($s, FILTER_VALIDATE_URL) || ! preg_match('#^https?://#i', $s)) {
            throw new InvalidArgumentException('is not an http(s) URL');
        }

        return $s;
    }

    /** Header text normalized for alias matching */
    public static function headerKey(mixed $v): string
    {
        return preg_replace('/[^a-z0-9%]+/', '', strtolower(trim((string) $v))) ?? '';
    }
}
