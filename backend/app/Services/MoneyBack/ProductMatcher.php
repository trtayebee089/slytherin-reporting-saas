<?php

namespace App\Services\MoneyBack;

use Illuminate\Support\Facades\DB;

/**
 * Maps a Sellerboard product cell to a catalog product without guessing.
 *
 * Sellerboard writes the product as "Title / ASIN / SKU" (Lost & Damaged) or "Title/ASIN/SKU"
 * (Returns). Titles can contain "/" themselves (3/8" x 6'), so the cell is split from the right.
 *
 * Order of evidence, strongest first:
 *  1. ASIN from the cell, found in the catalog                 → "asin"
 *  2. SKU from the cell, found in the catalog                  → "sku"
 *  3. No ASIN in the cell: the title matches exactly ONE product → "title"
 *     (exact, prefix of a longer catalog title — Sellerboard truncates — or ≥ 90 % word overlap)
 *
 * An ASIN that is in the cell but not in the catalog is never re-mapped by title: variants share
 * titles, so a title match would attach the claim to the wrong child ASIN. Such rows keep the
 * exported ASIN and are reported as "Not in catalog". Ambiguous titles are left unmatched too.
 */
final class ProductMatcher
{
    /** @var array<string, array{id:int, asin:string, sku:?string, title:string}> */
    private array $byAsin = [];

    /** @var array<string, array{id:int, asin:string, sku:?string, title:string}> */
    private array $bySku = [];

    /** @var list<array{id:int, asin:string, sku:?string, title:string, norm:string, words:array<string,true>}> */
    private array $products = [];

    public function __construct(int $clientId)
    {
        $rows = DB::table('products')->where('client_id', $clientId)->where('is_parent', false)
            ->get(['id', 'asin', 'sku', 'title']);
        foreach ($rows as $r) {
            $p = ['id' => (int) $r->id, 'asin' => strtoupper($r->asin), 'sku' => $r->sku, 'title' => (string) $r->title];
            $this->byAsin[$p['asin']] = $p;
            if ($r->sku) {
                $this->bySku[mb_strtolower(trim($r->sku))] = $p;
            }
            $norm = self::normalize($p['title']);
            $this->products[] = $p + ['norm' => $norm, 'words' => self::words($norm)];
        }
    }

    /** @return array{title:string, asin:?string, sku:?string} */
    public static function splitCell(string $cell): array
    {
        $cell = trim(preg_replace('/\s+/u', ' ', $cell) ?? $cell);
        if (preg_match('~^(.*?)\s*/\s*([A-Z0-9]{10})\s*/\s*([^/]*)$~u', $cell, $m)) {
            return ['title' => trim($m[1]), 'asin' => strtoupper($m[2]), 'sku' => trim($m[3]) !== '' ? trim($m[3]) : null];
        }

        return ['title' => $cell, 'asin' => null, 'sku' => null];
    }

    /**
     * @return array{productId:?int, asin:?string, sku:?string, method:string, title:string}
     */
    public function match(string $cell, ?string $asinHint = null): array
    {
        $parts = self::splitCell($cell);
        $asin = $parts['asin'] ?? ($asinHint && preg_match('/^[A-Z0-9]{10}$/', $asinHint) ? $asinHint : null);
        $sku = $parts['sku'];
        $title = $parts['title'];

        if ($asin && isset($this->byAsin[$asin])) {
            return ['productId' => $this->byAsin[$asin]['id'], 'asin' => $asin, 'sku' => $sku, 'method' => 'asin', 'title' => $title];
        }
        if ($sku && isset($this->bySku[mb_strtolower($sku)])) {
            $p = $this->bySku[mb_strtolower($sku)];
            // A SKU pointing at another ASIN than the file states is a conflict, not a match
            if (! $asin || $asin === $p['asin']) {
                return ['productId' => $p['id'], 'asin' => $p['asin'], 'sku' => $sku, 'method' => 'sku', 'title' => $title];
            }
        }
        if ($asin) {
            return ['productId' => null, 'asin' => $asin, 'sku' => $sku, 'method' => 'none', 'title' => $title];
        }

        $p = $this->byTitle($title);
        if ($p) {
            return ['productId' => $p['id'], 'asin' => $p['asin'], 'sku' => $sku ?? $p['sku'], 'method' => 'title', 'title' => $title];
        }

        return ['productId' => null, 'asin' => null, 'sku' => $sku, 'method' => 'none', 'title' => $title];
    }

    /** Unique title match or null (none or ambiguous) */
    private function byTitle(string $title): ?array
    {
        $norm = self::normalize($title);
        if (mb_strlen($norm) < 12) {
            return null;
        }
        $exact = array_values(array_filter($this->products, fn ($p) => $p['norm'] === $norm));
        if ($exact) {
            return count($exact) === 1 ? $exact[0] : null;
        }
        $prefix = array_values(array_filter($this->products, fn ($p) => str_starts_with($p['norm'], $norm) || str_starts_with($norm, $p['norm'])));
        if ($prefix) {
            return count($prefix) === 1 ? $prefix[0] : null;
        }
        $words = self::words($norm);
        $best = null;
        $bestScore = 0.0;
        $second = 0.0;
        foreach ($this->products as $p) {
            $inter = count(array_intersect_key($words, $p['words']));
            $union = count($words + $p['words']);
            $score = $union ? $inter / $union : 0;
            if ($score > $bestScore) {
                [$second, $bestScore, $best] = [$bestScore, $score, $p];
            } elseif ($score > $second) {
                $second = $score;
            }
        }

        return $best && $bestScore >= 0.9 && $bestScore - $second >= 0.05 ? $best : null;
    }

    public static function normalize(string $s): string
    {
        $s = mb_strtolower($s);
        $s = preg_replace('/[^\p{L}\p{N}]+/u', ' ', $s) ?? $s;

        return trim(preg_replace('/\s+/', ' ', $s) ?? $s);
    }

    /** @return array<string,true> */
    private static function words(string $norm): array
    {
        return array_fill_keys(array_filter(explode(' ', $norm), fn ($w) => $w !== ''), true);
    }
}
