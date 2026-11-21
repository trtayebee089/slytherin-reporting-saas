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
 * Sellerboard "Orders" report (the bi-weekly report's C.Profit tab): one row per order line,
 * summed per ASIN and day into daily_product_metrics without touching ad or session figures.
 */
class SellerboardOrdersImportTest extends ApiTestCase
{
    use ImportFiles;

    /** The export's own header, including the Cyrillic "с" in "Refund сost" */
    private const HEADER = 'Order number,Order date,Product,ASIN,SKU,Units,Refunds,Sales,Promo,Sellable Quota,Refund сost,Amazon fees,Cost of Goods,Shipping,Gross profit,Expenses,Net profit,Margin,ROI,Coupon,Comment';

    private const ROWS = [
        // Two orders of the same ASIN on the same day, one with a promo
        '"114-5211612-2574636 / Shipped / COG: 63,67 / FBA",13.10.2026,"WAVESRX PWC Anchoring Bundle | 5lb / Price: 153,99",B0CLP7X9YN,WRX_BDL,1,,153.99,,,,-32.74,-63.67,,57.58,,57.58,37.39,90.44,,',
        '"113-0424886-1635414 / Shipped / COG: 63,67 / FBA",13.10.2026,"WAVESRX PWC Anchoring Bundle | 5lb / Price: 153,99",B0CLP7X9YN,WRX_BDL,2,,307.98,-16.49,,,-65.48,-127.34,,98.67,,98.67,32.04,77.49,abc,',
        // A return of another ASIN the next day
        '"111-9251527-2561864 / Return / COG: 5,61 / FBA",14.10.2026,"Dock Line 4PK / Price: 24,69",B0CL6NLTGM,WRXFL38,1,1,24.69,,-,-21.73,-9.46,-5.61,,-12.11,,-12.11,-49.05,-215.86,,',
    ];

    private Client $client;

    private User $lead;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->client = $this->makeClient('acme', ['US']);
        $this->lead = $this->makeUser(Role::TeamLead, [$this->client]);
    }

    private function import(array $rows, string $name = 'C.Profit.csv'): array
    {
        $up = $this->as($this->lead)->post('/api/data-feeder/imports?client=acme', [
            'importType' => 'product_order_lines', 'source' => 'sellerboard_orders', 'market' => 'US',
            'file' => $this->csvFile(self::HEADER."\n".implode("\n", $rows)."\n", $name),
        ])->assertCreated();
        $preview = $this->as($this->lead)->postJson("/api/data-feeder/imports/{$up->json('id')}/preview?client=acme", [])->assertOk();

        return [$up, $preview];
    }

    private function confirm($up, $preview): void
    {
        $this->as($this->lead)->postJson("/api/data-feeder/imports/{$up->json('id')}/confirm?client=acme", ['previewHash' => $preview->json('previewHash')])
            ->assertOk()->assertJsonPath('status', 'committed');
    }

    private function fact(string $asin, string $date): object
    {
        return DB::table('daily_product_metrics as m')->join('products as p', 'p.id', '=', 'm.product_id')
            ->where('p.asin', $asin)->where('m.date', $date)->select('m.*')->sole();
    }

    public function test_order_lines_are_summed_per_asin_and_day(): void
    {
        [$up, $preview] = $this->import(self::ROWS);
        // Every column of the export is recognised or deliberately ignored
        $columns = collect($up->json('columns'))->keyBy('header');
        $this->assertSame('mapped', $columns['Refund сost']['status']);
        $this->assertSame('mapped', $columns['Refunds']['status']);
        $this->assertSame('ignored', $columns['Gross profit']['status']);
        $this->assertFalse(collect($up->json('columns'))->contains('status', 'unmapped'));

        $preview->assertJsonPath('counts.valid', 2)->assertJsonPath('counts.rejected', 0);
        $this->confirm($up, $preview);

        $bundle = $this->fact('B0CLP7X9YN', '2026-10-13');
        $this->assertSame([3, 2, 0], [(int) $bundle->units, (int) $bundle->orders, (int) $bundle->refund_units]);
        $this->assertEquals(461.97, $bundle->sales);
        $this->assertEquals(16.49, $bundle->promotion_value);
        $this->assertEquals(98.22, $bundle->fba_fees);   // Amazon fees, as a cost
        $this->assertEquals(0, $bundle->referral_fees);
        $this->assertEquals(191.01, $bundle->cogs);
        $this->assertEquals(156.25, $bundle->profits);
        $this->assertSame('sellerboard_orders', $bundle->source);

        $ret = $this->fact('B0CL6NLTGM', '2026-10-14');
        $this->assertSame([1, 1], [(int) $ret->units, (int) $ret->refund_units]);
        $this->assertEquals(21.73, $ret->refunds);

        // New products join the catalog with Sellerboard's " / Price: …" suffix removed
        $this->assertSame('WAVESRX PWC Anchoring Bundle | 5lb', Product::where('asin', 'B0CLP7X9YN')->value('title'));

        // The same file again changes nothing
        $this->as($this->lead)->post('/api/data-feeder/imports?client=acme', [
            'importType' => 'product_order_lines', 'source' => 'sellerboard_orders', 'market' => 'US',
            'file' => $this->csvFile(self::HEADER."\n".implode("\n", self::ROWS)."\n", 'again.csv'),
        ])->assertStatus(409);
    }

    public function test_ads_and_sessions_already_stored_are_kept(): void
    {
        $p = Product::create(['client_id' => $this->client->id, 'asin' => 'B0CLP7X9YN', 'title' => 'Bundle', 'category' => 'other']);
        DB::table('product_marketplaces')->insert(['product_id' => $p->id, 'marketplace' => 'US', 'price' => 10, 'created_at' => now(), 'updated_at' => now()]);
        // A Scale Insights row for the day: ads, sessions and its own fee split
        $this->metric($p, 'US', '2026-10-13', ['sales' => 400.00, 'units' => 2, 'ad_spend' => 55.00, 'ad_sales' => 200.00, 'sessions' => 120, 'referral_fees' => 60.00, 'fba_fees' => 30.00, 'cogs' => 120.00]);

        [$up, $preview] = $this->import(array_slice(self::ROWS, 0, 2));
        $this->assertStringContainsString('Replaces the stored values', json_encode($this->as($this->lead)->getJson("/api/data-feeder/imports/{$up->json('id')}/rows?client=acme")->json()));
        $this->confirm($up, $preview);

        $f = $this->fact('B0CLP7X9YN', '2026-10-13');
        // Sellerboard's order economics replace the stored ones…
        $this->assertEquals(461.97, $f->sales);
        $this->assertSame(3, (int) $f->units);
        $this->assertEquals(98.22, $f->fba_fees);
        $this->assertEquals(0, $f->referral_fees); // never counted twice with the combined Amazon fees
        $this->assertEquals(191.01, $f->cogs);
        // …and the ad and traffic figures stay
        $this->assertEquals(55.00, $f->ad_spend);
        $this->assertEquals(200.00, $f->ad_sales);
        $this->assertSame(120, (int) $f->sessions);

        // The Profit page's contribution for the ASIN now uses them:
        // 461.97 − 0 − 98.22 − 1 storage − 55 ads − 2 refunds (fixture) − 191.01
        $profit = $this->as($this->lead)->getJson('/api/profit?client=acme&marketplace=US&from=2026-10-13&to=2026-10-13')->assertOk();
        $row = collect($profit->json('rows'))->firstWhere('asin', 'B0CLP7X9YN');
        $this->assertEquals(461.97, $row['revenue']);
        $this->assertEquals(98.22, $row['fbaFees']);
    }

    public function test_marketplace_is_required_and_bad_lines_are_reported(): void
    {
        $this->as($this->lead)->post('/api/data-feeder/imports?client=acme', [
            'importType' => 'product_order_lines', 'source' => 'sellerboard_orders',
            'file' => $this->csvFile(self::HEADER."\n".self::ROWS[0]."\n", 'nomarket.csv'),
        ])->assertCreated()->json('id');

        [, $preview] = $this->import([self::ROWS[0], '"x / Shipped",13.10.2026,"P",NOTANASIN,S,1,,1,,,,,,,,,,,,,']);
        $preview->assertJsonPath('counts.valid', 1)->assertJsonPath('counts.rejected', 1);
    }
}
