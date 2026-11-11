<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\Client;
use App\Models\Product;
use App\Models\User;
use App\Support\Reporting\DateRange;
use App\Support\Reporting\MetricsRepository;
use App\Support\Reporting\Scope;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Support\ImportFiles;

/** Scale Insights "Product Sales Trend": one row per ASIN and day, every column imported. */
class ScaleInsightsProductImportTest extends ApiTestCase
{
    use ImportFiles;

    /** The 41 columns of a real Product Sales Trend CSV export, in its order */
    private const HEADER = 'Start Date,End Date,Parent,ASIN,SKU,Short Name,Sales,Refund Units,Refund/Unit,Refund Cost,Promotion Value,VAT,Orders,Units,Organic Orders,Organic Units,Sessions,Conversions,Unit Session %,Promotions,Referral Fees,Fulfillment Fees,Cost of Goods,Payout,Profits,Recoverable VAT on Fees,TACOS,ROI,Margin,ACOS,PPC Sales %,PPC Impressions,PPC Clicks,PPC CTR,PPC Orders,PPC Units,PPC Cost,PPC Sales,PPC Conversion,Cost Per Click,Avg Sales Price';

    private Client $client;

    private User $lead;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->client = $this->makeClient('acme', ['US', 'UK']);
        $this->lead = $this->makeUser(Role::TeamLead, [$this->client]);
        // Already in the catalog and listed in the US
        $existing = Product::create(['client_id' => $this->client->id, 'asin' => 'B0EXIST001', 'title' => 'Catalog title', 'sku' => 'CAT-1', 'category' => 'other']);
        DB::table('product_marketplaces')->insert(['product_id' => $existing->id, 'marketplace' => 'US', 'price' => '19.99', 'active' => true, 'created_at' => now(), 'updated_at' => now()]);
    }

    /** Synthetic numbers in the export's own formats ("5.56 %", "75.1700", blank cells) */
    private function rows(string $sales = '219.95'): array
    {
        return [
            "01-Jan-26,01-Jan-26,B0PARENT01,B0CHILD001,SKU-1,TriAnchors | 15%,$sales,0,0.00 %,0,32.99,,1,1,1,1,18,5.56 %,5.56 %,1,28.04,11.14,75.1700,135.91,60.7400,,5.40 %,80.80 %,27.62 %,,0.00 %,1075,6,0.56 %,0,0,11.87,0.00,0.00 %,1.98,219.95",
            '02-Jan-26,02-Jan-26,B0PARENT01,B0CHILD001,SKU-1,TriAnchors | 15%,0,1,,191.97,0,,0,0,0,0,11,0.00 %,0.00 %,0,0,0,0.0000,-198.13,-198.1300,,,0.00 %,0.00 %,,,1119,4,0.36 %,0,0,6.16,0.00,0.00 %,1.54,',
            // A product without variations lists itself as "Parent"
            '01-Jan-26,01-Jan-26,B0EXIST001,B0EXIST001,SKU-NEW,Different short name,100.00,0,,0,0,,4,5,3,4,40,10.00 %,12.50 %,0,15.00,20.00,30.0000,35.00,5.0000,,10.00 %,16.67 %,5.00 %,25.00 %,40.00 %,500,10,2.00 %,1,2,10.00,40.00,10.00 %,1.00,20.00',
            // Ad spend no product owns: the export puts it on an "NA" line
            '01-Jan-26,01-Jan-26,NA,NA,-,Sponsored Brands Product Collection/Brand Video,0,0,,0,0,,0,0,0,0,,,,0,0,0,,0,-18.47,,,,0.00 %,,,6084,26,0.43 %,3,3,18.47,90.19,11.54 %,0.71,',
        ];
    }

    private function upload(array $rows, string $type = 'product_daily_metrics', string $name = 'ProductSalesTrend.csv')
    {
        return $this->as($this->lead)->post('/api/data-feeder/imports?client=acme', [
            'importType' => $type, 'source' => 'scale_insights', 'market' => 'US',
            'file' => $this->csvFile("\u{FEFF}".self::HEADER."\n".implode("\n", $rows)."\n", $name),
        ]);
    }

    private function previewAndConfirm(string $id)
    {
        $hash = $this->as($this->lead)->postJson("/api/data-feeder/imports/$id/preview?client=acme", [])->assertOk()->json('previewHash');

        return $this->as($this->lead)->postJson("/api/data-feeder/imports/$id/confirm?client=acme", ['previewHash' => $hash])->assertOk();
    }

    public function test_every_column_of_the_product_export_is_mapped(): void
    {
        $res = $this->upload($this->rows())->assertCreated();

        $statuses = collect($res->json('columns'))->groupBy('status')->map->pluck('header');
        $this->assertCount(41, $statuses['mapped'], 'every column of the export is imported');
        $this->assertFalse($statuses->has('ignored'), 'ignored: '.json_encode($statuses['ignored'] ?? []));
        $this->assertFalse($statuses->has('unmapped'), 'unmapped: '.json_encode($statuses['unmapped'] ?? []));
        $fields = collect($res->json('fields'))->keyBy('key');
        foreach (['parent_asin' => 2, 'asin' => 3, 'sku' => 4, 'title' => 5, 'ppc_ctr' => 33, 'ppc_conversion' => 38] as $field => $column) {
            $this->assertSame($column, $fields[$field]['column'], $field);
        }
    }

    public function test_product_rows_are_stored_per_asin_and_day_with_every_value(): void
    {
        $id = $this->upload($this->rows())->json('id');
        $preview = $this->as($this->lead)->postJson("/api/data-feeder/imports/$id/preview?client=acme", [])->assertOk()
            ->assertJsonPath('counts.total', 4)->assertJsonPath('counts.valid', 4)->assertJsonPath('counts.rejected', 0);
        $warnings = collect($this->as($this->lead)->getJson("/api/data-feeder/imports/$id/rows?client=acme&status=valid")->json('items'))->keyBy('rowNumber');
        $this->assertStringContainsString('New product B0CHILD001: added to the catalog', $warnings[2]['warnings'][0]);
        $this->assertDatabaseCount('daily_product_metrics', 0); // nothing reportable before confirming

        $this->as($this->lead)->postJson("/api/data-feeder/imports/$id/confirm?client=acme", ['previewHash' => $preview->json('previewHash')])
            ->assertOk()->assertJsonPath('status', 'committed')->assertJsonPath('counts.imported', 4);

        // Three product facts (two days of the new child, one of the existing product; none dropped as
        // "same day") and the unattributed ad line, which belongs to no product
        $this->assertDatabaseCount('daily_product_metrics', 3);
        $this->assertDatabaseHas('daily_unattributed_ad_metrics', [
            'client_id' => $this->client->id, 'marketplace' => 'US', 'date' => '2026-01-01', 'name' => 'Sponsored Brands Product Collection/Brand Video',
            'ad_spend' => '18.47', 'ad_sales' => '90.19', 'ad_orders' => 3, 'ppc_units' => 3, 'impressions' => 6084, 'clicks' => 26,
            'payout' => '0.00', 'profits' => '-18.47', 'import_batch_id' => $id,
        ]);
        $this->assertDatabaseMissing('products', ['asin' => 'NA']);
        $child = Product::query()->where('client_id', $this->client->id)->where('asin', 'B0CHILD001')->firstOrFail();
        $this->assertDatabaseHas('daily_product_metrics', [
            'product_id' => $child->id, 'client_id' => $this->client->id, 'marketplace' => 'US', 'currency' => 'USD', 'date' => '2026-01-01',
            'import_batch_id' => $id, 'import_row_number' => 2, 'source' => 'scale_insights',
            'sales' => '219.95', 'units' => 1, 'orders' => 1, 'organic_orders' => 1, 'organic_units' => 1, 'sessions' => 18,
            'refund_units' => 0, 'refunds' => '0.00', 'promotion_value' => '32.99', 'promotions' => 1, 'vat' => null, 'recoverable_vat_on_fees' => null,
            'referral_fees' => '28.04', 'fba_fees' => '11.14', 'cogs' => '75.17', 'payout' => '135.91', 'profits' => '60.74',
            'ad_spend' => '11.87', 'ad_sales' => '0.00', 'ad_orders' => 0, 'ppc_units' => 0, 'impressions' => 1075, 'clicks' => 6,
        ]);
        $this->assertDatabaseHas('daily_product_metrics', ['product_id' => $child->id, 'date' => '2026-01-02', 'refund_units' => 1, 'refunds' => '191.97', 'payout' => '-198.13']);
        $ratios = json_decode(DB::table('daily_product_metrics')->where('product_id', $child->id)->where('date', '2026-01-01')->value('exported_ratios'), true);
        $this->assertSame(['avg_sales_price' => '219.95', 'conversions' => '0.0556', 'cost_per_click' => '1.98', 'margin' => '0.2762', 'ppc_conversion' => '0',
            'ppc_ctr' => '0.0056', 'ppc_sales_pct' => '0', 'refund_per_unit' => '0', 'roi' => '0.808', 'tacos' => '0.054', 'unit_session_pct' => '0.0556'], $ratios);

        // New products join the catalog with the export's name, SKU and parent; existing ones are left as they are
        $this->assertSame('TriAnchors | 15%', $child->title);
        $this->assertSame('SKU-1', $child->sku);
        $this->assertSame('B0PARENT01', $child->parent_asin);
        $this->assertDatabaseHas('products', ['client_id' => $this->client->id, 'asin' => 'B0PARENT01', 'is_parent' => true]);
        $this->assertDatabaseHas('product_marketplaces', ['product_id' => $child->id, 'marketplace' => 'US', 'price' => null]);
        $this->assertDatabaseHas('products', ['asin' => 'B0EXIST001', 'title' => 'Catalog title', 'sku' => 'CAT-1', 'parent_asin' => null]);

        // The per-product reports read the imported rows
        $items = $this->as($this->lead)->getJson('/api/sales/asins'.$this->q('acme', ['marketplace' => 'US', 'from' => '2026-01-01', 'to' => '2026-01-02']))
            ->assertOk()->json('items');
        // Parent rows with their children nested
        $asins = collect($items)->flatMap(fn ($r) => [$r, ...($r['children'] ?? [])])->keyBy('asin');
        $this->assertEqualsWithDelta(219.95, $asins['B0CHILD001']['sales'] ?? null, 0.001);
        $this->assertEqualsWithDelta(100.0, $asins['B0EXIST001']['sales'] ?? null, 0.001);
        $this->assertArrayNotHasKey('NA', $asins->all());

        // Marketplace totals built from product rows include the unattributed ad spend; per-product views do not
        $metrics = app(MetricsRepository::class);
        $range = new DateRange('2026-01-01', '2026-01-02');
        $all = new Scope($this->client->id, ['US'], null, false);
        $totals = $metrics->totals($all, $range);
        $this->assertEqualsWithDelta(11.87 + 6.16 + 10.00 + 18.47, $totals['adSpend'], 0.001);
        $this->assertEqualsWithDelta(0 + 0 + 40.00 + 90.19, $totals['adSales'], 0.001);
        $this->assertEqualsWithDelta(319.95, $totals['sales'], 0.001);
        $this->assertEqualsWithDelta(11.87 + 10.00 + 18.47, $metrics->byDay($all, $range)['2026-01-01']['adSpend'], 0.001);
        $this->assertEqualsWithDelta(11.87 + 6.16, $metrics->totals(new Scope($this->client->id, ['US'], [$child->id], false), $range)['adSpend'], 0.001);
    }

    public function test_reimporting_skips_identical_rows_and_replaces_changed_ones(): void
    {
        $this->previewAndConfirm($this->upload($this->rows())->json('id'));

        $second = $this->upload($this->rows('250.00'), name: 'ProductSalesTrend-2.csv')->json('id');
        $this->as($this->lead)->postJson("/api/data-feeder/imports/$second/preview?client=acme", [])->assertOk()
            ->assertJsonPath('counts.identical', 3)->assertJsonPath('counts.valid', 1)->assertJsonPath('counts.conflict', 0);
        $this->previewAndConfirm($second)->assertJsonPath('counts.imported', 1);

        $this->assertDatabaseCount('daily_product_metrics', 3);
        $this->assertDatabaseCount('daily_unattributed_ad_metrics', 1);
        $this->assertDatabaseHas('daily_product_metrics', ['date' => '2026-01-01', 'sales' => '250.00', 'import_batch_id' => $second]);
    }

    public function test_a_product_export_cannot_be_imported_as_marketplace_totals(): void
    {
        $id = $this->upload($this->rows(), 'marketplace_daily_metrics')->assertCreated()->json('id');

        $this->as($this->lead)->postJson("/api/data-feeder/imports/$id/preview?client=acme", [])
            ->assertUnprocessable()->assertJsonValidationErrors(['importType']);
        $this->assertDatabaseCount('marketplace_daily_metrics', 0);
    }

    public function test_the_marketplace_must_be_one_the_client_sells_in_and_parents_have_no_sales(): void
    {
        $res = $this->as($this->lead)->post('/api/data-feeder/imports?client=acme', [
            'importType' => 'product_daily_metrics', 'source' => 'scale_insights', 'market' => 'CA',
            'file' => $this->csvFile(self::HEADER."\n".$this->rows()[0]."\n"),
        ])->assertCreated();
        $this->as($this->lead)->postJson('/api/data-feeder/imports/'.$res->json('id').'/preview?client=acme', [])
            ->assertUnprocessable()->assertJsonValidationErrors(['market']);

        Product::create(['client_id' => $this->client->id, 'asin' => 'B0PARENT01', 'is_parent' => true, 'title' => 'Parent', 'category' => 'other']);
        $row = str_replace('B0CHILD001', 'B0PARENT01', $this->rows()[0]);
        $id = $this->upload([$row], name: 'parent.csv')->json('id');
        $this->as($this->lead)->postJson("/api/data-feeder/imports/$id/preview?client=acme", [])->assertOk()
            ->assertJsonPath('counts.valid', 0)->assertJsonPath('counts.rejected', 1);
    }
}
