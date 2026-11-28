<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\Client;
use App\Models\Product;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Support\ImportFiles;

/**
 * Sellerboard "Products" report as the team keeps it ("NOV Product Performance - USA"): many date
 * ranges stacked in one CSV, each block opened by a header row carrying its range, a parent's
 * total row (no SKU) above its SKU rows, several SKU rows per ASIN, no order numbers.
 */
class SellerboardProductsImportTest extends ApiTestCase
{
    use ImportFiles;

    /** The export's own header (Cyrillic "с" in "Refund сost" included) */
    private const HEADER = 'Start Date,End Date,Product,ASIN,SKU,Units,Refunds,Sales,Promo,Ads,Sponsored products (PPC),Sponsored Display,Sponsored brands (HSA),Sponsored Brands Video,Full-Funnel ads,Google ads,Facebook ads,% Refunds,Sellable Quota,Refund сost,Amazon fees,Cost of Goods,Shipping,Gross profit,Net profit,Estimated payout,Expenses,Margin,ROI,BSR,Real ACOS,Sessions,Unit Session Percentage,Average Sales Price';

    /** One product line: [start, end, title, asin, sku, units, refunds, sales, promo, ads, refund cost, fees, cogs, net profit, sessions] */
    private static function line(array $v): string
    {
        [$from, $to, $title, $asin, $sku, $units, $refunds, $sales, $promo, $ads, $refundCost, $fees, $cogs, $profit, $sessions] = $v;
        $cells = [$from, $to, "\"$title\"", $asin, $sku, $units, $refunds, "\"$sales\"", $promo, "\"$ads\"", '', '', '', '', '', '', '', '', '-', $refundCost, "\"$fees\"", "\"$cogs\"", '', "\"$profit\"", "\"$profit\"", '', '', '', '', '"29,058"', '', "\"$sessions\"", '', ''];

        return implode(',', $cells);
    }

    /** A block's own header row, carrying its range */
    private static function blockHeader(string $from, string $to): string
    {
        return $from.','.$to.',Product,ASIN,SKU,Units,Refunds,Sales,Promo,Ads,Sponsored products (PPC),Sponsored Display,Sponsored brands (HSA),Sponsored Brands Video,,"Google'."\n".' ads","Facebook'."\n".' ads",% Refunds,Sellable Quota,Refund сost,Amazon fees,Cost of Goods,Shipping,Gross profit,Net profit,Estimated payout,Expenses,Margin,ROI,BSR,Real ACOS,Sessions,Unit Session Percentage,Average Sales Price';
    }

    private static function file(): string
    {
        $blank = str_repeat(',', 33);

        return implode("\n", [
            self::HEADER,
            // Block 1: 01–10 Nov (a target period). Parent total first (no SKU), then its children
            self::line(['01-Nov-26', '10-Nov-26', 'TriAnchor Kit', 'B0CZS495VT', '', '150', '3', '27,177.22', '-594.81', '-3,511.62', '-340.97', '-5,320.53', '-11,940.77', '5,468.52', '3,700']),
            self::line(['01-Nov-26', '10-Nov-26', "7lb TriAnchor\n COG: 80,34 / Price: 197,76", 'B0CLP7PZN4', 'WRX_TA7', '146', '3', '27,077.22', '-594.81', '-3,411.62', '-340.97', '-5,320.53', '-11,940.77', '5,468.52', '3,641']),
            // Another SKU of the same ASIN: summed with the line above
            self::line(['01-Nov-26', '10-Nov-26', '7lb TriAnchor', 'B0CLP7PZN4', 'WRX_TA7_FBM', '4', '', '100', '', '-100', '', '', '', '0', '59']),
            // An extra SKU line without dates belongs to the block above
            self::line(['', '', '7lb TriAnchor', 'B0CLP7PZN4', 'WRX_TA7_OLD', '', '', '', '', '', '', '', '', '0', '']),
            $blank,
            // Block 2: 11–20 Nov, with a COGS credit (positive) larger than the period's sales
            self::blockHeader('11-Nov-26', '20-Nov-26'),
            self::line(['11-Nov-26', '20-Nov-26', '7lb TriAnchor', 'B0CLP7PZN4', 'WRX_TA7', '2', '', '349.51', '', '-10', '', '-3,929.54', '3,629', '25.01', '20']),
            $blank,
            // Block 3: the whole month, overlapping blocks 1 and 2: only 21–30 Nov is taken from it
            self::blockHeader('Nov 2026*', '30-Nov-26'),
            self::line(['Nov 2026*', '30-Nov-26', '7lb TriAnchor', 'B0CLP7PZN4', 'WRX_TA7', '300', '', '60,000', '', '-6,000', '', '', '', '9,000', '9,000']),
            // A spacer row that only repeats the dates
            '22-Nov-26,30-Nov-26'.str_repeat(',', 32),
        ])."\n";
    }

