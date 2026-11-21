<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\Client;
use App\Models\DataConnection;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\Support\ImportFiles;

/** Meta Marketing API → shopify_period_costs (source meta_api) → Shopify report, with the API faked. */
class MetaAdsSyncTest extends ApiTestCase
{
    use ImportFiles;

    private Client $client;

    private User $lead;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        config(['services.meta.token' => 'test-token', 'services.meta.lookback_days' => 28]);
        $this->client = $this->makeClient('acme', ['US']);
        $this->lead = $this->makeUser(Role::TeamLead, [$this->client]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function link(array $accounts = ['act_111']): void
    {
        DataConnection::query()->updateOrCreate(['client_id' => $this->client->id, 'provider' => 'meta_ads'], ['status' => 'connected', 'accounts' => $accounts]);
    }

    /** One insights row as Meta returns it */
    private static function day(string $date, float $spend, int $purchases, float $value, int $clicks = 100, int $impressions = 5000): array
    {
        return [
            'date_start' => $date, 'date_stop' => $date, 'spend' => (string) $spend, 'impressions' => (string) $impressions, 'clicks' => (string) $clicks,
            // omni_purchase and the pixel purchase overlap: only the first must count
            'actions' => [
                ['action_type' => 'omni_purchase', 'value' => (string) $purchases],
                ['action_type' => 'offsite_conversion.fb_pixel_purchase', 'value' => (string) $purchases],
                ['action_type' => 'omni_add_to_cart', 'value' => '7'],
                ['action_type' => 'link_click', 'value' => '40'],
            ],
            'action_values' => [['action_type' => 'omni_purchase', 'value' => (string) $value]],
        ];
    }

    private function fakeMeta(array $insightsByAccount, string $currency = 'USD'): void
    {
        $fakes = [];
        foreach ($insightsByAccount as $account => $rows) {
            $fakes["graph.facebook.com/*/$account/insights*"] = Http::response(['data' => $rows]);
            $fakes["graph.facebook.com/*/$account?*"] = Http::response(['id' => $account, 'name' => "Account $account", 'currency' => $currency, 'timezone_name' => 'America/New_York']);
        }
        Http::fake($fakes);
    }

    private function shopifyBlock(string $from, string $to): array
    {
        // The Shopify block appears once the client has Shopify daily data
        $up = $this->as($this->lead)->post('/api/data-feeder/imports?client=acme', ['importType' => 'shopify_daily_metrics', 'source' => 'shopify',
            'file' => $this->csvFile("\"Day\",\"Total sales\",\"Sessions\",\"Orders\"\n\"$from\",100,10,1", uniqid().'.csv')])->assertCreated();
        $id = $up->json('id');
        $preview = $this->as($this->lead)->postJson("/api/data-feeder/imports/$id/preview?client=acme", [])->assertOk();
        $this->as($this->lead)->postJson("/api/data-feeder/imports/$id/confirm?client=acme", ['previewHash' => $preview->json('previewHash')])->assertOk();

        return collect(collect($this->as($this->lead)->getJson('/api/overview'.$this->q('acme', ['from' => $from, 'to' => $to]))->assertOk()->json('scorecard.blocks'))
            ->firstWhere('channel', 'shopify')['rows'])->keyBy('key')->all();
    }

    public function test_sync_writes_one_row_per_day_and_fills_days_without_delivery_with_zeros(): void
    {
        Carbon::setTestNow('2026-11-21 10:00:00');
        $this->link();
        $this->fakeMeta(['act_111' => [self::day('2026-11-18', 50.5, 2, 180), self::day('2026-11-20', 20, 1, 60, 50, 2500)]]);

        $this->artisan('meta:sync', ['client' => 'acme', '--since' => '2026-11-18', '--until' => '2026-11-20'])->assertSuccessful();

        $rows = DB::table('shopify_period_costs')->where('client_id', $this->client->id)->where('source', 'meta_api')->orderBy('period_start')->get();
        $this->assertCount(3, $rows);
        $this->assertSame('2026-11-18', substr((string) $rows[0]->period_start, 0, 10));
        $this->assertEquals(50.5, $rows[0]->meta_ad_spend);
        $this->assertEquals(2, $rows[0]->meta_ad_orders); // not 4: overlapping action types are not added up
        $this->assertEquals(180, $rows[0]->meta_ad_sales);
        $this->assertEquals(7, $rows[0]->meta_adds_to_cart);
        $this->assertEquals(0, $rows[1]->meta_ad_spend); // 19 Nov: no delivery
        $this->assertNull($rows[1]->shipping_costs); // only Meta columns are written

        Http::assertSent(fn ($r) => str_contains($r->url(), '/act_111/insights') && $r['time_increment'] == 1
            && $r['use_unified_attribution_setting'] === 'true' && $r->hasHeader('Authorization', 'Bearer test-token'));
        $conn = DataConnection::query()->where('client_id', $this->client->id)->where('provider', 'meta_ads')->first();
        $this->assertSame('connected', $conn->status);
        $this->assertNotNull($conn->last_sync_at);
        $this->assertDatabaseHas('sync_runs', ['client_id' => $this->client->id, 'provider' => 'meta_ads', 'status' => 'succeeded', 'rows_upserted' => 3]);

        // The report's Meta rows fill themselves for the window
        $report = $this->shopifyBlock('2026-11-18', '2026-11-20');
        $this->assertEquals(70.5, $report['metaAdSpend']['current']);
        $this->assertEquals(240, $report['metaAdSales']['current']);
        $this->assertEquals(3, $report['metaAdOrders']['current']);
        $this->assertEqualsWithDelta(240 / 70.5, $report['metaRoas']['current'], 0.01); // shown to 2 decimals
        $this->assertEqualsWithDelta(150 / 7500, $report['ctr']['current'], 0.000001);
        $this->assertEqualsWithDelta(70.5 / 150, $report['cpc']['current'], 0.000001);
    }

    public function test_default_range_refetches_the_lookback_through_yesterday_and_overwrites_late_attribution(): void
    {
        Carbon::setTestNow('2026-11-21 10:00:00');
        config(['services.meta.lookback_days' => 3]);
        $this->link();
        // The second run: Meta has attributed one more purchase to the 19th since the first
        $answers = [[self::day('2026-11-19', 10, 1, 30)], [self::day('2026-11-19', 10, 2, 75)]];
        Http::fake([
            'graph.facebook.com/*/act_111/insights*' => function () use (&$answers) {
                return Http::response(['data' => array_shift($answers)]);
            },
            'graph.facebook.com/*/act_111?*' => Http::response(['currency' => 'USD']),
        ]);
        $this->artisan('meta:sync')->assertSuccessful();
        $this->artisan('meta:sync')->assertSuccessful();
        Http::assertSent(fn ($r) => str_contains($r->url(), '/insights') && json_decode($r['time_range'], true) === ['since' => '2026-11-18', 'until' => '2026-11-20']);

        $rows = DB::table('shopify_period_costs')->where('source', 'meta_api')->orderBy('period_start')->get();
        $this->assertSame(['2026-11-18', '2026-11-19', '2026-11-20'], $rows->map(fn ($r) => substr((string) $r->period_start, 0, 10))->all());
        $this->assertEquals(2, $rows[1]->meta_ad_orders);
        $this->assertEquals(75, $rows[1]->meta_ad_sales);
    }

    public function test_several_ad_accounts_are_added_up_per_day(): void
    {
        $this->link(['act_111', 'act_222']);
        $this->fakeMeta(['act_111' => [self::day('2026-11-10', 10, 1, 30)], 'act_222' => [self::day('2026-11-10', 5, 1, 20)]]);
        $this->artisan('meta:sync', ['--since' => '2026-11-10', '--until' => '2026-11-10'])->assertSuccessful();

        $row = DB::table('shopify_period_costs')->where('source', 'meta_api')->first();
        $this->assertEquals(15, $row->meta_ad_spend);
        $this->assertEquals(2, $row->meta_ad_orders);
        $this->assertEquals(50, $row->meta_ad_sales);
    }

    public function test_an_imported_ads_manager_export_wins_its_days_and_the_api_fills_the_rest(): void
    {
        $this->link();
        $this->fakeMeta(['act_111' => [
            self::day('2026-11-01', 10, 1, 30), self::day('2026-11-02', 10, 1, 30), self::day('2026-11-03', 10, 1, 30), self::day('2026-11-04', 10, 1, 30),
        ]]);
        $this->artisan('meta:sync', ['--since' => '2026-11-01', '--until' => '2026-11-04'])->assertSuccessful();

        // The team imported an export for the first two days (100 spend)
        $up = $this->as($this->lead)->post('/api/data-feeder/imports?client=acme', ['importType' => 'shopify_period_costs', 'source' => 'meta_ads',
            'file' => $this->csvFile("Reporting starts,Reporting ends,Amount spent (USD)\n2026-11-01,2026-11-02,100", uniqid().'.csv')])->assertCreated();
        $preview = $this->as($this->lead)->postJson("/api/data-feeder/imports/{$up->json('id')}/preview?client=acme", [])->assertOk();
        $this->as($this->lead)->postJson("/api/data-feeder/imports/{$up->json('id')}/confirm?client=acme", ['previewHash' => $preview->json('previewHash')])->assertOk();

        $report = $this->shopifyBlock('2026-11-01', '2026-11-04');
        $this->assertEquals(120, $report['metaAdSpend']['current']); // export 100 + API 10 + 10
        // The export has no purchases: the API's daily rows cover every day for that field
        $this->assertEquals(4, $report['metaAdOrders']['current']);
    }

    public function test_an_api_error_marks_the_connection_and_the_run_as_failed(): void
    {
        $this->link();
        Http::fake(['graph.facebook.com/*' => Http::response(['error' => ['message' => 'Error validating access token', 'code' => 190]], 400)]);

        $this->artisan('meta:sync', ['--since' => '2026-11-10', '--until' => '2026-11-10'])->assertFailed();

        $conn = DataConnection::query()->where('provider', 'meta_ads')->first();
        $this->assertSame('error', $conn->status);
        $this->assertStringContainsString('Error validating access token (code 190)', $conn->detail);
        $this->assertDatabaseHas('sync_runs', ['provider' => 'meta_ads', 'status' => 'failed']);
        $this->assertDatabaseMissing('shopify_period_costs', ['source' => 'meta_api']);
    }

    public function test_accounts_in_different_currencies_are_refused(): void
    {
        $this->link(['act_111', 'act_222']);
        Http::fake([
            'graph.facebook.com/*/act_111?*' => Http::response(['currency' => 'USD']),
            'graph.facebook.com/*/act_222?*' => Http::response(['currency' => 'EUR']),
            'graph.facebook.com/*' => Http::response(['data' => []]),
        ]);
        $this->artisan('meta:sync', ['--since' => '2026-11-10', '--until' => '2026-11-10'])->assertFailed();
        $this->assertStringContainsString('different currencies', DataConnection::query()->where('provider', 'meta_ads')->value('detail'));
    }

    public function test_meta_connect_checks_the_account_and_links_it(): void
    {
        $this->fakeMeta(['act_123456789' => []]);
        $this->artisan('meta:connect', ['client' => 'acme', 'accounts' => ['123456789']])->assertSuccessful();
        $conn = DataConnection::query()->where('client_id', $this->client->id)->where('provider', 'meta_ads')->first();
        $this->assertSame(['act_123456789'], $conn->accounts);
        $this->assertSame('connected', $conn->status);

        $this->artisan('meta:connect', ['client' => 'acme', 'accounts' => ['not-an-id']])->assertFailed();
        $this->artisan('meta:connect', ['client' => 'acme', '--disconnect' => true])->assertSuccessful();
        $this->assertSame([], $conn->fresh()->accounts);
        // A client without accounts is skipped, not failed
        $this->artisan('meta:sync')->assertSuccessful();
    }

    public function test_without_a_token_nothing_is_called(): void
    {
        config(['services.meta.token' => null]);
        $this->link();
        Http::fake();
        $this->artisan('meta:sync')->assertSuccessful();
        Http::assertNothingSent();
    }

    public function test_settings_lists_the_meta_connection(): void
    {
        $this->link();
        $res = $this->as($this->makeUser(Role::Admin))->getJson('/api/settings?client=acme')->assertOk();
        $meta = collect($res->json('connections'))->firstWhere('id', 'meta_ads');
        $this->assertSame('connected', $meta['status']);
        $this->assertSame(['act_111'], $meta['accounts']);
    }
}
