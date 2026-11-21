<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\Client;
use App\Models\User;
use Illuminate\Support\Facades\Storage;
use Tests\Support\ImportFiles;

/** Shopify (US) reporting: Shopify daily report + Meta/Sellerboard costs → report grid and Ask. */
class ShopifyReportingTest extends ApiTestCase
{
    use ImportFiles;

    /** Header row exactly as Shopify exports it (the agency's "Bi-Weekly Report" export) */
    private const HEADER = '"Day","Total sales","Sessions","Sessions that completed checkout","Conversion rate","Gross sales","Discounts","Orders","Average order value","Sessions with cart additions","Returning customers","Gross profit","Gross margin"';

    private Client $client;

    private User $lead;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->client = $this->makeClient('acme', ['US']);
        $this->lead = $this->makeUser(Role::TeamLead, [$this->client]);
    }

    private function import(string $type, string $source, string $csv, array $extra = []): array
    {
        $up = $this->as($this->lead)->post('/api/data-feeder/imports?client=acme', array_merge(['importType' => $type, 'source' => $source, 'file' => $this->csvFile($csv, uniqid().'.csv')], $extra))->assertCreated();
        $id = $up->json('id');
        $preview = $this->as($this->lead)->postJson("/api/data-feeder/imports/$id/preview?client=acme", [])->assertOk();
        $this->as($this->lead)->postJson("/api/data-feeder/imports/$id/confirm?client=acme", ['previewHash' => $preview->json('previewHash')])->assertOk()->assertJsonPath('status', 'committed');

        return $up->json();
    }

    /** Shopify days: [date, total sales, sessions, checkouts, orders, cart sessions, returning] */
    private function shopify(array $days): void
    {
        $lines = [self::HEADER];
        foreach ($days as [$d, $sales, $sessions, $checkouts, $orders, $cart, $returning]) {
            $lines[] = "\"$d\",$sales,$sessions,$checkouts,0.01,$sales,0,$orders,1,$cart,$returning,,";
        }
        $this->import('shopify_daily_metrics', 'shopify', implode("\n", $lines));
    }

    public function test_the_shopify_export_maps_itself_and_ignores_derived_columns(): void
    {
        $up = $this->as($this->lead)->post('/api/data-feeder/imports?client=acme', ['importType' => 'shopify_daily_metrics', 'source' => 'shopify',
            'file' => $this->csvFile(self::HEADER."\n\"2024-01-01\",266.31,65,2,0.03076923076923077,266.31,0,3,88.77,8,0,135.12,0.705\n\"2024-01-02\",62.24,78,1,0.0128,62.24,0,2,31.12,4,1,,")])->assertCreated();
        $fields = collect($up->json('fields'))->keyBy('key');
        $this->assertSame(0, $fields['date']['column']);
        $this->assertSame(1, $fields['total_sales']['column']);
        $this->assertSame(9, $fields['cart_sessions']['column']);
        $columns = collect($up->json('columns'))->keyBy('header');
        $this->assertSame('ignored', $columns['Conversion rate']['status']);
        $this->assertSame('ignored', $columns['Gross margin']['status']);

        $preview = $this->as($this->lead)->postJson("/api/data-feeder/imports/{$up->json('id')}/preview?client=acme", [])->assertOk();
        $preview->assertJsonPath('counts.valid', 2)->assertJsonPath('counts.rejected', 0);
    }

    public function test_report_grid_builds_the_shopify_block_with_contribution_profit(): void
    {
        // Current bi-week 2026-10-08 → 10-21 (two days with data), previous 2026-09-24 → 10-07
        $this->shopify([
            ['2026-10-08', 1000.00, 500, 10, 10, 40, 3],
            ['2026-10-21', 500.00, 300, 5, 5, 20, 1],
            ['2026-09-30', 600.00, 400, 6, 6, 30, 2],
            ['2025-01-01', 1.00, 1, 0, 1, 0, 0], // history, so the comparison is available
        ]);
        // Meta Ads and Sellerboard each cover the whole bi-week with their own columns
        $this->import('shopify_period_costs', 'meta_ads', "Reporting starts,Reporting ends,Amount spent (USD),Purchases,Purchases conversion value,Clicks (all),Impressions\n2026-10-08,2026-10-21,300,12,900,600,40000");
        $this->import('shopify_period_costs', 'sellerboard', "Period Start,Period End,Shopify Sales,Shipping,Payment fees,COGS,Taxes,Google Ads,MCF\n2026-10-08,2026-10-21,1500,100,45,300,50,100,25");

        $res = $this->as($this->lead)->getJson('/api/overview'.$this->q('acme'))->assertOk();
        $block = collect($res->json('scorecard.blocks'))->firstWhere('channel', 'shopify');
        $this->assertSame('Shopify (US)', $block['label']);
        $rows = collect($block['rows'])->keyBy('key');
        $this->assertEquals(1500, $rows['totalSales']['current']);
        // Shopify Sales (financials) is not a row of the grid, but still drives contribution
        $this->assertArrayNotHasKey('shopifySales', $rows->all());
        $this->assertEquals(600, $rows['totalSales']['previous']);
        $this->assertEquals(1.5, $rows['totalSales']['previousChange']);
        $this->assertEquals(0.0188, $rows['conversionRate']['current']); // 15 / 800
        $this->assertEquals(100, $rows['aov']['current']);
        $this->assertEquals(0.075, $rows['cartRate']['current']);        // 60 / 800
        $this->assertEquals(400, $rows['totalAdSpend']['current']);      // Meta 300 + Google 100
        $this->assertEquals(3.75, $rows['troas']['current']);
        $this->assertEquals(0.015, $rows['ctr']['current']);
        $this->assertEquals(0.5, $rows['cpc']['current']);
        // 1500 − 100 − 45 − 300 − 50 − 300 − 100 − 25
        $this->assertEquals(580, $rows['contribution']['current']);
        $this->assertEquals(0.3867, $rows['margin']['current']);
        // The previous bi-week has no costs: no contribution rather than an inflated one
        $this->assertNull($rows['contribution']['previous']);
        $this->assertSame('down', $rows['totalAdSpend']['better']);
    }

    public function test_costs_need_to_cover_every_day_of_the_window(): void
    {
        $this->shopify([['2026-10-08', 1000.00, 500, 10, 10, 40, 3]]);
        // Only the first week of the bi-week
        $this->import('shopify_period_costs', 'sellerboard', "Period Start,Period End,Shipping,Payment fees,COGS,Taxes,Google Ads,MCF\n2026-10-08,2026-10-14,100,45,300,50,100,25");
        $this->import('shopify_period_costs', 'meta_ads', "Day,Amount spent (USD)\n2026-10-08,10");

        $rows = collect(collect($this->as($this->lead)->getJson('/api/overview'.$this->q('acme'))->json('scorecard.blocks'))->firstWhere('channel', 'shopify')['rows'])->keyBy('key');
        $this->assertNull($rows['shippingCosts']['current'] ?? null);
        $this->assertNull($rows['metaAdSpend']['current']);
        $this->assertNull($rows['contribution']['current']);

        // The same week as a custom range is fully covered
        $week = collect(collect($this->as($this->lead)->getJson('/api/overview'.$this->q('acme', ['from' => '2026-10-08', 'to' => '2026-10-14']))->json('scorecard.blocks'))->firstWhere('channel', 'shopify')['rows'])->keyBy('key');
        $this->assertEquals(100, $week['googleAdSpend']['current']);
        $this->assertNull($week['metaAdSpend']['current']); // Meta covered one day of seven
    }

    public function test_reimporting_a_day_replaces_it_and_profit_is_hidden_from_client_viewers(): void
    {
        $this->shopify([['2026-10-08', 1000.00, 500, 10, 10, 40, 3]]);
        $this->shopify([['2026-10-08', 1200.00, 500, 10, 10, 40, 3]]);
        $this->assertDatabaseCount('shopify_daily_metrics', 1);

        $viewer = $this->makeUser(Role::ClientViewer, [$this->client]);
        $block = collect($this->as($viewer)->getJson('/api/overview'.$this->q('acme'))->assertOk()->json('scorecard.blocks'))->firstWhere('channel', 'shopify');
        $rows = collect($block['rows'])->keyBy('key');
        $this->assertEquals(1200, $rows['totalSales']['current']);
        $this->assertArrayNotHasKey('contribution', $rows->all());

        // Shopify is US-only and not per product
        $this->assertNull(collect($this->as($this->lead)->getJson('/api/overview'.$this->q('acme', ['asin' => 'B0NOTHING1']))->json('scorecard.blocks'))->firstWhere('channel', 'shopify'));
    }

    public function test_manual_period_financials_reproduce_the_sheet(): void
    {
        $this->shopify([['2026-10-01', 500.00, 300, 3, 3, 10, 1]]);
        // The bi-weekly sheet's SHOPIFY PROFIT tab, current period 30 Sep – 13 Oct 2026
        $saved = $this->as($this->lead)->putJson('/api/data-feeder/shopify-financials?client=acme', [
            'periodStart' => '2026-09-30', 'periodEnd' => '2026-10-13',
            'shopifySales' => 11871.12, 'shippingCosts' => 0, 'paymentFees' => 438.24, 'costOfGoods' => 3243.36, 'taxes' => 239.93,
            'metaAdSpend' => 3962.60, 'googleAdSpend' => 1584.95, 'mcfFees' => 2914.95,
        ])->assertOk();
        $saved->assertJsonPath('source', 'manual')->assertJsonPath('contributionProfit', -512.91);

        $rows = collect(collect($this->as($this->lead)->getJson('/api/overview'.$this->q('acme', ['from' => '2026-09-30', 'to' => '2026-10-13']))->assertOk()
            ->json('scorecard.blocks'))->firstWhere('channel', 'shopify')['rows'])->keyBy('key');
        $this->assertEquals(-512.91, $rows['contribution']['current']);
        $this->assertEquals(-0.0432, $rows['margin']['current']);
        $this->assertEquals(5547.55, $rows['totalAdSpend']['current']);
        $this->assertEquals(2.14, $rows['troas']['current']);
        $this->assertArrayNotHasKey('shopifySales', $rows->all());

        // Saving the period again replaces it (one manual row), and the change is audited
        $this->as($this->lead)->putJson('/api/data-feeder/shopify-financials?client=acme', ['periodStart' => '2026-09-30', 'periodEnd' => '2026-10-13', 'shopifySales' => 11900])->assertOk()
            ->assertJsonPath('contributionProfit', null);
        $this->assertDatabaseCount('shopify_period_costs', 1);
        $this->assertDatabaseHas('audit_events', ['event' => 'shopify_financials.updated']);
        $this->as($this->lead)->getJson('/api/data-feeder/shopify-financials?client=acme')->assertOk()->assertJsonPath('items.0.shopifySales', 11900);

        // Analysts can read but not enter financials; other clients cannot see them
        $analyst = $this->makeUser(Role::Analyst, [$this->client]);
        $this->as($analyst)->putJson('/api/data-feeder/shopify-financials?client=acme', ['periodStart' => '2026-09-30', 'periodEnd' => '2026-10-13', 'taxes' => 1])->assertForbidden();
        $other = $this->makeClient('other', ['US']);
        $outsider = $this->makeUser(Role::TeamLead, [$other]);
        $this->as($outsider)->getJson('/api/data-feeder/shopify-financials?client=acme')->assertForbidden();
        $id = $this->as($this->lead)->getJson('/api/data-feeder/shopify-financials?client=acme')->json('items.0.id');
        $this->as($outsider)->deleteJson("/api/data-feeder/shopify-financials/$id?client=other")->assertNotFound();
        $this->as($this->lead)->deleteJson("/api/data-feeder/shopify-financials/$id?client=acme")->assertOk();
        $this->assertDatabaseCount('shopify_period_costs', 0);
    }

    public function test_the_sheet_profit_tab_imports_with_its_own_labels(): void
    {
        $this->import('shopify_period_costs', 'sellerboard', 'Period Start,Period End,Shopify Sales,Shipping costs,Payment fees,Cost of Good,Tax,Advertising cost (Facebook),Advertising cost (Google),Amazon fees -> FBA fee (MCF),CONTRIBUTION PROFIT
2026-09-30,2026-10-13,11871.12,0,438.24,3243.36,239.93,3962.60,1584.95,2914.95,-512.91');
        $this->as($this->lead)->getJson('/api/data-feeder/shopify-financials?client=acme')->assertOk()
            ->assertJsonPath('items.0.source', 'sellerboard')->assertJsonPath('items.0.contributionProfit', -512.91);
    }

    public function test_ask_answers_shopify_questions(): void
    {
        $this->shopify([['2026-10-08', 1000.00, 500, 10, 10, 40, 3]]);
        $res = $this->as($this->lead)->postJson('/api/ask'.$this->q('acme'), ['question' => 'How did the Shopify store do?'])->assertOk();
        $this->assertStringContainsString('$1,000.00', $res->json('answer'));
        $this->assertStringContainsString('needs Meta Ads and Sellerboard costs', $res->json('answer'));
        $this->assertSame('Total Sales (daily report)', $res->json('visualization.rows.0.metric'));
        $this->assertSame('$1,000.00', $res->json('visualization.rows.0.value'));
        $this->assertDatabaseHas('ask_queries', ['intent' => 'shopify']);
    }

    public function test_the_meta_ads_manager_export_imports_as_is(): void
    {
        $this->shopify([['2026-10-14', 1000.00, 500, 10, 10, 40, 3]]);
        // Ads Manager › Export table data: a "Month" range column, CPC/CTR instead of clicks/impressions
        $header = 'Month,"Ad set name","Amount spent (USD)","CPC (all)","CTR (all)","Adds to cart","Content views",Purchases,"Purchase ROAS (return on ad spend)","Purchases conversion value","Reporting starts","Reporting ends"';
        $up = $this->import('shopify_period_costs', 'meta_ads', $header.'
"2026-10-14 - 2026-10-27",,1473.34,0.63863893,1.80369652,219,3158,67,3.21193343,4732.27,2026-10-14,2026-10-27
');
        $fields = collect($up['fields'])->keyBy('key');
        foreach (['period_start', 'period_end', 'meta_ad_spend', 'meta_ad_orders', 'meta_ad_sales', 'meta_adds_to_cart', 'meta_content_views', 'meta_cpc', 'meta_ctr'] as $f) {
            $this->assertNotNull($fields[$f]['column'], "$f is mapped");
        }
        $this->assertDatabaseHas('shopify_period_costs', [
            'source' => 'meta_ads', 'period_start' => '2026-10-14', 'period_end' => '2026-10-27',
            'meta_ad_orders' => 67, 'meta_adds_to_cart' => 219, 'meta_content_views' => 3158,
            'meta_clicks' => 2307,          // 1473.34 ÷ 0.63863893
            'meta_impressions' => 127904,   // 2307 ÷ 1.80369652%
        ]);

        $rows = collect(collect($this->as($this->lead)->getJson('/api/overview'.$this->q('acme', ['from' => '2026-10-14', 'to' => '2026-10-27']))->assertOk()
            ->json('scorecard.blocks'))->firstWhere('channel', 'shopify')['rows'])->keyBy('key');
        $this->assertEquals(1473.34, $rows['metaAdSpend']['current']);
        $this->assertEquals(4732.27, $rows['metaAdSales']['current']);
        $this->assertEquals(3.21, $rows['metaRoas']['current']);
        // Still stored (above) but no longer rows of the report (12 Nov 2026)
        $this->assertFalse($rows->has('metaAddsToCart'));
        $this->assertFalse($rows->has('metaContentViews'));
        $this->assertEquals(0.0180, $rows['ctr']['current']);
        $this->assertEquals(0.64, $rows['cpc']['current']);
    }

    public function test_meta_rows_per_ad_set_are_added_up_per_period(): void
    {
        $this->shopify([['2026-10-14', 1000.00, 500, 10, 10, 40, 3]]);
        $this->import('shopify_period_costs', 'meta_ads', 'Ad set name,Amount spent (USD),Purchases,Purchases conversion value,Adds to cart,Reporting starts,Reporting ends
'
            .'Prospecting,100.50,3,300,10,2026-10-14,2026-10-27
Retargeting,50.25,2,150,5,2026-10-14,2026-10-27');
        $this->assertDatabaseCount('shopify_period_costs', 1);
        $this->assertDatabaseHas('shopify_period_costs', ['meta_ad_spend' => 150.75, 'meta_ad_orders' => 5, 'meta_ad_sales' => 450, 'meta_adds_to_cart' => 15]);
    }

    public function test_overview_charts_per_channel_and_period_trends(): void
    {
        $this->shopify([['2026-10-08', 1000.00, 500, 10, 10, 40, 3], ['2025-10-08', 400.00, 300, 5, 5, 20, 1]]);
        $res = $this->as($this->lead)->getJson('/api/overview'.$this->q('acme'))->assertOk();
        $channels = collect($res->json('channels'))->keyBy('key');
        $this->assertTrue($channels->has('amazon'));
        $shopify = collect($channels['shopify']['daily'])->keyBy('date');
        $this->assertEquals(1000, $shopify['2026-10-08']['current']);
        $this->assertEquals(400, $shopify['2026-10-08']['lastYear']);
        $this->assertSame('2025-10-08', $shopify['2026-10-08']['lastYearDate']);
        $this->assertCount(5, $res->json('periodTrends'));
        $this->assertSame($res->json('period.current'), $res->json('periodTrends.4.current'));
    }
}
