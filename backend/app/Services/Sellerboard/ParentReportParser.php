<?php

namespace App\Services\Sellerboard;

use App\Support\Import\FormulaValue;
use App\Support\Import\SheetReader;
use Illuminate\Validation\ValidationException;

/**
 * Reads the Sellerboard Dashboard export "Products, group by parent" (XLSX or CSV), e.g.
 * "WavesRx_Dashboard_Products_Group_by_Parent_01_12_2025-10_12_2025_(…)_sellerboard.com.xlsx".
 *
 * Layout: header on row 1 (Product, ASIN, SKU, Units, Refunds, Sales, Promo, Ads, the ad types,
 * % Refunds, Sellable Quota, Refund cost, Amazon fees, Cost of Goods, Shipping, Gross profit,
 * Net profit, Estimated payout, Expenses, Margin, ROI, BSR, TACOS, Sessions, Unit Session
 * Percentage, Average Sales Price), then for each parent:
 * - a parent row: SKU empty, ASIN = parent ASIN, figures = the parent's totals;
 * - its child rows: SKU set, product name followed by a "COG: x / Price: y" line.
 * Products without variations come as a SKU row whose name has no "COG:" line; they are their
 * own parent (several SKUs of the same ASIN are added up). Costs are exported as negative
 * numbers and returned as amounts spent (a credit stays negative).
 */
final class ParentReportParser
{
    /** lower-cased header => field */
    private const HEADERS = [
        'product' => 'product',
        'asin' => 'asin',
        'sku' => 'sku',
        'units' => 'units',
        'refunds' => 'refundUnits',
        'sales' => 'sales',
        'promo' => 'promo',
        'ads' => 'ads',
        'sponsored products (ppc)' => 'sp',
        'sponsored display' => 'sd',
        'sponsored brands (hsa)' => 'sb',
        'sponsored brands video' => 'sbv',
        'refund cost' => 'refundCost',
        'amazon fees' => 'amazonFees',
        'cost of goods' => 'cogs',
        'gross profit' => 'grossProfit',
        'net profit' => 'netProfit',
        'sessions' => 'sessions',
    ];

    /** Exported as negative amounts; returned as amounts spent */
    private const COSTS = ['promo', 'ads', 'sp', 'sd', 'sb', 'sbv', 'refundCost', 'amazonFees', 'cogs'];

    private const NUMBERS = ['units', 'refundUnits', 'sales', 'promo', 'ads', 'sp', 'sd', 'sb', 'sbv', 'refundCost', 'amazonFees', 'cogs', 'grossProfit', 'netProfit', 'sessions'];

    /**
     * @return array{rows: int, parents: array<string, array<string, mixed>>, period: array{0: string, 1: string}|null}
     */
    public static function parse(string $path, string $format, ?string $fileName = null): array
    {
        $map = null;
        $rows = 0;
        $parents = [];
        $current = null;   // parent ASIN of the group being read
        foreach ((new SheetReader($path, $format))->rows() as $n => $row) {
            foreach ($row as $v) {
                if ($v instanceof FormulaValue) {
                    throw ValidationException::withMessages(['file' => "Row $n contains a formula. Upload the file exactly as Sellerboard exported it."]);
                }
            }
            if ($map === null) {
                $map = self::header($row);
                if ($map === null && $n >= 10) {
                    break;
                }

                continue;
            }
            $cell = fn (string $f) => isset($map[$f]) ? ($row[$map[$f]] ?? null) : null;
            $asin = strtoupper(trim((string) $cell('asin')));
            if (! preg_match('/^[A-Z0-9]{10}$/', $asin)) {
                continue; // blank, total or note line
            }
            $rows++;
            $sku = trim((string) $cell('sku'));
            $name = (string) $cell('product');
            $values = [];
            foreach (self::NUMBERS as $f) {
                $values[$f] = self::number($cell($f));
            }
            foreach (self::COSTS as $f) {
                $values[$f] = -$values[$f];
            }

            if ($sku === '') {
                // Parent row: its figures are the group's totals
                $current = $asin;
                $parents[$asin] = ['asin' => $asin, 'title' => self::title($name), 'standalone' => false] + $values;

                continue;
            }
            if (preg_match('/\nCOG:/u', str_replace("\r", '', $name)) && $current !== null) {
                continue; // child of the current parent, already in its totals
            }
            // A product without variations: its own parent, SKUs of the same ASIN added up
            $current = null;
            if (isset($parents[$asin]) && $parents[$asin]['standalone']) {
                foreach (self::NUMBERS as $f) {
                    $parents[$asin][$f] = $parents[$asin][$f] === null || $values[$f] === null
                        ? ($parents[$asin][$f] ?? $values[$f])
                        : $parents[$asin][$f] + $values[$f];
                }
            } elseif (! isset($parents[$asin])) {
                $parents[$asin] = ['asin' => $asin, 'title' => self::title($name), 'standalone' => true] + $values;
            }
        }
        if ($map === null) {
            throw ValidationException::withMessages(['file' => 'This does not look like the Sellerboard Dashboard export "Products, group by parent" (columns Product, ASIN, SKU, Units, Sales not found).']);
        }

        return ['rows' => $rows, 'parents' => $parents, 'period' => self::periodFromName($fileName)];
    }

    /** Column index per field, or null when this row is not the header */
    private static function header(array $row): ?array
    {
        $map = [];
        foreach ($row as $i => $cell) {
            $key = mb_strtolower(preg_replace('/\s+/u', ' ', trim((string) (is_scalar($cell) ? $cell : ''))));
            if (isset(self::HEADERS[$key]) && ! isset($map[self::HEADERS[$key]])) {
                $map[self::HEADERS[$key]] = $i;
            }
        }

        return isset($map['product'], $map['asin'], $map['sku'], $map['units'], $map['sales']) ? $map : null;
    }

    /** Numbers as exported ("-", "∞" and blanks are no value); decimal commas are not used */
    private static function number(mixed $v): ?float
    {
        if (is_int($v) || is_float($v)) {
            return (float) $v;
        }
        $s = str_replace([',', ' ', '$'], '', trim((string) $v));

        return is_numeric($s) ? (float) $s : null;
    }

    /** First line of the product name (child names carry a "COG / Price" line) */
    private static function title(string $name): string
    {
        return mb_substr(trim(strtok(str_replace("\r", '', $name), "\n") ?: $name), 0, 500);
    }

    /** "…_01_12_2025-10_12_2025_…" → ['2025-12-01', '2025-12-10'] (Sellerboard names use DD_MM_YYYY) */
    public static function periodFromName(?string $name): ?array
    {
        if (! $name || ! preg_match('/(\d{2})_(\d{2})_(\d{4})-(\d{2})_(\d{2})_(\d{4})/', $name, $m)) {
            return null;
        }
        if (! checkdate((int) $m[2], (int) $m[1], (int) $m[3]) || ! checkdate((int) $m[5], (int) $m[4], (int) $m[6])) {
            return null;
        }
        $from = "$m[3]-$m[2]-$m[1]";
        $to = "$m[6]-$m[5]-$m[4]";

        return $from <= $to ? [$from, $to] : null;
    }
}
