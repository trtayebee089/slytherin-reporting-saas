<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\Client;
use App\Models\Product;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Target Planner: plans, history, copying, permissions, tenant isolation and target vs actual
 * read live from the reporting facts. "Today" is Fri 6 Nov 2026 in the client's timezone, so
 * yesterday (the last elapsed day) is 5 Nov: day 5 of period 1.
 */
class TargetPlannerTest extends ApiTestCase
{
    private Client $client;

    /** @var array<string, Product> */
    private array $cat;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-11-06 12:00:00', 'America/New_York'));
        $this->client = $this->makeClient('acme', ['US', 'UK']);
        $this->cat = $this->makeCatalog($this->client, 'B0TEST', ['US', 'UK']);
        // US: $7,000 sales a day (the brief's example), ACOS 25 %; UK: £100 a day
        foreach (range(1, 5) as $d) {
            $date = sprintf('2026-11-%02d', $d);
            $this->metric($this->cat['s'], 'US', $date, ['sales' => 7000.00, 'ad_spend' => 700.00, 'ad_sales' => 2800.00, 'units' => 70, 'orders' => 60]);
            $this->metric($this->cat['s'], 'UK', $date);
        }
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function admin()
    {
        return $this->makeUser(Role::Admin);
    }

    private function url(string $path, array $q = []): string
    {
        return '/api/targets/'.$path.'?'.http_build_query(array_merge(['client' => 'acme'], $q));
    }

    /** Targets for three periods of one metric */
    private function three(string $metric, $p1, $p2, $p3): array
    {
        return [
            ['period' => 1, 'metric' => $metric, 'value' => $p1],
            ['period' => 2, 'metric' => $metric, 'value' => $p2],
            ['period' => 3, 'metric' => $metric, 'value' => $p3],
        ];
    }

    private function createPlan($user, string $mp = 'US', string $month = '2026-11', array $targets = []): array
    {
        $targets = $targets ?: [
            ...$this->three('sales', 100000, 120000, 130000),
            ...$this->three('units', 1000, 1200, 1300),
            ...$this->three('acos', 0.30, 0.30, 0.30),
        ];

        return $this->as($user)->postJson($this->url('plans'), ['marketplace' => $mp, 'month' => $month, 'targets' => $targets, 'notes' => 'Q4 push'])
            ->assertCreated()->json();
    }

    private function metricOf(array $block, string $key): array
    {
        return collect($block['metrics'])->firstWhere('metric', $key);
    }

