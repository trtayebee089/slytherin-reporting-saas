<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\Client;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Support\ImportFiles;

/**
 * Sellerboard Dashboard › Products, group by parent (XLSX), imported as a Products report: no
 * date columns (the period is in the file name), a parent total row (no SKU) above its children
 * (each with a "COG / Price" line, some with ad costs only), and products without variations.
 */
class SellerboardParentDashboardImportTest extends ApiTestCase
{
    use ImportFiles;

    private const NAME = 'Acme_Dashboard_Products_Group_by_Parent_01_12_2025-10_12_2025_(2026_11_30_21_42_14_399)_sellerboard.com.xlsx';

    private Client $client;

    private User $lead;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->client = $this->makeClient('acme', ['US']);
        $this->lead = $this->makeUser(Role::TeamLead, [$this->client]);
    }

    /** [product, asin, sku, units, refunds, sales, promo, ads, refund cost, fees, cogs, net profit, sessions] */
    private static function row(array $v): array
    {
        [$product, $asin, $sku, $units, $refunds, $sales, $promo, $ads, $refundCost, $fees, $cogs, $profit, $sessions] = $v;

        return [$product, $asin, $sku, $units, $refunds, $sales, $promo, $ads, $ads, '', '', '', '', '', '', '', '-', $refundCost,
            $fees, $cogs, '', '', $profit, '', '', '', '', 63367, '', $sessions, '', ''];
    }

    private function file(string $name = self::NAME): UploadedFile
    {
        return $this->xlsxFile([
            ['Product', 'ASIN', 'SKU', 'Units', 'Refunds', 'Sales', 'Promo', 'Ads', 'Sponsored products (PPC)', 'Sponsored Display',
                'Sponsored brands (HSA)', 'Sponsored Brands Video', 'Full-Funnel ads', "Google\nads", "Facebook\nads", '% Refunds', 'Sellable Quota',
                'Refund cost', 'Amazon fees', 'Cost of Goods', 'Shipping', 'Gross profit', 'Net profit', 'Estimated payout', 'Expenses',
                'Margin', 'ROI', 'BSR', 'TACOS', 'Sessions', 'Unit Session Percentage', 'Average Sales Price'],
            // Parent total, its two selling children, then a child with ad costs only
            self::row(['Anchor kit', 'B0PARENT01', '', 30, 2, 1500.0, -20.0, -160.0, -40.0, -300.0, -450.0, 530.0, 600]),
            self::row(["Anchor 5lb\nCOG: 15 / Price: 50", 'B0CHILDA01', 'SKU-A', 20, 1, 1000.0, -20.0, -100.0, -20.0, -200.0, -300.0, 360.0, 400]),
            self::row(["Anchor 7lb\nCOG: 15 / Price: 50", 'B0CHILDB01', 'SKU-B', 10, 1, 500.0, 0, -50.0, -20.0, -100.0, -150.0, 180.0, 150]),
            self::row(["Anchor 5lb\nCOG: 15 / Price: 50", 'B0CHILDA01', 'SKU-A-FBM', '', '', '', '', -10.0, '', '', '', -10.0, 50]),
            // A product without variations, two SKUs
            self::row(['Soap bundle', 'B0STANDAL1', 'SKU-S1', 2, 0, 40.0, 0, -5.0, 0, -8.0, -10.0, 17.0, 20]),
            self::row(['Soap bundle', 'B0STANDAL1', 'SKU-S2', 1, 0, 20.0, 0, 0, 0, -4.0, -5.0, 11.0, 10]),
        ], $name, 'TDSheet');
    }

    private function sum(string $asin, string $col): float
    {
        return (float) DB::table('daily_product_metrics as m')->join('products as p', 'p.id', '=', 'm.product_id')
            ->where('p.asin', $asin)->whereBetween('m.date', ['2025-12-01', '2025-12-10'])->sum("m.$col");
    }

    public function test_the_group_by_parent_export_imports_with_the_period_from_its_name(): void
    {
        $up = $this->as($this->lead)->post('/api/data-feeder/imports?client=acme', [
            'importType' => 'product_period_report', 'source' => 'sellerboard_products', 'market' => 'US', 'file' => $this->file(),
        ])->assertCreated();
        $up->assertJsonPath('periodStart', '2025-12-01')->assertJsonPath('periodEnd', '2025-12-10');
        $preview = $this->as($this->lead)->postJson("/api/data-feeder/imports/{$up->json('id')}/preview?client=acme", [])->assertOk();
        $preview->assertJsonPath('counts.rejected', 0);
        $this->as($this->lead)->postJson("/api/data-feeder/imports/{$up->json('id')}/confirm?client=acme", ['previewHash' => $preview->json('previewHash')])
            ->assertOk()->assertJsonPath('status', 'committed');

        // Children summed per ASIN and spread over 1–10 Dec; the parent total is not imported twice
        $this->assertEqualsWithDelta(1000.0, $this->sum('B0CHILDA01', 'sales'), 0.001);
        $this->assertEqualsWithDelta(110.0, $this->sum('B0CHILDA01', 'ad_spend'), 0.001); // the ads-only line is kept
        $this->assertEqualsWithDelta(450.0, $this->sum('B0CHILDA01', 'sessions'), 0.001);
        $this->assertEqualsWithDelta(500.0, $this->sum('B0CHILDB01', 'sales'), 0.001);
        $this->assertEqualsWithDelta(0.0, $this->sum('B0PARENT01', 'sales'), 0.001);
        $this->assertEqualsWithDelta(60.0, $this->sum('B0STANDAL1', 'sales'), 0.001);
        $this->assertSame(10, DB::table('daily_product_metrics as m')->join('products as p', 'p.id', '=', 'm.product_id')->where('p.asin', 'B0CHILDB01')->count());

        // Children (the ads-only one included) sit under their parent; the product without variations has none
        $parents = DB::table('products')->where('client_id', $this->client->id)->pluck('parent_asin', 'asin');
        $this->assertSame('B0PARENT01', $parents['B0CHILDA01']);
        $this->assertSame('B0PARENT01', $parents['B0CHILDB01']);
        $this->assertNull($parents['B0STANDAL1']);
    }

    public function test_without_a_period_in_the_name_it_asks_for_one(): void
    {
        $up = $this->as($this->lead)->post('/api/data-feeder/imports?client=acme', [
            'importType' => 'product_period_report', 'source' => 'sellerboard_products', 'market' => 'US', 'file' => $this->file('export.xlsx'),
        ])->assertCreated();
        $this->as($this->lead)->postJson("/api/data-feeder/imports/{$up->json('id')}/preview?client=acme", [])
            ->assertStatus(422)->assertJsonValidationErrors('periodStart');
        $this->as($this->lead)->postJson("/api/data-feeder/imports/{$up->json('id')}/preview?client=acme", ['periodStart' => '2025-12-01', 'periodEnd' => '2025-12-10'])
            ->assertOk()->assertJsonPath('counts.rejected', 0);
    }
}
