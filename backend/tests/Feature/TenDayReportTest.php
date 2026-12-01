<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\Client;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Tests\Support\ImportFiles;

/**
 * The 10-day report (Overview › Period report): windows, prediction vs actual, dynamic WoW/YoY,
 * contribution profit, the active parent list and the Sellerboard "group by parent" import.
 */
class TenDayReportTest extends ApiTestCase
{
    use ImportFiles;

    private Client $client;

    private User $lead;

    private array $cat;

    private array $other;

    protected function setUp(): void
    {
        parent::setUp();
        $this->client = $this->makeClient('acme', ['US']);
        $this->lead = $this->makeUser(Role::TeamLead, [$this->client]);
        $this->cat = $this->makeCatalog($this->client, 'B0ACTV', ['US']);
        $this->other = $this->makeCatalog($this->client, 'B0OTHR', ['US']);

        // Previous period 21–30 Nov 2026 (data through 30 Nov), same period last year 1–10 Dec 2025
        foreach (['2026-11-21', '2026-11-30'] as $d) {
            $this->metric($this->cat['a'], 'US', $d, ['promotion_value' => 5.00, 'refund_units' => 1, 'ppc_units' => 4]);
            $this->metric($this->other['a'], 'US', $d);
        }
        $this->metric($this->cat['a'], 'US', '2025-12-05', ['sales' => 50.00, 'units' => 5]);
        $this->metric($this->cat['a'], 'US', '2025-01-01', ['sales' => 1.00]); // history
    }

    private function report(array $extra = []): array
    {
        return $this->as($this->lead)->getJson('/api/overview?'.http_build_query(array_merge([
            'client' => 'acme', 'marketplace' => 'US', 'from' => '2026-11-17', 'to' => '2026-11-30', 'compare' => 'previous',
        ], $extra)))->assertOk()->json('tenDay');
    }

    private function rows(array $report): array
    {
        return collect($report['blocks'][0]['rows'])->keyBy('key')->all();
    }

    public function test_windows_follow_the_ten_day_periods_and_predict_while_actual_is_pending(): void
    {
        $r = $this->report();
        $this->assertSame(['from' => '2026-11-21', 'to' => '2026-11-30'], $r['ranges']['previous']);
        $this->assertSame(['from' => '2026-12-01', 'to' => '2026-12-10'], $r['ranges']['current']);
        $this->assertSame(['from' => '2025-12-01', 'to' => '2025-12-10'], $r['ranges']['lastYear']);

        $block = $r['blocks'][0];
        $this->assertSame('pending', $block['status']);
        $this->assertSame('run_rate', $block['predictionSource']);
        $rows = $this->rows($r);

        // 4 product-days of 100 sales; 10-day period after a 10-day period: prediction = run rate
        $this->assertEqualsWithDelta(400.0, $rows['sales']['previous'], 0.001);
        $this->assertEqualsWithDelta(400.0, $rows['sales']['prediction'], 0.001);
        $this->assertNull($rows['sales']['actual']);
        $this->assertNull($rows['sales']['achievement']);
        $this->assertSame('prediction', $rows['sales']['basis']);
        $this->assertEquals(0, $rows['sales']['previousChange']);
        $this->assertEqualsWithDelta(7.0, $rows['sales']['lastYearChange'], 0.0001); // 400 vs 50

        // Contribution profit and margin replace net profit: sales − refunds − ads − promo − fees − COGS
        $this->assertArrayNotHasKey('netProfit', $rows);
        $this->assertEqualsWithDelta(400 - 8 - 40 - 10 - 144 - 100, $rows['contribution']['previous'], 0.001);
        $this->assertEqualsWithDelta(98 / 400, $rows['margin']['previous'], 0.0001);
        $this->assertEqualsWithDelta(10.0, $rows['promo']['previous'], 0.001);
        $this->assertEqualsWithDelta(14.0, $rows['ppcUnits']['previous'], 0.001); // PPC units, else ad orders (3)
        $this->assertEqualsWithDelta(0.1, $rows['conversion']['previous'], 0.0001); // 40 units / 400 sessions
        $this->assertTrue($rows['cogs']['cost']);
    }

