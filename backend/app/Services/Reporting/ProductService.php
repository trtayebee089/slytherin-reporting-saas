<?php

namespace App\Services\Reporting;

use App\Models\Client;
use App\Models\Product;
use App\Models\ProductNote;
use App\Models\User;
use App\Support\Reporting\Calc;
use App\Support\Reporting\Facts;
use App\Support\Reporting\MetricsRepository;
use App\Support\Reporting\Period;
use App\Support\Reporting\ReportQuery;
use Illuminate\Support\Facades\DB;

class ProductService
{
    public function __construct(
        private readonly MetricsRepository $metrics,
        private readonly InventoryService $inventory,
    ) {}

    /** GET /products/options → ProductOption[] (parents followed by their children, then standalone) */
    public function options(ReportQuery $q): array
    {
        $inScope = $q->catalog->products->filter(fn (Product $p) => $q->catalog->listedIn($p, $q->mps))->keyBy('asin');
        $out = [];
        foreach ($q->catalog->parents as $parent) {
            $children = array_filter($parent['children'], fn ($c) => isset($inScope[$c->asin]));
            if (! $children) {
                continue;
            }
            $out[] = ['asin' => $parent['product']->asin, 'parentAsin' => null, 'title' => $parent['product']->title, 'sku' => null, 'isParent' => true];
            foreach ($children as $c) {
                $out[] = ['asin' => $c->asin, 'parentAsin' => $parent['product']->asin, 'title' => $c->title, 'sku' => $c->sku, 'isParent' => false];
            }
        }
        foreach ($inScope->whereNull('parent_asin') as $p) {
            $out[] = ['asin' => $p->asin, 'parentAsin' => null, 'title' => $p->title, 'sku' => $p->sku, 'isParent' => false];
        }

        return $out;
    }

    /** GET /products → ProductsResponse */
    public function products(ReportQuery $q): array
    {
        $cur = $this->metrics->byAsin($q->scope, $q->current);
        $prev = $this->metrics->byAsin($q->scope, $q->comparison);
        $search = mb_strtolower((string) $q->param('search'));
        $ids = $q->productIds;
        $bsr = $this->bsrMap($q);

        $cards = [];
        foreach ($q->catalog->products as $p) {
            if (($ids !== null && ! in_array($p->id, $ids, true)) || ! $q->catalog->listedIn($p, $q->mps)) {
                continue;
            }
            if ($search !== '' && ! str_contains(mb_strtolower($p->title), $search) && ! str_contains(mb_strtolower($p->asin), $search)) {
                continue;
            }
            $cards[] = $this->card($q, $p, $cur[$p->asin] ?? Facts::empty(), $prev[$p->asin] ?? null, $bsr);
        }
        $sort = $q->sort && $q->sort['key'] === 'margin' ? ['key' => 'marginPct', 'dir' => $q->sort['dir']] : $q->sort;

        return Calc::paginate(Calc::sortRows($cards, $sort, 'sales'), $q->page, $q->pageSize)
            + ['period' => $q->periodContext()];
    }

    /** Marketplace shown for single-value fields (price, BSR) when "All" is selected */
    private function displayMarketplace(ReportQuery $q, Product $p): string
    {
        if ($q->marketplace !== 'ALL') {
            return $q->marketplace;
        }
        $listed = $q->catalog->marketplacesOf($p);

        return in_array('US', $listed, true) ? 'US' : ($listed[0] ?? 'US');
    }

    private function bsrMap(ReportQuery $q): array
    {
        $map = [];
        $rows = DB::table('product_marketplaces')->whereIn('product_id', $q->catalog->products->pluck('id'))->get(['product_id', 'marketplace', 'bsr']);
        foreach ($rows as $r) {
            $map[$r->product_id][$r->marketplace] = $r->bsr !== null ? (int) $r->bsr : null;
        }

        return $map;
    }

    private function card(ReportQuery $q, Product $p, array $f, ?array $prev, array $bsr): array
    {
        $mp = $this->displayMarketplace($q, $p);
        $stock = $this->inventory->worstStock($q, $p->id);

        return [
            'asin' => $p->asin,
            'parentAsin' => $p->parent_asin,
            'title' => $p->title,
            'sku' => $p->sku,
            'imageUrl' => $p->image_url,
            'category' => $p->category,
            'price' => $q->catalog->price($p, $mp),
            'rating' => (float) ($p->rating ?? 0),
            'reviewCount' => (int) $p->review_count,
            'bsr' => $f['units'] > 0 ? ($bsr[$p->id][$mp] ?? null) : null,
            'bsrCategory' => (string) $p->bsr_category,
            'sales' => round($f['sales'], 2),
            'salesChange' => $q->comparison ? Calc::change($f['sales'], $prev['sales'] ?? 0.0) : null,
            'units' => (int) $f['units'],
            'marginPct' => round(Facts::margin($f), 4),
            'stockHealth' => $stock['health'],
            'daysOfCover' => $stock['cover'],
            'launchDate' => $p->launch_date?->toDateString(),
        ];
    }

