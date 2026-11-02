<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\Client;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/** Reports read imported marketplace totals (Data Feeder) for clients that have any. */
class ImportedReportingTest extends ApiTestCase
{
    private Client $client;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->client = $this->makeClient('acme', ['US', 'UK']);
        $this->user = $this->makeUser(Role::Admin);
    }

    private function imported(string $market, string $date, array $values = [], string $source = 'scale_insights'): void
    {
        $batch = DB::table('import_batches')->insertGetId([
            'client_id' => $this->client->id, 'import_type' => 'marketplace_daily_metrics', 'source' => $source, 'status' => 'committed',
            'original_filename' => 'export.csv', 'file_hash' => hash('sha256', uniqid('', true)), 'file_size' => 1, 'file_format' => 'csv',
            'market' => $market, 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('marketplace_daily_metrics')->insert($values + [
            'client_id' => $this->client->id, 'import_batch_id' => $batch, 'import_row_number' => 2, 'source' => $source,
            'market' => $market, 'currency' => $market === 'UK' ? 'GBP' : 'USD', 'date' => $date,
            'sales' => 0, 'units' => 0, 'ppc_cost' => 0, 'ppc_sales' => 0, 'ppc_orders' => 0, 'ppc_units' => 0, 'ppc_impressions' => 0, 'ppc_clicks' => 0,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    public function test_overview_and_profit_use_imported_totals_without_double_counting(): void
    {
        // Per-ASIN facts exist too: once a client has imports they are not added on top
        $cat = $this->makeCatalog($this->client, 'B0TEST', ['US']);
        $this->metric($cat['a'], 'US', '2026-10-10', ['sales' => 999.00, 'units' => 99]);

        $this->imported('US', '2026-10-08', ['sales' => 1000.10, 'units' => 40, 'orders' => 38, 'ppc_cost' => 150.00, 'ppc_sales' => 600.00,
            'referral_fees' => 150.02, 'fulfillment_fees' => 120.00, 'refund_cost' => 20.00, 'cost_of_goods' => 200.00]);
        $this->imported('US', '2026-10-21', ['sales' => 500.20, 'units' => 20, 'ppc_cost' => 50.00, 'referral_fees' => 75.03]);
        $this->imported('US', '2026-09-30', ['sales' => 750.00, 'units' => 30]); // previous period
        $this->imported('US', '2026-11-01', ['sales' => 9999.00]);               // outside the range
        $this->imported('US', '2025-01-01', ['sales' => 5000.00]);               // history, so the comparison is available

        $res = $this->as($this->user)->getJson('/api/overview'.$this->q('acme', ['marketplace' => 'US']))->assertOk();
        $res->assertJsonPath('kpis.sales.value', 1500.3)
            ->assertJsonPath('kpis.sales.previous', 750)
            ->assertJsonPath('kpis.units.value', 60);

        $steps = collect($this->as($this->user)->getJson('/api/profit'.$this->q('acme', ['marketplace' => 'US']))->assertOk()->json('waterfall'))->keyBy('key');
        $this->assertEquals(1500.3, $steps['revenue']['value']);
        $this->assertEquals(225.05, $steps['referral_fees']['value']);
        $this->assertEquals(120, $steps['fba_fees']['value']);
        $this->assertEquals(200, $steps['ad_spend']['value']);
        $this->assertEquals(20, $steps['refunds']['value']);
        $this->assertEquals(200, $steps['cogs']['value']);
        // 1500.30 − 225.05 − 120 − 200 − 20 − 200
        $this->assertEquals(735.25, $steps['contribution_margin']['value']);
    }

    public function test_imported_totals_roll_up_to_usd_and_one_source_wins_per_day(): void
    {
        $this->imported('US', '2026-10-10', ['sales' => 100.00]);
        $this->imported('US', '2026-10-10', ['sales' => 80.00], 'generic');   // same day, lower priority
        $this->imported('US', '2026-10-11', ['sales' => 30.00], 'generic');   // only source that day
        $this->imported('UK', '2026-10-10', ['sales' => 100.00]);

        $all = $this->as($this->user)->getJson('/api/sales'.$this->q('acme'))->assertOk();
        // US 100 + 30, UK 100 GBP × 1.27
        $all->assertJsonPath('kpis.sales.value', 257)->assertJsonPath('period.currency', 'USD');

        $uk = $this->as($this->user)->getJson('/api/sales'.$this->q('acme', ['marketplace' => 'UK']))->assertOk();
        $uk->assertJsonPath('kpis.sales.value', 100)->assertJsonPath('period.currency', 'GBP');
    }

    public function test_freshness_follows_the_imported_data(): void
    {
        $this->imported('US', '2026-10-19', ['sales' => 10.00]);
        $res = $this->as($this->user)->getJson('/api/meta?client=acme')->assertOk();
        $us = collect($res->json('freshness'))->firstWhere('marketplace', 'US');
        $this->assertSame('2026-10-19', $us['dataThrough'] ?? null);
    }
}