    public function test_complete_period_switches_comparisons_to_actual_and_fills_actual_vs_forecast(): void
    {
        $this->metric($this->cat['a'], 'US', '2026-12-01', ['sales' => 300.00]);
        $this->metric($this->cat['a'], 'US', '2026-12-10', ['sales' => 200.00]);
        $this->metric($this->other['a'], 'US', '2026-12-10');

        // Data through 10 Dec: the default is the upcoming 11–20 Dec; the picker opens 1–10 Dec
        $this->assertSame(['from' => '2026-12-11', 'to' => '2026-12-20'], $this->report(['from' => '2026-11-27', 'to' => '2026-12-10'])['ranges']['current']);
        $r = $this->report(['from' => '2026-11-27', 'to' => '2026-12-10', 'tenDay' => '2026-12-05']);
        $this->assertSame(['from' => '2026-12-01', 'to' => '2026-12-10'], $r['ranges']['current']);
        $this->assertSame(['from' => '2026-12-11', 'to' => '2026-12-20'], $r['options'][0]);
        $this->assertSame('complete', $r['blocks'][0]['status']);
        $rows = $this->rows($r);
        $this->assertEqualsWithDelta(600.0, $rows['sales']['actual'], 0.001);
        $this->assertSame('actual', $rows['sales']['basis']);
        $this->assertEqualsWithDelta(1.5, $rows['sales']['achievement'], 0.0001);    // 600 ÷ 400
        $this->assertEqualsWithDelta(0.5, $rows['sales']['previousChange'], 0.0001); // 600 vs 400
    }

    public function test_partial_period_shows_figures_to_date_but_compares_the_prediction(): void
    {
        $this->metric($this->cat['a'], 'US', '2026-12-03', ['sales' => 300.00]);
        $r = $this->report(['from' => '2026-11-21', 'to' => '2026-12-03']);
        $this->assertSame('partial', $r['blocks'][0]['status']);
        $rows = $this->rows($r);
        $this->assertEqualsWithDelta(300.0, $rows['sales']['actual'], 0.001);
        $this->assertSame('prediction', $rows['sales']['basis']);
        $this->assertNull($rows['sales']['achievement']);
    }

    public function test_target_planner_targets_drive_the_prediction(): void
    {
        $plan = DB::table('target_plans')->insertGetId(['client_id' => $this->client->id, 'marketplace' => 'US', 'year' => 2026, 'month' => 12,
            'currency' => 'USD', 'period_end_days' => '[10,20]', 'created_at' => now(), 'updated_at' => now()]);
        $period = DB::table('target_periods')->insertGetId(['target_plan_id' => $plan, 'period_number' => 1,
            'start_date' => '2026-12-01', 'end_date' => '2026-12-10', 'created_at' => now(), 'updated_at' => now()]);
        foreach (['sales' => 800, 'tacos' => 0.05] as $metric => $value) {
            DB::table('target_values')->insert(['target_plan_id' => $plan, 'target_period_id' => $period, 'metric' => $metric,
                'value' => $value, 'created_at' => now(), 'updated_at' => now()]);
        }

        $r = $this->report();
        $this->assertSame('targets', $r['blocks'][0]['predictionSource']);
        $rows = $this->rows($r);
        $this->assertEqualsWithDelta(800.0, $rows['sales']['prediction'], 0.001);
        $this->assertEqualsWithDelta(80.0, $rows['units']['prediction'], 0.001);   // units scale with sales
        $this->assertEqualsWithDelta(40.0, $rows['adSpend']['prediction'], 0.001); // TACOS target × sales
        $this->assertEqualsWithDelta(1.0, $rows['sales']['previousChange'], 0.0001);
    }