    /** GET /products/:asin → ProductDetailResponse, or null when the ASIN is not in this client's catalog */
    public function detail(ReportQuery $q, string $asin): ?array
    {
        $p = $q->catalog->find($asin);
        if (! $p) {
            return null;
        }
        $scope = $q->scope->withProducts([$p->id]);
        $daily = $this->metrics->byDay($scope, $q->current);
        $prevDaily = $q->comparison ? $this->metrics->byDay($scope, $q->comparison) : [];
        $cur = Facts::sum($daily);
        $prev = $q->comparison ? Facts::sum($prevDaily) : null;
        $parent = $q->catalog->parent($p->parent_asin);

        $anchorMonth = substr($q->anchor, 0, 7).'-01';
        $reviews = DB::table('product_review_stats')
            ->where('product_id', $p->id)
            ->where('month', '<=', $anchorMonth)
            ->orderByDesc('month')
            ->limit(12)
            ->get()
            ->reverse()
            ->map(fn ($r) => [
                'month' => substr((string) $r->month, 0, 7),
                'rating' => (float) $r->rating,
                'reviews' => (int) $r->reviews,
                'newReviews' => (int) $r->new_reviews,
            ])->values()->all();

        $issues = DB::table('listing_issues')
            ->where('product_id', $p->id)
            ->whereNull('resolved_at')
            ->orderByDesc('detected_on')
            ->get()
            ->map(fn ($i) => [
                'id' => (string) $i->id,
                'severity' => $i->severity,
                'title' => $i->title,
                'detail' => $i->detail,
                'detectedAt' => substr((string) $i->detected_on, 0, 10),
            ])->all();

        $notes = ProductNote::query()
            ->where('client_id', $q->client->id)
            ->where('product_id', $p->id)
            ->latest()
            ->limit(100)
            ->get()
            ->map(fn (ProductNote $n) => self::note($n))
            ->all();

        $dailyRows = [];
        foreach (Period::eachDay($q->current) as $date) {
            $f = $daily[$date] ?? Facts::empty();
            $dailyRows[] = [
                'date' => $date,
                'sales' => round($f['sales'], 2),
                'units' => (int) $f['units'],
                'sessions' => (int) $f['sessions'],
                'adSpend' => round($f['adSpend'], 2),
                'adSales' => round($f['adSales'], 2),
                'tacos' => round(Facts::tacos($f), 4),
            ];
        }

        return [
            'period' => $q->periodContext(),
            'product' => $this->card($q, $p, $cur, $prev, $this->bsrMap($q)) + [
                'brand' => (string) $p->brand,
                'bulletCount' => (int) $p->bullet_count,
                'imageCount' => (int) $p->image_count,
                'hasAplus' => (bool) $p->has_aplus,
                'variations' => array_map(
                    fn (Product $c) => ['asin' => $c->asin, 'title' => $c->shortTitle()],
                    $parent['children'] ?? [],
                ),
            ],
            'kpis' => [
                'sales' => Calc::kpi('sales', $cur, $prev, $daily, $q->current),
                'units' => Calc::kpi('units', $cur, $prev, $daily, $q->current, 0),
                'sessions' => Calc::kpi('sessions', $cur, $prev, $daily, $q->current, 0),
                'conversionRate' => Calc::kpi('conversion', $cur, $prev, $daily, $q->current, 4),
                'adSpend' => Calc::kpi('adSpend', $cur, $prev, $daily, $q->current),
                'tacos' => Calc::kpi('tacos', $cur, $prev, $daily, $q->current, 4),
            ],
            'daily' => $dailyRows,
            'inventory' => $this->inventory->rowsFor($q, [$p->id]),
            'reviewsTrend' => $reviews,
            'listingIssues' => $issues,
            'notes' => $notes,
        ];
    }

    public function addNote(Client $client, Product $product, User $user, string $body): array
    {
        $note = ProductNote::create([
            'client_id' => $client->id,
            'product_id' => $product->id,
            'user_id' => $user->id,
            'author_name' => $user->name ?: $user->email,
            'body' => $body,
        ]);

        return self::note($note);
    }

    public static function note(ProductNote $n): array
    {
        return [
            'id' => (string) $n->id,
            'author' => $n->author_name,
            'body' => $n->body,
            'createdAt' => $n->created_at->toIso8601ZuluString(),
        ];
    }
}