    private Client $client;

    private User $lead;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->client = $this->makeClient('acme', ['US']);
        $this->lead = $this->makeUser(Role::TeamLead, [$this->client]);
    }

    private function import(string $csv, string $name = 'products.csv'): array
    {
        $up = $this->as($this->lead)->post('/api/data-feeder/imports?client=acme', [
            'importType' => 'product_period_report', 'source' => 'sellerboard_products', 'market' => 'US',
            'file' => $this->csvFile($csv, $name),
        ])->assertCreated();
        $preview = $this->as($this->lead)->postJson("/api/data-feeder/imports/{$up->json('id')}/preview?client=acme", [])->assertOk();

        return [$up, $preview];
    }

    private function confirm($up, $preview): void
    {
        $this->as($this->lead)->postJson("/api/data-feeder/imports/{$up->json('id')}/confirm?client=acme", ['previewHash' => $preview->json('previewHash')])
            ->assertOk()->assertJsonPath('status', 'committed');
    }

    private function sum(string $asin, string $from, string $to, string $col): float
    {
        return (float) DB::table('daily_product_metrics as m')->join('products as p', 'p.id', '=', 'm.product_id')
            ->where('p.asin', $asin)->whereBetween('m.date', [$from, $to])->sum("m.$col");
    }

    public function test_the_stacked_report_is_imported_per_asin_and_day(): void
    {
        [$up, $preview] = $this->import(self::file());
        // No order number, and every column is recognised or deliberately ignored
        $this->assertFalse(collect($up->json('fields'))->contains(fn ($f) => $f['required'] && $f['column'] === null));
        $this->assertFalse(collect($up->json('columns'))->contains('status', 'unmapped'));

        // 10 + 10 + 10 (21–30 Nov from the month block) days of one ASIN; the parent total is not imported
        $preview->assertJsonPath('counts.valid', 30)->assertJsonPath('counts.rejected', 0);
        $this->assertStringContainsString('1 parent total rows skipped', (string) $preview->json('errorSummary'));
        $this->confirm($up, $preview);

        $this->assertSame(0, Product::where('asin', 'B0CZS495VT')->whereHas('client', fn ($q) => $q->whereKey($this->client->id))->where('is_parent', false)->count());
        $this->assertSame(0, (int) DB::table('daily_product_metrics as m')->join('products as p', 'p.id', '=', 'm.product_id')->where('p.asin', 'B0CZS495VT')->count());

        // 01–10 Nov: its SKU rows summed, spread over the 10 days, adding up to the file
        $this->assertEqualsWithDelta(27177.22, $this->sum('B0CLP7PZN4', '2026-11-01', '2026-11-10', 'sales'), 0.001);
        $this->assertEqualsWithDelta(150, $this->sum('B0CLP7PZN4', '2026-11-01', '2026-11-10', 'units'), 0.001);
        $this->assertEqualsWithDelta(3511.62, $this->sum('B0CLP7PZN4', '2026-11-01', '2026-11-10', 'ad_spend'), 0.001);
        $this->assertEqualsWithDelta(11940.77, $this->sum('B0CLP7PZN4', '2026-11-01', '2026-11-10', 'cogs'), 0.001);
        $this->assertEqualsWithDelta(3700, $this->sum('B0CLP7PZN4', '2026-11-01', '2026-11-10', 'sessions'), 0.001);
        $day1 = DB::table('daily_product_metrics as m')->join('products as p', 'p.id', '=', 'm.product_id')
            ->where('p.asin', 'B0CLP7PZN4')->where('m.date', '2026-11-01')->select('m.*')->sole();
        $this->assertEquals(2717.73, $day1->sales);
        $this->assertSame(15, (int) $day1->units);
        $this->assertSame('sellerboard_products', $day1->source);

        // 11–20 Nov: a positive Cost of Goods is a credit, stored as a negative cost
        $this->assertEqualsWithDelta(-3629, $this->sum('B0CLP7PZN4', '2026-11-11', '2026-11-20', 'cogs'), 0.001);
        $this->assertEqualsWithDelta(3929.54, $this->sum('B0CLP7PZN4', '2026-11-11', '2026-11-20', 'fba_fees'), 0.001);

        // The month block only fills the days no target-period block covers: 10 of its 30 days
        $this->assertEqualsWithDelta(20000, $this->sum('B0CLP7PZN4', '2026-11-21', '2026-11-30', 'sales'), 0.001);

        // New product: name cleaned of Sellerboard's COG/price suffix, parent from the total row above it
        $p = Product::where('asin', 'B0CLP7PZN4')->sole();
        $this->assertSame('7lb TriAnchor', $p->title);
        $this->assertSame('B0CZS495VT', $p->parent_asin);
    }

    public function test_uploading_the_report_again_overrides_the_stored_days(): void
    {
        $row = fn (string $sales) => self::HEADER."\n".self::line(['01-Nov-26', '10-Nov-26', 'Anchor', 'B0CLP7PZN4', 'WRX_TA7', '10', '', $sales, '', '', '', '', '', '0', ''])."\n";
        [$up, $preview] = $this->import($row('1,000'));
        $this->confirm($up, $preview);

        // The same file again: accepted, nothing changes
        [, $same] = $this->import($row('1,000'), 'same.csv');
        $same->assertJsonPath('counts.valid', 0)->assertJsonPath('counts.identical', 10);

        // A corrected export of the same days replaces them
        [$up, $preview] = $this->import($row('2,000'), 'corrected.csv');
        $preview->assertJsonPath('counts.valid', 10);
        $this->confirm($up, $preview);
        $this->assertEqualsWithDelta(2000, $this->sum('B0CLP7PZN4', '2026-11-01', '2026-11-10', 'sales'), 0.001);
        $this->assertSame(10, (int) DB::table('daily_product_metrics')->count());
    }

    public function test_uploading_again_removes_rows_the_new_file_no_longer_has(): void
    {
        $x = self::line(['01-Nov-26', '10-Nov-26', 'Anchor', 'B0CLP7PZN4', 'WRX_TA7', '10', '', '1,000', '', '', '', '', '', '0', '']);
        $y = self::line(['01-Nov-26', '10-Nov-26', 'Rope', 'B0DNJZR5T7', 'WRX_ROPE', '5', '', '500', '', '', '', '', '', '0', '']);
        [$up, $preview] = $this->import(self::HEADER."\n".$x."\n".$y."\n");
        $this->confirm($up, $preview);

        // The corrected file no longer has the rope: its 10 days are removed, the anchor is unchanged
        [$up, $preview] = $this->import(self::HEADER."\n".$x."\n", 'corrected.csv');
        $preview->assertJsonPath('counts.valid', 0)->assertJsonPath('counts.identical', 10)->assertJsonPath('counts.removed', 10);
        $this->confirm($up, $preview);
        $this->assertEqualsWithDelta(0, $this->sum('B0DNJZR5T7', '2026-11-01', '2026-11-10', 'sales'), 0.001);
        $this->assertEqualsWithDelta(1000, $this->sum('B0CLP7PZN4', '2026-11-01', '2026-11-10', 'sales'), 0.001);
        $this->assertSame(10, (int) DB::table('daily_product_metrics')->count());

        // Rows of other sources and of dates outside the file are never removed
        $p = Product::where('asin', 'B0DNJZR5T7')->sole();
        $this->metric($p, 'US', '2026-11-05', ['sales' => 50.00]);
        $this->metric($p, 'US', '2026-12-01', ['sales' => 60.00]);
        DB::table('daily_product_metrics')->where('product_id', $p->id)->where('date', '2026-12-01')->update(['source' => 'sellerboard_products']);
        [, $again] = $this->import(self::HEADER."\n".$x."\n", 'again.csv');
        $again->assertJsonPath('counts.removed', 0);
    }

    public function test_a_parent_in_the_catalog_is_a_total_row_even_with_a_sku(): void
    {
        $parent = Product::create(['client_id' => $this->client->id, 'asin' => 'B0DPKDC243', 'title' => 'Wash kit', 'category' => 'other', 'is_parent' => true]);
        $csv = implode("\n", [
            self::HEADER,
            self::line(['01-Nov-26', '10-Nov-26', 'Wash kit', 'B0DPKDC243', 'WRX_SM', '66', '', '3,376.49', '', '', '', '', '', '0', '']),
            self::line(['01-Nov-26', '10-Nov-26', 'Wash bundle', 'B0DNJZR5T7', 'WRX_SM_BDL', '66', '', '3,376.49', '', '', '', '', '', '0', '']),
        ])."\n";
        [$up, $preview] = $this->import($csv);
        $preview->assertJsonPath('counts.valid', 10)->assertJsonPath('counts.rejected', 0);
        $this->confirm($up, $preview);
        $this->assertEqualsWithDelta(3376.49, $this->sum('B0DNJZR5T7', '2026-11-01', '2026-11-10', 'sales'), 0.001);
        $this->assertSame(0, (int) DB::table('daily_product_metrics')->where('product_id', $parent->id)->count());
    }

    public function test_reimporting_replaces_the_days_and_keeps_other_figures(): void
    {
        $p = Product::create(['client_id' => $this->client->id, 'asin' => 'B0CLP7PZN4', 'title' => 'Anchor', 'category' => 'other']);
        DB::table('product_marketplaces')->insert(['product_id' => $p->id, 'marketplace' => 'US', 'price' => 10, 'created_at' => now(), 'updated_at' => now()]);
        $this->metric($p, 'US', '2026-11-11', ['sales' => 100.00, 'units' => 1, 'ad_sales' => 80.00, 'orders' => 7]);

        [$up, $preview] = $this->import(self::HEADER."\n".self::line(['11-Nov-26', '11-Nov-26', 'Anchor', 'B0CLP7PZN4', 'WRX_TA7', '40', '2', '7,871.66', '-267.12', '-348.77', '', '', '', '0', '564'])."\n");
        $this->confirm($up, $preview);

        $f = DB::table('daily_product_metrics')->where('product_id', $p->id)->where('date', '2026-11-11')->sole();
        $this->assertEquals(7871.66, $f->sales);
        $this->assertEquals(348.77, $f->ad_spend);
        // Figures the report does not have stay as they were
        $this->assertEquals(80.00, $f->ad_sales);
        $this->assertSame(7, (int) $f->orders);
    }

    public function test_an_end_before_the_start_is_rejected(): void
    {
        [, $preview] = $this->import(self::HEADER."\n".self::line(['10-Nov-26', '01-Nov-26', 'X', 'B0CLP7PZN4', 'SKU1', '1', '', '10', '', '', '', '', '', '0', ''])."\n");
        $preview->assertJsonPath('counts.rejected', 1)->assertJsonPath('counts.valid', 0);
    }
}