    public function test_active_parent_list_keeps_only_its_products(): void
    {
        // The typed short name is kept as the label; the title is the parent's real product name
        $this->as($this->lead)->putJson('/api/report-parents?client=acme', ['items' => [['asin' => 'b0actvp001', 'title' => 'Active']]])
            ->assertOk()->assertJsonPath('items.0.asin', 'B0ACTVP001')->assertJsonPath('items.0.children', 2)
            ->assertJsonPath('items.0.label', 'Active')->assertJsonPath('items.0.title', 'Parent B0ACTV');

        // A placeholder parent title ("Parent <ASIN>") gives way to a child's title; unknown ASINs keep the label
        DB::table('products')->where('asin', 'B0ACTVP001')->update(['title' => 'Parent B0ACTVP001']);
        $this->as($this->lead)->putJson('/api/report-parents?client=acme', ['items' => [['asin' => 'B0ACTVP001', 'title' => 'Active'], ['asin' => 'B0UNKNOWN1', 'title' => 'New line']]])
            ->assertOk()->assertJsonPath('items.0.title', 'Child A B0ACTV')->assertJsonPath('items.1.title', 'New line');
        $this->as($this->lead)->putJson('/api/report-parents?client=acme', ['items' => [['asin' => 'B0ACTVP001']]])->assertOk();

        $r = $this->report();
        $this->assertSame(1, $r['activeParents']);
        $this->assertEqualsWithDelta(200.0, $this->rows($r)['sales']['previous'], 0.001); // only B0ACTV children

        $analyst = $this->makeUser(Role::Analyst, [$this->client]);
        $this->as($analyst)->putJson('/api/report-parents?client=acme', ['items' => []])->assertForbidden();
        $this->as($analyst)->getJson('/api/report-parents?client=acme')->assertOk()->assertJsonCount(1, 'items');
    }

    public function test_client_viewers_get_no_cost_or_profit_rows(): void
    {
        $viewer = $this->makeUser(Role::ClientViewer, [$this->client]);
        $keys = collect($this->as($viewer)->getJson('/api/overview?client=acme&marketplace=US&from=2026-11-17&to=2026-11-30')
            ->assertOk()->json('tenDay.blocks.0.rows'))->pluck('key')->all();
        $this->assertContains('sales', $keys);
        $this->assertContains('adSpend', $keys);
        foreach (['contribution', 'margin', 'cogs', 'amazonFees', 'promo'] as $k) {
            $this->assertNotContains($k, $keys);
        }
    }

    /** The Dashboard "Products, group by parent" layout, with Sellerboard's negative costs */
    private function sellerboardFile(string $name): UploadedFile
    {
        $h = ['Product', 'ASIN', 'SKU', 'Units', 'Refunds', 'Sales', 'Promo', 'Ads', 'Sponsored products (PPC)', 'Sponsored Display',
            'Sponsored brands (HSA)', 'Sponsored Brands Video', 'Full-Funnel ads', "Google\nads", "Facebook\nads", '% Refunds', 'Sellable Quota',
            'Refund cost', 'Amazon fees', 'Cost of Goods', 'Shipping', 'Gross profit', 'Net profit', 'Estimated payout', 'Expenses',
            'Margin', 'ROI', 'BSR', 'TACOS', 'Sessions', 'Unit Session Percentage', 'Average Sales Price'];
        $row = fn (string $product, string $asin, string $sku, array $v) => [$product, $asin, $sku, $v[0], $v[1], $v[2], $v[3], $v[4], $v[4], '', '', '',
            '', '', '', '', '-', $v[5], $v[6], $v[7], '', '', $v[8], '', '', '', '', 1000, '', $v[9], '', ''];

        return $this->xlsxFile([
            $h,
            // Active parent: totals on the parent row, children below with a COG / Price line
            $row('Active parent', 'B0ACTVP001', '', [30, 2, 1500.0, -20.0, -150.0, -40.0, -300.0, -450.0, 540.0, 600]),
            $row("Child A\nCOG: 15 / Price: 50", 'B0ACTVA001', 'SKU-A', [20, 1, 1000.0, -20.0, -100.0, -20.0, -200.0, -300.0, 360.0, 400]),
            $row("Child B\nCOG: 15 / Price: 50", 'B0ACTVB001', 'SKU-B', [10, 1, 500.0, 0, -50.0, -20.0, -100.0, -150.0, 180.0, 200]),
            // Other parent and a product without variations (its own parent, two SKUs)
            $row('Other parent', 'B0OTHRP001', '', [5, 0, 100.0, 0, -10.0, 0, -20.0, -30.0, 40.0, 50]),
            $row("Other child\nCOG: 6 / Price: 20", 'B0OTHRA001', 'SKU-OA', [5, 0, 100.0, 0, -10.0, 0, -20.0, -30.0, 40.0, 50]),
            $row('Standalone', 'B0STANDALN', 'SKU-S1', [2, 0, 40.0, 0, -5.0, 0, -8.0, -10.0, 17.0, 20]),
            $row('Standalone', 'B0STANDALN', 'SKU-S2', [1, 0, 20.0, 0, 0, 0, -4.0, -5.0, 11.0, 10]),
        ], $name, 'TDSheet');
    }