    public function test_create_plan_and_track_performance_like_the_brief(): void
    {
        $admin = $this->admin();
        $plan = $this->createPlan($admin);
        $this->assertSame('USD', $plan['currency']);
        $this->assertSame([10, 20], $plan['periodEndDays']);
        $this->assertSame(['2026-11-21', '2026-11-30', 10], [$plan['periods'][2]['start'], $plan['periods'][2]['end'], $plan['periods'][2]['days']]);
        $this->assertCount(9, $plan['targets']);
        $this->assertSame($admin->name, $plan['createdBy']);

        $perf = $this->as($admin)->getJson($this->url('performance', ['marketplace' => 'US', 'month' => '2026-11']))->assertOk()->json();
        $this->assertSame('2026-11-05', $perf['asOf']);
        $this->assertSame('2026-11-05', $perf['dataThrough']);
        $this->assertNotNull($perf['lastUpdatedAt']);
        $this->assertSame('America/New_York', $perf['timezone']);

        $p1 = $perf['periods'][0];
        $this->assertSame(['in_progress', 5, 5], [$p1['state'], $p1['elapsedDays'], $p1['remainingDays']]);
        $sales = $this->metricOf($p1, 'sales');
        $this->assertEquals(100000, $sales['target']);
        $this->assertEquals(35000, $sales['actual']);
        $this->assertEquals(0.35, $sales['achievement']);
        $this->assertEquals(65000, $sales['remaining']);
        $this->assertEquals(13000, $sales['requiredDaily']);
        $this->assertEquals(7000, $sales['currentDaily']);
        $this->assertEquals(70000, $sales['projected']);
        $this->assertEquals(0.7, $sales['projectedAchievement']);
        $this->assertEquals(-15000, $sales['variance']);
        $this->assertSame('behind', $sales['status']);
        $this->assertSame('behind', $p1['status']);

        // ACOS is ad spend ÷ ad sales of the period, not an average of daily ratios
        $acos = $this->metricOf($p1, 'acos');
        $this->assertEquals(0.25, $acos['actual']);
        $this->assertEquals(3500, $acos['numerator']);
        $this->assertEquals(14000, $acos['denominator']);
        $this->assertSame('ahead', $acos['status']);

        $this->assertSame(['upcoming', 'not_started'], [$perf['periods'][1]['state'], $this->metricOf($perf['periods'][1], 'sales')['status']]);

        // Month: target is the sum; expected to date follows period 1's own target
        $month = $this->metricOf($perf['summary'], 'sales');
        $this->assertEquals(350000, $month['target']);
        $this->assertEquals(50000, $month['expectedToDate']);
        $this->assertEquals(210000, $month['projected']);
        $this->assertEquals(0.1, $month['achievement']); // 35k of 350k
        $this->assertEquals(0.30, $this->metricOf($perf['summary'], 'acos')['target']);
        // No target for orders: actuals still reported
        $this->assertSame('no_target', $this->metricOf($p1, 'orders')['status']);
        $this->assertEquals(300, $this->metricOf($p1, 'orders')['actual']);

        $this->assertCount(5, $perf['daily']);
        $this->assertEquals(7000, $perf['daily'][0]['sales']);
        $this->assertTrue($perf['daily'][0]['hasData']);
    }

    /** The same key lists are asserted on the front end's mock (tests/unit/targetsMock.test.ts) */
    public function test_response_shape_matches_the_contract(): void
    {
        $admin = $this->admin();
        $this->createPlan($admin);
        $perf = $this->as($admin)->getJson($this->url('performance', ['marketplace' => 'US', 'month' => '2026-11']))->json();
        $sorted = function (array $a) {
            $k = array_keys($a);
            sort($k);

            return $k;
        };
        $additive = ['achievement', 'actual', 'currentDaily', 'expectedToDate', 'metric', 'projected', 'projectedAchievement', 'remaining', 'requiredDaily', 'status', 'target', 'variance'];
        $ratio = [...$additive, 'denominator', 'numerator', 'requiredRatio'];
        sort($ratio);
        $this->assertSame(['asOf', 'canEdit', 'currency', 'currencyMismatch', 'daily', 'dataThrough', 'lastUpdatedAt', 'marketplace', 'metrics', 'month', 'periods', 'plan', 'summary', 'timezone', 'today'], $sorted($perf));
        $this->assertSame(['createdAt', 'createdBy', 'currency', 'id', 'marketplace', 'month', 'notes', 'periodEndDays', 'periods', 'targets', 'updatedAt', 'updatedBy'], $sorted($perf['plan']));
        $this->assertSame(['elapsedDays', 'metrics', 'period', 'remainingDays', 'state', 'status'], $sorted($perf['periods'][0]));
        $this->assertSame($additive, $sorted($this->metricOf($perf['periods'][0], 'sales')));
        $this->assertSame($ratio, $sorted($this->metricOf($perf['periods'][0], 'acos')));
    }

    public function test_net_profit_uses_the_profit_pages_contribution_margin(): void
    {
        $admin = $this->admin();
        $this->createPlan($admin, 'US', '2026-11', $this->three('netProfit', 30000, 30000, -500));
        $perf = $this->as($admin)->getJson($this->url('performance', ['marketplace' => 'US', 'month' => '2026-11']))->json();
        // 7,000 − 15 referral − 20 FBA − 1 storage − 700 ads − 2 refunds − 25 COGS = 6,237 a day
        $this->assertEquals(6237 * 5, $this->metricOf($perf['periods'][0], 'netProfit')['actual']);

        $profit = $this->as($admin)->getJson('/api/profit?client=acme&marketplace=US&from=2026-11-01&to=2026-11-05')->json();
        $this->assertEquals(6237 * 5, collect($profit['waterfall'])->firstWhere('key', 'contribution_margin')['value']);
    }

