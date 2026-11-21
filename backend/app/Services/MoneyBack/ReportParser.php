<?php

namespace App\Services\MoneyBack;

use App\Support\Import\FormulaValue;
use App\Support\Import\SheetReader;
use DateTimeInterface;
use Illuminate\Validation\ValidationException;

/**
 * Reads the two Sellerboard "Money Back" exports (XLSX or CSV) into flat item arrays.
 *
 * Returns ("FBA Returns"): one row per refunded order line, header on row 1, a "Total" row last.
 * Lost & Damaged ("Damaged FBA Inventory"): grouped. A product row (ASIN, "Title / ASIN / SKU",
 * Lost, Damaged, Found, Reimbursed, Missing, Estimated Sum, Status) is followed by its events
 * (date, transaction id, one count in Lost/Damaged/Found/Reimbursed). Sums use a decimal comma.
 */
final class ReportParser
{
    public const RETURNS = 'returns';

    public const LOST_DAMAGED = 'lost_damaged';

    private const RETURNS_HEADERS = [
        'refund date' => 'refundDate',
        'order date' => 'orderDate',
        'order' => 'orderId',
        'product/asin/sku' => 'product',
        'units sold' => 'unitsSold',
        'sum' => 'saleAmount',
        'units to return' => 'unitsToReturn',
        'refunded to buyer' => 'refundedAmount',
        'units received' => 'unitsReceived',
        'days since claim' => 'daysSinceClaim',
        'reimbursed cash' => 'reimbursedCash',
        'reimbursed inventory' => 'reimbursedInventory',
        'estimated amazon debt(sum)' => 'estimatedAmount',
        'status' => 'status',
    ];

    /**
     * @return array{rows:int, items:list<array<string,mixed>>, reportTotal:float}
     */
    public static function parse(string $path, string $format, string $type): array
    {
        $rows = [];
        foreach ((new SheetReader($path, $format))->rows() as $n => $row) {
            foreach ($row as $v) {
                if ($v instanceof FormulaValue) {
                    throw ValidationException::withMessages(['file' => "Row $n contains a formula. Upload the file exactly as Sellerboard exported it."]);
                }
            }
            $rows[$n] = $row;
        }

        return $type === self::RETURNS ? self::returns($rows) : self::lostDamaged($rows);
    }

    private static function returns(array $rows): array
    {
        $headerAt = null;
        $map = [];
        foreach ($rows as $n => $row) {
            $found = [];
            foreach ($row as $i => $cell) {
                $key = self::RETURNS_HEADERS[mb_strtolower(trim((string) (is_scalar($cell) ? $cell : '')))] ?? null;
                if ($key) {
                    $found[$key] = $i;
                }
            }
            if (isset($found['orderId'], $found['product'], $found['refundDate'])) {
                [$headerAt, $map] = [$n, $found];
                break;
            }
            if ($n > 10) {
                break;
            }
        }
        if ($headerAt === null) {
            throw ValidationException::withMessages(['file' => 'This does not look like the Sellerboard Money Back › Returns export (columns "Refund date", "Order", "Product/Asin/SKU" not found). Did you pick the Lost & Damaged file?']);
        }

        $items = [];
        $count = 0;
        $total = 0.0;
        foreach ($rows as $n => $row) {
            if ($n <= $headerAt) {
                continue;
            }
            $get = fn (string $k) => isset($map[$k]) ? ($row[$map[$k]] ?? null) : null;
            $order = trim((string) $get('orderId'));
            $product = trim((string) $get('product'));
            if ($order === '' || $product === '') {
                continue; // blank or "Total" row
            }
            $count++;
            $item = [
                'row' => $n,
                'orderId' => $order,
                'product' => $product,
                'refundDate' => self::date($get('refundDate')),
                'orderDate' => self::date($get('orderDate')),
                'unitsSold' => self::int($get('unitsSold')),
                'saleAmount' => self::money($get('saleAmount')),
                'unitsToReturn' => self::int($get('unitsToReturn')),
                'refundedAmount' => self::money($get('refundedAmount')),
                'unitsReceived' => self::int($get('unitsReceived')),
                'daysSinceClaim' => self::int($get('daysSinceClaim')),
                'reimbursedCash' => self::money($get('reimbursedCash')),
                'reimbursedInventory' => self::money($get('reimbursedInventory')),
                'estimatedAmount' => self::money($get('estimatedAmount')),
                'status' => self::text($get('status')),
            ];
            $total += $item['estimatedAmount'] ?? 0;
            $items[] = $item;
        }

        return ['rows' => $count, 'items' => $items, 'reportTotal' => round($total, 2)];
    }