    public function test_sellerboard_parent_import_feeds_the_report_for_its_exact_window(): void
    {
        $name = 'Acme_Dashboard_Products_Group_by_Parent_21_11_2026-30_11_2026_(2026_12_01_09_00_00_000)_sellerboard.com.xlsx';
        $check = $this->as($this->lead)->post('/api/data-feeder/sellerboard-parents?client=acme', [
            'file' => $this->sellerboardFile($name), 'marketplace' => 'US', 'dryRun' => '1',
        ], ['Accept' => 'application/json'])->assertOk();
        $check->assertJsonPath('periodStart', '2026-11-21')->assertJsonPath('periodEnd', '2026-11-30')
            ->assertJsonPath('parents', 3)->assertJsonPath('salesTotal', 1660);
        $this->assertSame(0, DB::table('sellerboard_parent_metrics')->count()); // dry run stores nothing
        $standalone = collect($check->json('items'))->firstWhere('asin', 'B0STANDALN');
        $this->assertTrue($standalone['standalone']);
        $this->assertSame(3, $standalone['units']);

        $this->as($this->lead)->post('/api/data-feeder/sellerboard-parents?client=acme', [
            'file' => $this->sellerboardFile($name), 'marketplace' => 'US',
        ], ['Accept' => 'application/json'])->assertCreated();
        $this->assertDatabaseHas('sellerboard_parent_metrics', ['parent_asin' => 'B0ACTVP001', 'cogs' => 450, 'ad_spend' => 150, 'sessions' => 600]);

        $this->as($this->lead)->putJson('/api/report-parents?client=acme', ['items' => [['asin' => 'B0ACTVP001'], ['asin' => 'B0STANDALN']]])->assertOk();
        $r = $this->report();
        $this->assertSame('sellerboard', $r['blocks'][0]['sources']['previous']);
        $rows = $this->rows($r);
        $this->assertEqualsWithDelta(1560.0, $rows['sales']['previous'], 0.001);   // active parent + standalone
        $this->assertEqualsWithDelta(33.0, $rows['units']['previous'], 0.001);
        $this->assertEqualsWithDelta(155.0, $rows['adSpend']['previous'], 0.001);
        $this->assertEqualsWithDelta(1560 - 40 - 155 - 20 - 312 - 465, $rows['contribution']['previous'], 0.001);
        $this->assertEqualsWithDelta(60.0, $rows['ppcSales']['previous'], 0.001);  // PPC sales from the daily data (active products)

        // Re-importing the same period replaces it; another client cannot see the imports
        $this->as($this->lead)->post('/api/data-feeder/sellerboard-parents?client=acme', [
            'file' => $this->sellerboardFile($name), 'marketplace' => 'US',
        ], ['Accept' => 'application/json'])->assertCreated();
        $this->assertSame(3, DB::table('sellerboard_parent_metrics')->count());
        $this->as($this->lead)->getJson('/api/data-feeder/sellerboard-parents?client=acme')->assertOk()->assertJsonCount(2, 'items');
    }

    public function test_import_without_a_period_in_the_name_asks_for_one(): void
    {
        $this->as($this->lead)->post('/api/data-feeder/sellerboard-parents?client=acme', [
            'file' => $this->sellerboardFile('export.xlsx'), 'marketplace' => 'US', 'dryRun' => '1',
        ], ['Accept' => 'application/json'])->assertStatus(422)->assertJsonValidationErrors('periodStart');

        $this->as($this->lead)->post('/api/data-feeder/sellerboard-parents?client=acme', [
            'file' => $this->sellerboardFile('export.xlsx'), 'marketplace' => 'US', 'dryRun' => '1',
            'periodStart' => '2026-11-21', 'periodEnd' => '2026-11-30',
        ], ['Accept' => 'application/json'])->assertOk()->assertJsonPath('parents', 3);
    }
}