    public function test_all_marketplaces_roll_up_in_usd(): void
    {
        $admin = $this->admin();
        $plan = $this->createPlan($admin, 'ALL', '2026-11', $this->three('sales', 100000, 100000, 100000));
        $this->assertSame('USD', $plan['currency']);
        $perf = $this->as($admin)->getJson($this->url('performance', ['marketplace' => 'ALL', 'month' => '2026-11']))->json();
        // US 5 × 7,000 + UK 5 × £100 × 1.27
        $this->assertEquals(35000 + 635, $this->metricOf($perf['periods'][0], 'sales')['actual']);

        // A UK plan is in pounds
        $uk = $this->createPlan($admin, 'UK', '2026-11', $this->three('sales', 1000, 1000, 1000));
        $this->assertSame('GBP', $uk['currency']);
        $perf = $this->as($admin)->getJson($this->url('performance', ['marketplace' => 'uk', 'month' => '2026-11']))->json();
        $this->assertEquals(500, $this->metricOf($perf['periods'][0], 'sales')['actual']);
    }

    public function test_imported_totals_are_used_without_double_counting(): void
    {
        $batch = DB::table('import_batches')->insertGetId([
            'client_id' => $this->client->id, 'import_type' => 'marketplace_daily_metrics', 'source' => 'scale_insights', 'status' => 'committed',
            'original_filename' => 'export.csv', 'file_hash' => hash('sha256', 'x'), 'file_size' => 1, 'file_format' => 'csv',
            'market' => 'US', 'created_at' => now(), 'updated_at' => now(),
        ]);
        foreach (['2026-11-01', '2026-11-02'] as $i => $date) {
            DB::table('marketplace_daily_metrics')->insert([
                'client_id' => $this->client->id, 'import_batch_id' => $batch, 'import_row_number' => $i + 2, 'source' => 'scale_insights',
                'market' => 'US', 'currency' => 'USD', 'date' => $date, 'sales' => 5000, 'units' => 50, 'ppc_cost' => 500, 'ppc_sales' => 1000,
                'ppc_orders' => 0, 'ppc_units' => 0, 'ppc_impressions' => 0, 'ppc_clicks' => 0, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
        $admin = $this->admin();
        $this->createPlan($admin, 'US', '2026-11', $this->three('sales', 100000, 100000, 100000));
        $perf = $this->as($admin)->getJson($this->url('performance', ['marketplace' => 'US', 'month' => '2026-11']))->json();
        // Imported totals win and per-ASIN rows are not added on top; data now runs through Nov 2
        $this->assertSame('2026-11-02', $perf['asOf']);
        $this->assertEquals(10000, $this->metricOf($perf['periods'][0], 'sales')['actual']);
        $this->assertEquals(0.5, $this->metricOf($perf['periods'][0], 'acos')['actual']);
        $this->assertSame(2, $perf['periods'][0]['elapsedDays']);
    }

    public function test_new_data_is_reflected_immediately(): void
    {
        $admin = $this->admin();
        $this->createPlan($admin);
        $q = $this->url('performance', ['marketplace' => 'US', 'month' => '2026-11']);
        $this->assertEquals(35000, $this->metricOf($this->as($admin)->getJson($q)->json()['periods'][0], 'sales')['actual']);

        $this->metric($this->cat['a'], 'US', '2026-11-03', ['sales' => 1000.00]);
        $this->assertEquals(36000, $this->metricOf($this->as($admin)->getJson($q)->json()['periods'][0], 'sales')['actual']);
    }

    public function test_future_days_and_missing_data_are_not_elapsed(): void
    {
        $admin = $this->admin();
        // Today's partial data does not count; only through yesterday
        $this->metric($this->cat['s'], 'US', '2026-11-06', ['sales' => 99999.00]);
        $this->metric($this->cat['s'], 'UK', '2026-11-06');
        $this->createPlan($admin);
        $perf = $this->as($admin)->getJson($this->url('performance', ['marketplace' => 'US', 'month' => '2026-11']))->json();
        $this->assertSame('2026-11-05', $perf['asOf']);
        $this->assertEquals(35000, $this->metricOf($perf['periods'][0], 'sales')['actual']);

        // Next month: nothing elapsed yet
        $dec = $this->as($admin)->getJson($this->url('performance', ['marketplace' => 'US', 'month' => '2026-12']))->assertOk()->json();
        $this->assertNull($dec['plan']);
        $this->assertSame('upcoming', $dec['summary']['state']);
        $this->assertSame(['2026-12-21', '2026-12-31', 11], array_values(array_intersect_key($dec['periods'][2]['period'], array_flip(['start', 'end', 'days']))));

        // Data lagging: if the latest data day is Oct 31, November has started but has no data
        DB::table('daily_product_metrics')->where('date', '>=', '2026-11-01')->delete();
        $this->metric($this->cat['s'], 'US', '2026-10-31');
        $this->metric($this->cat['s'], 'UK', '2026-10-31');
        $lag = $this->as($admin)->getJson($this->url('performance', ['marketplace' => 'US', 'month' => '2026-11']))->json();
        $this->assertSame('awaiting_data', $lag['periods'][0]['state']);
        $this->assertSame('awaiting_data', $this->metricOf($lag['periods'][0], 'sales')['status']);
        $this->assertSame(0, $lag['periods'][0]['elapsedDays']);
    }

    public function test_completed_month(): void
    {
        foreach (range(1, 31) as $d) {
            $this->metric($this->cat['s'], 'US', sprintf('2026-10-%02d', $d), ['sales' => 1000.00]);
        }
        $admin = $this->admin();
        // P1 10,000 (hit exactly), P2 12,000 (10,000 = 83 % → behind), P3 20,000 (11,000 = 55 % → at risk)
        $this->createPlan($admin, 'US', '2026-10', $this->three('sales', 10000, 12000, 20000));
        $perf = $this->as($admin)->getJson($this->url('performance', ['marketplace' => 'US', 'month' => '2026-10']))->json();
        $this->assertSame(['completed', 'completed', 'completed'], array_column($perf['periods'], 'state'));
        $this->assertSame(['achieved', 'behind', 'at_risk'], array_map(fn ($p) => $this->metricOf($p, 'sales')['status'], $perf['periods']));
        $p3 = $this->metricOf($perf['periods'][2], 'sales');
        $this->assertEquals(11000, $p3['actual']);
        $this->assertNull($p3['requiredDaily']);
        $this->assertSame(0, $perf['periods'][2]['remainingDays']);
        $this->assertEquals(31000, $this->metricOf($perf['summary'], 'sales')['actual']);
        $this->assertSame('completed', $perf['summary']['state']);
    }

    public function test_editing_records_history_and_keeps_the_previous_value(): void
    {
        $admin = $this->admin();
        $plan = $this->createPlan($admin);
        $lead = $this->makeUser(Role::TeamLead, [$this->client]);

        $updated = $this->as($lead)->putJson($this->url('plans/'.$plan['id']), [
            'targets' => [
                ['period' => 1, 'metric' => 'sales', 'value' => 110000],   // changed
                ['period' => 2, 'metric' => 'sales', 'value' => 120000],   // unchanged: not logged
                ['period' => 3, 'metric' => 'units', 'value' => null],     // removed
                ['period' => 1, 'metric' => 'orders', 'value' => 800],     // added
            ],
            'reason' => 'Prime Day promo moved',
            'notes' => 'Updated plan',
        ])->assertOk()->json();
        $this->assertSame($lead->name, $updated['updatedBy']);
        $this->assertSame('Updated plan', $updated['notes']);
        $this->assertCount(9, $updated['targets']);

        $history = $this->as($admin)->getJson($this->url('plans/'.$plan['id'].'/history'))->assertOk()->json();
        $latest = collect($history['changes'])->take(3);
        $this->assertEqualsCanonicalizing(['updated', 'removed', 'created'], $latest->pluck('action')->all());
        $change = collect($history['changes'])->firstWhere('action', 'updated');
        $this->assertEquals([1, 'sales', 100000, 110000, 'Prime Day promo moved', $lead->name], [
            $change['period'], $change['metric'], $change['oldValue'], $change['newValue'], $change['reason'], $change['user'],
        ]);
        $this->assertNotNull($change['at']);
        $removed = collect($history['changes'])->firstWhere('action', 'removed');
        $this->assertEquals(1300, $removed['oldValue']);
        $this->assertNull($removed['newValue']);
        // Creation is logged too (plan + one row per value)
        $this->assertSame(1, collect($history['changes'])->where('action', 'plan_created')->count());
        $this->assertSame(9, collect($history['changes'])->where('action', 'created')->where('reason', null)->count());

        // The dashboard shows the current target
        $perf = $this->as($admin)->getJson($this->url('performance', ['marketplace' => 'US', 'month' => '2026-11']))->json();
        $this->assertEquals(110000, $this->metricOf($perf['periods'][0], 'sales')['target']);
        $this->assertNull($this->metricOf($perf['summary'], 'units')['target']); // a period has no units target
    }

    public function test_target_changes_never_modify_actual_reporting_data(): void
    {
        $snapshot = fn () => DB::table('daily_product_metrics')->orderBy('id')->get()->map(fn ($r) => (array) $r)->all();
        $before = $snapshot();
        $admin = $this->admin();
        $plan = $this->createPlan($admin, 'US', '2026-10');
        $this->as($admin)->putJson($this->url('plans/'.$plan['id']), ['targets' => [['period' => 1, 'metric' => 'sales', 'value' => 1]]])->assertOk();
        $this->as($admin)->postJson($this->url('plans/copy'), ['marketplace' => 'US', 'month' => '2026-11'])->assertCreated();
        $this->as($admin)->getJson($this->url('performance', ['marketplace' => 'US', 'month' => '2026-11']))->assertOk();
        $this->assertSame($before, $snapshot());
    }

    public function test_copy_previous_month(): void
    {
        $admin = $this->admin();
        // October has 31 days, so its last period is 11 days long
        $this->createPlan($admin, 'US', '2026-10', [
            ...$this->three('sales', 100000, 100000, 110000),
            ...$this->three('units', 1000, 1000, 1100),
            ...$this->three('tacos', 0.1, 0.1, 0.12),
        ]);
        $copy = $this->as($admin)->postJson($this->url('plans/copy'), ['marketplace' => 'US', 'month' => '2026-11', 'prorate' => true])->assertCreated()->json();
        $value = fn (int $p, string $m) => collect($copy['targets'])->where('period', $p)->firstWhere('metric', $m)['value'];
        $this->assertEquals(100000, $value(1, 'sales'));
        $this->assertEquals(100000, $value(3, 'sales'));    // 110,000 × 10/11
        $this->assertEquals(1000, $value(3, 'units'));
        $this->assertEquals(0.12, $value(3, 'tacos'));      // ratios are not prorated
        $this->assertSame('2026-11', $copy['month']);

        $history = $this->as($admin)->getJson($this->url('plans/'.$copy['id'].'/history'))->json();
        $this->assertSame(9, collect($history['changes'])->where('action', 'copied')->count());
        $this->assertStringContainsString('October 2026', collect($history['changes'])->firstWhere('action', 'copied')['reason']);

        // A month that already has targets is not overwritten
        $this->as($admin)->postJson($this->url('plans/copy'), ['marketplace' => 'US', 'month' => '2026-11'])->assertStatus(409);
        // Nothing to copy from
        $this->as($admin)->postJson($this->url('plans/copy'), ['marketplace' => 'UK', 'month' => '2026-11'])->assertNotFound();

        $show = $this->as($admin)->getJson($this->url('plan', ['marketplace' => 'US', 'month' => '2026-12']))->assertOk()->json();
        $this->assertNull($show['plan']);
        $this->assertSame(['month' => '2026-11', 'hasTargets' => true], $show['previousMonth']);
        $this->assertCount(3, $show['periods']);
    }

    public function test_validation(): void
    {
        $admin = $this->admin();
        $post = fn (array $body) => $this->as($admin)->postJson($this->url('plans'), $body + ['marketplace' => 'US', 'month' => '2026-11']);

        $this->as($admin)->postJson($this->url('plans'), ['marketplace' => 'AU', 'month' => '2026-11'])->assertStatus(422)->assertJsonValidationErrors('marketplace');
        $this->as($admin)->postJson($this->url('plans'), ['marketplace' => 'US', 'month' => '2026-13'])->assertStatus(422)->assertJsonValidationErrors('month');
        $post(['targets' => [['period' => 1, 'metric' => 'sales', 'value' => -1]]])->assertStatus(422)->assertJsonValidationErrors('targets.0.value');
        $post(['targets' => [['period' => 1, 'metric' => 'acos', 'value' => 30]]])->assertStatus(422)->assertJsonValidationErrors('targets.0.value');
        $post(['targets' => [['period' => 1, 'metric' => 'acos', 'value' => 0]]])->assertStatus(422);
        $post(['targets' => [['period' => 4, 'metric' => 'sales', 'value' => 1]]])->assertStatus(422)->assertJsonValidationErrors('targets.0.period');
        $post(['targets' => [['period' => 1, 'metric' => 'roas', 'value' => 1]]])->assertStatus(422);
        $post(['targets' => [['period' => 1, 'metric' => 'sales', 'value' => 1], ['period' => 1, 'metric' => 'sales', 'value' => 2]]])->assertStatus(422);
        $post(['periodEndDays' => [20, 10]])->assertStatus(422)->assertJsonValidationErrors('periodEndDays');

        // Net profit may be a planned loss; custom period boundaries are kept with the plan
        $plan = $post(['targets' => [['period' => 4, 'metric' => 'netProfit', 'value' => -500]], 'periodEndDays' => [7, 14, 21]])->assertCreated()->json();
        $this->assertCount(4, $plan['periods']);
        $post([])->assertStatus(409);
    }

    public function test_role_permissions(): void
    {
        $plan = $this->createPlan($this->admin(), 'US', '2026-11', [...$this->three('sales', 1, 2, 3), ...$this->three('netProfit', 1, 2, 3)]);
        $viewer = $this->makeUser(Role::ClientViewer, [$this->client]);
        $analyst = $this->makeUser(Role::Analyst, [$this->client]);
        $lead = $this->makeUser(Role::TeamLead, [$this->client]);

        // Client viewers see targets and performance, without net profit (internal data)
        $perf = $this->as($viewer)->getJson($this->url('performance', ['marketplace' => 'US', 'month' => '2026-11']))->assertOk()->json();
        $this->assertFalse($perf['canEdit']);
        $this->assertNotContains('netProfit', array_column($perf['metrics'], 'key'));
        $this->assertNotContains('netProfit', array_column($perf['plan']['targets'], 'metric'));
        $this->assertArrayNotHasKey('netProfit', $perf['daily'][0]);
        $history = $this->as($viewer)->getJson($this->url('plans/'.$plan['id'].'/history'))->assertOk()->json();
        $this->assertNotContains('netProfit', array_column($history['changes'], 'metric'));

        // …but cannot change anything
        $this->as($viewer)->postJson($this->url('plans'), ['marketplace' => 'UK', 'month' => '2026-11'])->assertForbidden();
        $this->as($viewer)->putJson($this->url('plans/'.$plan['id']), ['targets' => []])->assertForbidden();
        $this->as($viewer)->postJson($this->url('plans/copy'), ['marketplace' => 'US', 'month' => '2026-12'])->assertForbidden();
        $this->as($viewer)->postJson($this->url('plans/'.$plan['id'].'/notes'), ['body' => 'hi'])->assertForbidden();

        // Analysts and team leads manage targets of their clients
        $this->assertTrue($this->as($analyst)->getJson($this->url('performance', ['marketplace' => 'US', 'month' => '2026-11']))->json('canEdit'));
        $this->as($analyst)->putJson($this->url('plans/'.$plan['id']), ['targets' => [['period' => 1, 'metric' => 'sales', 'value' => 5]]])->assertOk();
        $this->as($lead)->postJson($this->url('plans'), ['marketplace' => 'UK', 'month' => '2026-11'])->assertCreated();
        $this->as($lead)->postJson($this->url('plans/'.$plan['id'].'/notes'), ['body' => 'Watch P2', 'period' => 2, 'metric' => 'sales'])
            ->assertCreated()->assertJsonPath('period', 2);
        $this->as($lead)->postJson($this->url('plans/'.$plan['id'].'/notes'), ['body' => 'x', 'period' => 5])->assertStatus(422);
        $notes = $this->as($viewer)->getJson($this->url('plans/'.$plan['id'].'/history'))->json('notes');
        $this->assertSame('Watch P2', $notes[0]['body']);
    }

    public function test_tenant_isolation(): void
    {
        $other = $this->makeClient('globex', ['US']);
        $admin = $this->admin();
        $plan = $this->createPlan($admin);
        $otherPlan = $this->as($admin)->postJson('/api/targets/plans?client=globex', ['marketplace' => 'US', 'month' => '2026-11'])->assertCreated()->json();

        // A team lead of acme cannot reach globex at all
        $lead = $this->makeUser(Role::TeamLead, [$this->client]);
        $this->as($lead)->getJson('/api/targets/performance?client=globex&marketplace=US&month=2026-11')->assertForbidden();
        $this->as($lead)->getJson('/api/targets/plans?client=globex')->assertForbidden();
        $this->as($lead)->postJson('/api/targets/plans?client=globex', ['marketplace' => 'US', 'month' => '2026-12'])->assertForbidden();

        // …and a globex plan id under acme is "not found"
        $this->as($lead)->putJson($this->url('plans/'.$otherPlan['id']), ['targets' => [['period' => 1, 'metric' => 'sales', 'value' => 9]]])->assertNotFound();
        $this->as($lead)->getJson($this->url('plans/'.$otherPlan['id'].'/history'))->assertNotFound();
        $this->as($lead)->postJson($this->url('plans/'.$otherPlan['id'].'/notes'), ['body' => 'x'])->assertNotFound();
        $this->assertSame(0, DB::table('target_values')->where('target_plan_id', $otherPlan['id'])->count());

        // Lists only show the requested client's plans
        $list = $this->as($lead)->getJson($this->url('plans'))->assertOk()->json();
        $this->assertSame([$plan['id']], array_column($list, 'id'));
        $this->assertSame(9, $list[0]['targetCount']);
    }

    public function test_monthly_summary(): void
    {
        $admin = $this->admin();
        foreach (range(1, 31) as $d) {
            $this->metric($this->cat['s'], 'US', sprintf('2026-10-%02d', $d), ['sales' => 1000.00]);
        }
        $this->createPlan($admin, 'US', '2026-10', $this->three('sales', 10000, 10000, 11000));
        $this->createPlan($admin);
        $summary = $this->as($admin)->getJson($this->url('summary', ['marketplace' => 'US', 'year' => 2026]))->assertOk()->json();
        $this->assertSame(['2026-10', '2026-11'], array_column($summary['months'], 'month'));
        $this->assertEquals(31000, $summary['months'][0]['sales']['actual']);
        $this->assertSame('achieved', $summary['months'][0]['status']);
        $this->assertEquals(350000, $summary['months'][1]['sales']['target']);
        $this->assertNull($summary['months'][1]['netProfit']['target']);
    }
}
