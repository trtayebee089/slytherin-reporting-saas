<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\User;

/** Response structure, exact totals, currency roll-ups, filters and pagination. */
class AnalyticsTest extends ApiTestCase
{
    private User $user;

    private array $cat;

    protected function setUp(): void
    {
        parent::setUp();
        $client = $this->makeClient('acme', ['US', 'UK']);
        $this->user = $this->makeUser(Role::Admin);
        $this->cat = $this->makeCatalog($client, 'B0TEST', ['US', 'UK']);
        // Current period: 2026-10-08 → 2026-10-21; previous: 2026-09-24 → 2026-10-07
        $this->metric($this->cat['a'], 'US', '2026-10-08', ['sales' => 100.10, 'units' => 10]);
        $this->metric($this->cat['a'], 'US', '2026-10-21', ['sales' => 200.20, 'units' => 20]);
        $this->metric($this->cat['b'], 'US', '2026-10-15', ['sales' => 0.30, 'units' => 1]);
        $this->metric($this->cat['s'], 'UK', '2026-10-15', ['sales' => 100.00, 'units' => 5]);
        $this->metric($this->cat['a'], 'US', '2026-09-30', ['sales' => 150.00, 'units' => 15]);
        // Outside every range used below
        $this->metric($this->cat['a'], 'US', '2025-01-01', ['sales' => 5000.00]);
    }

    public function test_overview_structure_and_exact_local_totals(): void
    {
        $res = $this->as($this->user)->getJson('/api/overview'.$this->q('acme', ['marketplace' => 'US']))->assertOk();

        $res->assertJsonStructure([
            'period' => ['current' => ['from', 'to'], 'comparison' => ['from', 'to'], 'compare', 'currency', 'marketplace'],
            'kpis' => ['sales' => ['value', 'previous', 'change', 'spark'], 'units', 'orders', 'tacos', 'adSalesShare', 'contributionMargin'],
            'tacosTarget',
            'daily' => [['date', 'previousDate', 'lastYearDate', 'current', 'previous', 'lastYear']],
            'goals', 'attention', 'checklist', 'marketplaces',
        ]);
        // 100.10 + 200.20 + 0.30 must be exactly 300.60, not 300.59999…
        $res->assertJsonPath('kpis.sales.value', 300.6)
            ->assertJsonPath('kpis.sales.previous', 150)
            ->assertJsonPath('kpis.sales.change', 1.004)
            ->assertJsonPath('period.currency', 'USD')
            ->assertJsonPath('period.comparison', ['from' => '2026-09-24', 'to' => '2026-10-07']);
        $this->assertCount(14, $res->json('daily'));
        $this->assertCount(14, $res->json('kpis.sales.spark'));
        $this->assertCount(4, $res->json('checklist'));
    }

    public function test_all_marketplaces_roll_up_to_usd(): void
    {
        $res = $this->as($this->user)->getJson('/api/sales'.$this->q('acme'))->assertOk();
        // US 300.60 + UK 100.00 GBP × 1.27
        $res->assertJsonPath('kpis.sales.value', 427.6)->assertJsonPath('period.currency', 'USD');

        $uk = $this->as($this->user)->getJson('/api/sales'.$this->q('acme', ['marketplace' => 'UK']))->assertOk();
        $uk->assertJsonPath('kpis.sales.value', 100)->assertJsonPath('period.currency', 'GBP');
    }

    public function test_profit_waterfall_is_exact(): void
    {
        $res = $this->as($this->user)->getJson('/api/profit'.$this->q('acme', ['marketplace' => 'US']))->assertOk();
        $steps = collect($res->json('waterfall'))->keyBy('key');
        // 3 rows: fees per row 15 + 20 + 1 + 10 (ads) + 2 + 25 = 73 → 300.60 − 219 = 81.60
        $this->assertEquals(300.6, $steps['revenue']['value']);
        $this->assertEquals(45, $steps['referral_fees']['value']);
        $this->assertEquals(75, $steps['cogs']['value']);
        $this->assertEquals(81.6, $steps['contribution_margin']['value']);
        $this->assertEquals(round(81.6 / 300.6, 4), $res->json('marginPct.value'));
        $this->assertCount(2, $res->json('rows'));
    }

    public function test_sales_trend_buckets_by_week_starting_thursday(): void
    {
        $res = $this->as($this->user)->getJson('/api/sales'.$this->q('acme', ['marketplace' => 'US', 'granularity' => 'week']))->assertOk();
        $this->assertSame(['2026-10-08', '2026-10-15'], array_column($res->json('trend'), 'date'));
        $this->assertSame('week', $res->json('granularity'));
    }

