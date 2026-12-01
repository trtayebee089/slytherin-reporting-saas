<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\Client;
use App\Models\Product;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Target Planner breakdown (the "Product Performance" sheet view): account and parent-ASIN
 * blocks, per-period actuals, mid-period checkpoint, previous window and last year, with
 * like-for-like changes. "Today" is Fri 6 Nov 2026 in New York, so 1–5 Nov have elapsed.
 */
class TargetBreakdownTest extends ApiTestCase
{
    private Client $client;

    /** @var array<string, Product> */
    private array $cat;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-11-06 12:00:00', 'America/New_York'));
        $this->client = $this->makeClient('acme', ['US']);
        $this->cat = $this->makeCatalog($this->client, 'B0TEST', ['US']);

        foreach (range(1, 5) as $d) {
            $date = sprintf('2026-11-%02d', $d);
            $this->metric($this->cat['a'], 'US', $date, ['promotion_value' => 3.00]);
            $this->metric($this->cat['b'], 'US', $date, ['sales' => 200.00]);
            $this->metric($this->cat['s'], 'US', $date);
        }
        // Previous window of period 1 (22–31 Oct) and the same days last year, child A only
        foreach (range(22, 31) as $d) {
            $this->metric($this->cat['a'], 'US', sprintf('2026-10-%02d', $d), ['sales' => 50.00]);
        }
        foreach (range(1, 10) as $d) {
            $this->metric($this->cat['a'], 'US', sprintf('2025-11-%02d', $d), ['sales' => 80.00]);
        }
        DB::table('inventory_snapshots')->insert([
            ['client_id' => $this->client->id, 'product_id' => $this->cat['a']->id, 'marketplace' => 'US', 'snapshot_date' => '2026-11-05', 'available' => 40, 'inbound' => 0, 'reserved' => 0],
            ['client_id' => $this->client->id, 'product_id' => $this->cat['b']->id, 'marketplace' => 'US', 'snapshot_date' => '2026-11-05', 'available' => 60, 'inbound' => 0, 'reserved' => 0],
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function breakdown($user, string $month = '2026-11'): array
    {
        return $this->as($user)->getJson('/api/targets/breakdown?'.http_build_query(['client' => 'acme', 'marketplace' => 'US', 'month' => $month]))
            ->assertOk()->json();
    }

    public function test_account_and_parent_blocks_like_the_sheet(): void
    {
        $r = $this->breakdown($this->makeUser(Role::Admin));

        $this->assertSame('2026-11-05', $r['asOf']);
        $this->assertSame('products', $r['accountSource']);
        $p1 = $r['periods'][0];
        $this->assertSame(['in_progress', 5], [$p1['state'], $p1['elapsedDays']]);
        $this->assertSame(['2026-10-22', '2026-10-31'], [$p1['previous']['from'], $p1['previous']['to']]);
        $this->assertSame(['2025-11-01', '2025-11-10'], [$p1['ly']['from'], $p1['ly']['to']]);
        $this->assertSame(['2026-11-01', '2026-11-05'], [$p1['checkpoint']['from'], $p1['checkpoint']['to']]);
        $this->assertSame(['2026-11-21', '2026-11-30'], [$r['periods'][2]['start'], $r['periods'][2]['end']]);

        // Account: every product, 1–5 Nov
        $acc = $r['account']['periods'][0];
        $this->assertEquals(2000, $acc['actual']['sales']);
        $this->assertEquals(2000, $r['account']['month']['actual']['sales']);
        $this->assertEquals(800, $r['account']['month']['ly']['sales']);

        // Parent (children A + B) first, then the standalone product under its own ASIN
        $this->assertSame(['B0TESTP001', 'B0TESTS001'], array_column($r['parents'], 'key'));
        $parent = $r['parents'][0];
        $this->assertSame(['Parent B0TEST', 2, 100], [$parent['title'], $parent['childCount'], $parent['stock']]);
        $this->assertNull($r['parents'][1]['stock']);

        $pp = $parent['periods'][0];
        $this->assertEquals(1500, $pp['actual']['sales']);
        $this->assertEquals(1500, $pp['checkpoint']['sales']);
        $this->assertEquals(500, $pp['previous']['sales']);
        $this->assertEquals(800, $pp['ly']['sales']);
        // In progress and no prediction: nothing to compare yet (WoW / YoY wait for the prediction or the full period)
        $this->assertNull($pp['basis']);
        $this->assertNull($pp['wow']);
        $this->assertNull($pp['yoy']);
        $this->assertEquals(round(100 / 1500, 4), $pp['actual']['tacos']);
        $this->assertEquals(15, $pp['actual']['asp']);      // 1500 ÷ 100 units
        $this->assertEquals(0.1, $pp['actual']['conversion']); // 100 units ÷ 1000 sessions

        // Contribution profit (the sheet's, replacing net profit) includes promo: per A-day 100 − 3 − 2 − 36 − 25 − 10 = 24
        $a = $r['parents'][1]['periods'][0]['actual'];
        $this->assertEquals(5 * 27, $a['contributionProfit']); // standalone: no promo → 100 − 2 − 36 − 25 − 10
        $this->assertEquals(15, $pp['actual']['promo']);
        $this->assertEquals(5 * 24 + 5 * 127, $pp['actual']['contributionProfit']);
        $this->assertEquals(round((5 * 24 + 5 * 127) / 1500, 4), $pp['actual']['contributionMargin']);
        $this->assertArrayNotHasKey('netProfit', $pp['actual']);
        $this->assertArrayNotHasKey('margin', $pp['actual']);
        $this->assertArrayNotHasKey('fbaFees', $pp['actual']);
        $this->assertEquals(5 * 3 * 20, $acc['actual']['fbaFees']);
        $this->assertEquals(5 * (24 + 127 + 27), $acc['actual']['contributionProfit']);

        // Nothing to compare with yet
        $this->assertNull($r['parents'][1]['periods'][0]['wow']);
        // Upcoming periods have no actuals or changes yet, but do have last year
        $this->assertNull($parent['periods'][1]['actual']);
        $this->assertNull($parent['periods'][1]['yoy']);
        // Period 2's previous window (1–10 Nov) is still running, so it is not shown yet
        $this->assertNull($parent['periods'][1]['previous']);
        $this->assertEquals(0, $parent['periods'][1]['ly']['sales']);
    }

    public function test_plan_targets_and_profit_visibility(): void
    {
        $admin = $this->makeUser(Role::Admin);
        $this->as($admin)->postJson('/api/targets/plans?client=acme', ['marketplace' => 'US', 'month' => '2026-11', 'targets' => [
            ['period' => 1, 'metric' => 'sales', 'value' => 3000], ['period' => 2, 'metric' => 'sales', 'value' => 3000], ['period' => 3, 'metric' => 'sales', 'value' => 4000],
            ['period' => 1, 'metric' => 'adSpend', 'value' => 300], ['period' => 2, 'metric' => 'adSpend', 'value' => 300], ['period' => 3, 'metric' => 'adSpend', 'value' => 400],
        ]])->assertCreated();

        $r = $this->breakdown($admin);
        $this->assertEquals(10000, $r['account']['targets']['month']['sales']);
        $this->assertEquals(0.1, $r['account']['targets']['month']['tacos']);
        $this->assertEquals(3000, $r['account']['targets']['periods']['1']['sales']);

        $viewer = $this->makeUser(Role::ClientViewer, [$this->client]);
        $v = $this->breakdown($viewer);
        $keys = array_column($v['metrics'], 'key');
        $this->assertContains('sales', $keys);
        foreach (['netProfit', 'cogs', 'promo', 'margin', 'contributionProfit'] as $hidden) {
            $this->assertNotContains($hidden, $keys);
            $this->assertArrayNotHasKey($hidden, $v['parents'][0]['periods'][0]['actual']);
        }
    }

    public function test_parent_forecasts_and_catalog_parents_without_data(): void
    {
        $admin = $this->makeUser(Role::Admin);
        $planId = $this->as($admin)->postJson('/api/targets/plans?client=acme', ['marketplace' => 'US', 'month' => '2026-11'])
            ->assertCreated()->json('id');
        // A listed product with no sales yet still gets a block
        $new = Product::create(['client_id' => $this->client->id, 'asin' => 'B0NEW00001', 'title' => 'New launch', 'category' => 'tool']);
        $new->marketplaces()->create(['marketplace' => 'US', 'price' => 20.00]);

        $put = fn (string $parent, int $period, string $metric, float $value) => DB::table('target_parent_values')->insert([
            'target_plan_id' => $planId, 'parent_asin' => $parent, 'period_number' => $period, 'metric' => $metric, 'value' => $value,
            'source' => 'manual', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $put('B0TESTP001', 1, 'sales', 3000);
        $put('B0TESTP001', 1, 'adSpend', 300);
        $put('B0TESTP001', 2, 'sales', 2000);
        $put('B0NEW00001', 1, 'sales', 1000);
        $put('B0NEW00001', 1, 'amazonFees', 150);

        $r = $this->breakdown($admin);
        $this->assertTrue($r['hasForecast']);
        $this->assertContains('B0NEW00001', array_column($r['parents'], 'key'));

        $parent = collect($r['parents'])->firstWhere('key', 'B0TESTP001');
        $this->assertEquals(3000, $parent['periods'][0]['forecast']['sales']);
        $this->assertEquals(0.1, $parent['periods'][0]['forecast']['tacos']);
        // Period 1 is in progress: actual vs forecast stays empty; WoW / YoY compare the prediction
        $p1 = $parent['periods'][0];
        $this->assertNull($p1['vsForecast']);
        $this->assertSame('prediction', $p1['basis']);
        $this->assertEquals(5.0, $p1['wow']['sales']);   // 3000 predicted vs 500 previous
        $this->assertEquals(2.75, $p1['yoy']['sales']);  // 3000 predicted vs 800 last year
        $this->assertEquals(5000, $parent['month']['forecast']['sales']);
        $this->assertNull($parent['month']['vsForecast']);
        $this->assertSame('prediction', $parent['month']['basis']);
        $this->assertNull($parent['periods'][2]['forecast']);

        // Account forecast = sum of the parents; the fee split is not forecast, the contribution is
        $acc = $r['account']['periods'][0]['forecast'];
        $this->assertEquals(4000, $acc['sales']);
        $this->assertEquals(150, $acc['amazonFees']);
        $this->assertNull($acc['fbaFees']);
        $this->assertEquals(4000 - 150 - 300, $acc['contributionProfit']);
        $this->assertEquals(6000, $r['account']['month']['forecast']['sales']);

        $newBlock = collect($r['parents'])->firstWhere('key', 'B0NEW00001');
        $this->assertSame('New launch', $newBlock['title']);
        $this->assertEquals(0, $newBlock['periods'][0]['actual']['sales']);
        $this->assertNull($newBlock['periods'][0]['vsForecast']);
    }

    public function test_a_completed_period_compares_the_actual_and_fills_actual_vs_forecast(): void
    {
        foreach (range(6, 10) as $d) {
            $date = sprintf('2026-11-%02d', $d);
            $this->metric($this->cat['a'], 'US', $date, ['promotion_value' => 3.00]);
            $this->metric($this->cat['b'], 'US', $date, ['sales' => 200.00]);
        }
        Carbon::setTestNow(Carbon::parse('2026-11-12 12:00:00', 'America/New_York'));
        $admin = $this->makeUser(Role::Admin);
        $planId = $this->as($admin)->postJson('/api/targets/plans?client=acme', ['marketplace' => 'US', 'month' => '2026-11'])->assertCreated()->json('id');
        DB::table('target_parent_values')->insert(['target_plan_id' => $planId, 'parent_asin' => 'B0TESTP001', 'period_number' => 1,
            'metric' => 'sales', 'value' => 2500, 'source' => 'manual', 'created_at' => now(), 'updated_at' => now()]);

        $p1 = collect($this->breakdown($admin)['parents'])->firstWhere('key', 'B0TESTP001')['periods'][0];
        $this->assertSame('actual', $p1['basis']);
        $this->assertEquals(3000, $p1['actual']['sales']);
        $this->assertEquals(1.2, $p1['vsForecast']['sales']);  // 3000 of 2500
        $this->assertEquals(5.0, $p1['wow']['sales']);         // 3000 vs 500
        $this->assertEquals(2.75, $p1['yoy']['sales']);        // 3000 vs 800
    }

    public function test_the_active_parent_list_keeps_only_its_parents(): void
    {
        $admin = $this->makeUser(Role::Admin);
        $this->as($admin)->putJson('/api/report-parents?client=acme', ['items' => [['asin' => 'B0TESTP001'], ['asin' => 'B0NODATA01', 'title' => 'Coming soon']]])->assertOk();

        $r = $this->breakdown($admin);
        $this->assertSame(['B0TESTP001', 'B0NODATA01'], array_column($r['parents'], 'key'));
        $this->assertSame('active_parents', $r['accountSource']);
        $this->assertSame(2, $r['activeParents']);
        // The account block is the active parents' total (children A + B), not every product
        $this->assertEquals(1500, $r['account']['periods'][0]['actual']['sales']);
        $this->assertEquals(800, $r['account']['month']['ly']['sales']);

        // A child ASIN on the list stands for its parent: only parents get blocks
        $this->as($admin)->putJson('/api/report-parents?client=acme', ['items' => [['asin' => 'B0TESTA001'], ['asin' => 'B0TESTB001'], ['asin' => 'B0NODATA01']]])->assertOk();
        $c = $this->breakdown($admin);
        $this->assertSame(['B0TESTP001', 'B0NODATA01'], array_column($c['parents'], 'key'));
        $this->assertSame(2, $c['activeParents']);
        $this->assertEquals(1500, $c['account']['periods'][0]['actual']['sales']);
        $this->as($admin)->putJson('/api/report-parents?client=acme', ['items' => [['asin' => 'B0TESTP001'], ['asin' => 'B0NODATA01']]])->assertOk();

        // The forecast editor lists the same parents
        $keys = array_column($this->as($admin)->getJson('/api/targets/forecasts?client=acme&marketplace=US&month=2026-11')->assertOk()->json('parents'), 'key');
        $this->assertEqualsCanonicalizing(['B0TESTP001', 'B0NODATA01'], $keys);
    }

    public function test_team_and_client_feedback_per_slot(): void
    {
        $analyst = $this->makeUser(Role::Analyst, [$this->client]);
        $viewer = $this->makeUser(Role::ClientViewer, [$this->client]);
        $put = fn ($user, array $body) => $this->as($user)->putJson('/api/targets/feedback?client=acme', ['marketplace' => 'US', 'month' => '2026-11'] + $body);

        // Team writes the BD team side, the client the client side, of the same slots
        $put($analyst, ['period' => 1, 'body' => 'Scaled converting campaigns'])->assertOk();
        $put($viewer, ['period' => 1, 'body' => 'Sales lower than last year'])->assertOk();
        $put($analyst, ['parent' => 'B0TESTP001', 'period' => 0, 'body' => 'Price drop hurt revenue'])->assertOk();

        $r = $this->breakdown($viewer);
        $this->assertSame('client', $r['feedbackSide']);
        $acc = collect($r['feedback'])->first(fn ($f) => $f['parent'] === null && $f['period'] === 1);
        $this->assertSame('Scaled converting campaigns', $acc['team']['body']);
        $this->assertSame($analyst->name, $acc['team']['by']);
        $this->assertSame('Sales lower than last year', $acc['client']['body']);
        $parent = collect($r['feedback'])->first(fn ($f) => $f['parent'] === 'B0TESTP001');
        $this->assertNull($parent['period']);
        $this->assertNull($parent['client']);
        $this->assertSame('team', $this->breakdown($analyst)['feedbackSide']);

        // Saving again replaces; an empty body removes only that side
        $put($analyst, ['period' => 1, 'body' => 'Updated'])->assertOk();
        $put($viewer, ['period' => 1, 'body' => ''])->assertOk();
        $acc = collect($this->breakdown($analyst)['feedback'])->first(fn ($f) => $f['parent'] === null && $f['period'] === 1);
        $this->assertSame('Updated', $acc['team']['body']);
        $this->assertNull($acc['client']);
        $put($viewer, ['period' => 9, 'body' => 'x'])->assertUnprocessable();
    }

    public function test_requires_target_view_and_a_valid_scope(): void
    {
        $other = $this->makeClient('other', ['US']);
        $outsider = $this->makeUser(Role::ClientViewer, [$other]);
        $this->as($outsider)->getJson('/api/targets/breakdown?client=acme&marketplace=US&month=2026-11')->assertForbidden();
        $this->as($this->makeUser(Role::Admin))->getJson('/api/targets/breakdown?client=acme&marketplace=UK&month=2026-11')->assertUnprocessable();
    }
}