    private static function lostDamaged(array $rows): array
    {
        $first = $rows[array_key_first($rows) ?? 1] ?? [];
        $head = mb_strtolower(implode('|', array_map(fn ($c) => is_scalar($c) ? (string) $c : '', $first)));
        if (! str_contains($head, 'lost') || ! str_contains($head, 'damaged') || ! str_contains($head, 'missing')) {
            throw ValidationException::withMessages(['file' => 'This does not look like the Sellerboard Money Back › Lost & Damaged export (columns "Lost", "Damaged", "Missing" not found). Did you pick the Returns file?']);
        }

        $items = [];
        $current = null;
        $count = 0;
        $total = 0.0;
        foreach ($rows as $n => $row) {
            if ($n === array_key_first($rows)) {
                continue;
            }
            $a = $row[0] ?? null;
            $b = trim((string) (is_scalar($row[1] ?? null) ? $row[1] : ''));
            $aText = is_scalar($a) ? trim((string) $a) : '';
            $date = self::date($a);
            if ($date === null && preg_match('/^[A-Z0-9]{10}$/', $aText) && $b !== '') {
                if ($current) {
                    $items[] = $current;
                }
                $count++;
                $current = [
                    'row' => $n,
                    'asinHint' => $aText,
                    'product' => $b,
                    'unitsLost' => self::int($row[2] ?? null),
                    'unitsDamaged' => self::int($row[3] ?? null),
                    'unitsFound' => self::int($row[4] ?? null),
                    'unitsReimbursed' => self::int($row[5] ?? null),
                    'unitsMissing' => self::int($row[6] ?? null),
                    'estimatedAmount' => self::money($row[7] ?? null),
                    'status' => self::text($row[8] ?? null),
                    'events' => [],
                ];
                $total += $current['estimatedAmount'] ?? 0;
            } elseif ($date !== null && $current) {
                $count++;
                $kind = null;
                $qty = 0;
                foreach ([2 => 'lost', 3 => 'damaged', 4 => 'found', 5 => 'reimbursed'] as $i => $k) {
                    $v = self::int($row[$i] ?? null);
                    if ($v) {
                        [$kind, $qty] = [$k, $v];
                        break;
                    }
                }
                $current['events'][] = ['date' => $date, 'transactionId' => $b, 'type' => $kind, 'units' => $qty];
            }
        }
        if ($current) {
            $items[] = $current;
        }
        foreach ($items as &$it) {
            $dates = array_column($it['events'], 'date');
            $it['lastEventDate'] = $dates ? max($dates) : null;
        }

        return ['rows' => $count, 'items' => $items, 'reportTotal' => round($total, 2)];
    }

    private static function text(mixed $v): ?string
    {
        $s = is_scalar($v) ? trim((string) $v) : '';

        return $s === '' ? null : mb_substr($s, 0, 80);
    }

    private static function int(mixed $v): ?int
    {
        $m = self::money($v);

        return $m === null ? null : (int) round($m);
    }

    /** 87,78 · 1 234,56 · 1,234.56 · $12.50 · (12.50) */
    public static function money(mixed $v): ?float
    {
        if (is_int($v) || is_float($v)) {
            return round((float) $v, 2);
        }
        $s = is_scalar($v) ? trim((string) $v) : '';
        if ($s === '') {
            return null;
        }
        $neg = str_starts_with($s, '(') && str_ends_with($s, ')') || str_contains($s, '-');
        $s = preg_replace('/[^0-9.,]/', '', $s) ?? '';
        if ($s === '') {
            return null;
        }
        if (str_contains($s, ',') && str_contains($s, '.')) {
            // the last separator is the decimal one
            $s = strrpos($s, ',') > strrpos($s, '.') ? str_replace(['.', ','], ['', '.'], $s) : str_replace(',', '', $s);
        } elseif (str_contains($s, ',')) {
            // Sellerboard EU-style decimal comma (87,78); "1,234" with 3 trailing digits is thousands
            $s = preg_match('/^\d{1,3}(,\d{3})+$/', $s) ? str_replace(',', '', $s) : str_replace(',', '.', $s);
        }
        $f = round((float) $s, 2);

        return $neg ? -$f : $f;
    }

    /** dd.mm.yyyy (Sellerboard), yyyy-mm-dd or an Excel date → Y-m-d */
    public static function date(mixed $v): ?string
    {
        if ($v instanceof DateTimeInterface) {
            return $v->format('Y-m-d');
        }
        $s = is_scalar($v) ? trim((string) $v) : '';
        if (preg_match('/^(\d{1,2})\.(\d{1,2})\.(\d{4})$/', $s, $m) && checkdate((int) $m[2], (int) $m[1], (int) $m[3])) {
            return sprintf('%04d-%02d-%02d', $m[3], $m[2], $m[1]);
        }
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})/', $s, $m) && checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
            return "$m[1]-$m[2]-$m[3]";
        }

        return null;
    }
}