    public function test_sales_asins_nests_children_and_paginates_top_level_rows(): void
    {
        $res = $this->as($this->user)->getJson('/api/sales/asins'.$this->q('acme', ['marketplace' => 'US', 'pageSize' => 1, 'page' => 1, 'sort' => 'sales:desc']))->assertOk();
        $res->assertJsonPath('total', 2)->assertJsonPath('pageSize', 1)->assertJsonCount(1, 'items')
            ->assertJsonPath('items.0.isParent', true)
            ->assertJsonPath('items.0.asin', 'B0TESTP001')
            ->assertJsonPath('items.0.sales', 300.6)
            ->assertJsonCount(2, 'items.0.children');

        $page2 = $this->as($this->user)->getJson('/api/sales/asins'.$this->q('acme', ['marketplace' => 'US', 'pageSize' => 1, 'page' => 2]))->assertOk();
        $page2->assertJsonPath('items.0.asin', 'B0TESTS001');
    }

    public function test_parent_asin_filter_expands_to_children(): void
    {
        $res = $this->as($this->user)->getJson('/api/sales'.$this->q('acme', ['marketplace' => 'US', 'asin' => 'b0testp001']))->assertOk();
        $res->assertJsonPath('kpis.sales.value', 300.6);
        $one = $this->as($this->user)->getJson('/api/sales'.$this->q('acme', ['marketplace' => 'US', 'asin' => 'B0TESTB001']))->assertOk();
        $one->assertJsonPath('kpis.sales.value', 0.3);
    }

    public function test_products_search_sort_and_detail(): void
    {
        $this->as($this->user)->getJson('/api/products'.$this->q('acme', ['search' => 'standalone']))
            ->assertOk()->assertJsonPath('total', 1)->assertJsonPath('items.0.asin', 'B0TESTS001');
        $this->as($this->user)->getJson('/api/products'.$this->q('acme', ['sort' => 'rating:asc']))
            ->assertOk()->assertJsonPath('items.0.asin', 'B0TESTB001');

        $detail = $this->as($this->user)->getJson('/api/products/B0TESTA001'.$this->q('acme', ['marketplace' => 'US']))->assertOk();
        $detail->assertJsonStructure(['period', 'product' => ['asin', 'brand', 'variations', 'stockHealth'], 'kpis', 'daily', 'inventory', 'reviewsTrend', 'listingIssues', 'notes'])
            ->assertJsonPath('product.variations.1.asin', 'B0TESTB001')
            ->assertJsonPath('kpis.sales.value', 300.3);
        $this->as($this->user)->getJson('/api/products/B0NOPE0000'.$this->q('acme'))->assertNotFound()->assertJsonPath('message', 'Product not found');
    }

    public function test_compare_none_has_no_comparison(): void
    {
        $res = $this->as($this->user)->getJson('/api/overview'.$this->q('acme', ['compare' => 'none']))->assertOk();
        $res->assertJsonPath('period.comparison', null)->assertJsonPath('kpis.sales.previous', null)->assertJsonPath('kpis.sales.change', null);
    }

    public function test_missing_dates_default_to_the_latest_complete_biweek(): void
    {
        // UK data ends 2026-10-15, so the anchor (complete across marketplaces) is a Thursday:
        // the latest complete Thu→Wed bi-week ends on 2026-10-14
        $this->as($this->user)->getJson('/api/overview?client=acme')->assertOk()
            ->assertJsonPath('period.current', ['from' => '2026-10-01', 'to' => '2026-10-14']);

        // Once UK catches up to 2026-10-21 (a Wednesday) → Thu 2026-10-08 … Wed 2026-10-21
        $this->metric($this->cat['s'], 'UK', self::END);
        $this->as($this->user)->getJson('/api/overview?client=acme')->assertOk()
            ->assertJsonPath('period.current', ['from' => '2026-10-08', 'to' => '2026-10-21']);
    }

    public function test_every_analytics_endpoint_answers_for_an_empty_client(): void
    {
        $this->makeClient('empty', ['US']);
        foreach (['overview', 'sales', 'sales/asins', 'advertising', 'advertising/campaigns', 'advertising/ad-groups', 'advertising/targets',
            'advertising/search-terms', 'products', 'products/options', 'inventory', 'forecast', 'profit', 'launches', 'alerts', 'reviews/weekly',
            'reviews/monthly', 'workspace', 'settings'] as $path) {
            $this->as($this->user)->getJson("/api/$path".$this->q('empty'))->assertOk();
        }
        $this->as($this->user)->postJson('/api/ask'.$this->q('empty'), ['question' => 'top products?'])->assertOk()->assertJsonStructure(['id', 'question', 'answer', 'currency', 'visualization', 'query', 'suggestions']);
    }
}
