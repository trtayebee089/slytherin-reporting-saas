<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\Client;
use App\Models\Product;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Parent forecast editor: base (same period last year, previous days, or a typed-in amount)
 * times (1 + growth), saved per parent and read back by the breakdown.
 */
class TargetForecastTest extends ApiTestCase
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
        // Last November, child A only: $80 a day, $10 ad spend a day, 10 units
        foreach (range(1, 30) as $d) {
            $this->metric($this->cat['a'], 'US', sprintf('2025-11-%02d', $d), ['sales' => 80.00]);
        }
        // 22–31 Oct this year, standalone product: $50 a day
        foreach (range(22, 31) as $d) {
            $this->metric($this->cat['s'], 'US', sprintf('2026-10-%02d', $d), ['sales' => 50.00]);
        }
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function save($user, array $parents, int $status = 200): array
    {
        return $this->as($user)->putJson('/api/targets/forecasts?client=acme', ['marketplace' => 'US', 'month' => '2026-11', 'parents' => $parents])
            ->assertStatus($status)->json();
    }

    public function test_growth_forecasts_are_saved_and_shown_in_the_breakdown(): void
    {
        $admin = $this->makeUser(Role::Admin);
        $r = $this->as($admin)->getJson('/api/targets/forecasts?client=acme&marketplace=US&month=2026-11')->assertOk()->json();
        $this->assertNull($r['planId']);
        $parent = collect($r['parents'])->firstWhere('key', 'B0TESTP001');
        $this->assertEquals(2400, $parent['base']['ly']['sales']);
        $this->assertNull($parent['setting']);
        $s = collect($r['parents'])->firstWhere('key', 'B0TESTS001');
        $this->assertEquals(500 * 3, $s['base']['previous']['sales']); // 10 days scaled to 10/10/10

        $r = $this->save($admin, [
            ['parent' => 'B0TESTP001', 'base' => 'ly', 'salesGrowth' => 0.15, 'adGrowth' => 0.1],
            ['parent' => 'B0TESTS001', 'base' => 'previous', 'salesGrowth' => 0, 'adGrowth' => 0],
        ]);
        $this->assertNotNull($r['planId']);
        $parent = collect($r['parents'])->firstWhere('key', 'B0TESTP001');
        $this->assertSame('growth', $parent['source']);
        $this->assertEquals(['base' => 'ly', 'salesGrowth' => 0.15, 'adGrowth' => 0.1], array_intersect_key($parent['setting'], array_flip(['base', 'salesGrowth', 'adGrowth'])));
        $this->assertEquals(2760, $parent['forecast']['sales']);   // 2400 × 1.15
        $this->assertEquals(330, $parent['forecast']['adSpend']);  // 300 × 1.1
        $this->assertEquals(1500, collect($r['parents'])->firstWhere('key', 'B0TESTS001')['forecast']['sales']);

        $b = $this->as($admin)->getJson('/api/targets/breakdown?client=acme&marketplace=US&month=2026-11')->assertOk()->json();
        $bp = collect($b['parents'])->firstWhere('key', 'B0TESTP001');
        $this->assertEquals(920, $bp['periods'][0]['forecast']['sales']);  // 800 × 1.15
        $this->assertEquals(115, $bp['periods'][0]['forecast']['units']);  // 100 × 1.15
        $this->assertEquals(round(110 / 920, 4), $bp['periods'][0]['forecast']['tacos']);
        $this->assertEquals(2760 + 1500, $b['account']['month']['forecast']['sales']);

        // Changing one parent leaves the others alone; base none removes a forecast
        $this->save($admin, [['parent' => 'B0TESTS001', 'base' => 'none']]);
        $b = $this->as($admin)->getJson('/api/targets/breakdown?client=acme&marketplace=US&month=2026-11')->json();
        $this->assertEquals(2760, $b['account']['month']['forecast']['sales']);
        $this->assertSame(0, DB::table('target_parent_settings')->where('parent_asin', 'B0TESTS001')->count());
    }

    public function test_manual_amounts_use_last_years_account_ratios(): void
    {
        $admin = $this->makeUser(Role::Admin);
        $r = $this->save($admin, [['parent' => 'B0NEW', 'base' => 'manual', 'manualSales' => 3000, 'manualAdSpend' => 600]]);
        $row = collect($r['parents'])->firstWhere('key', 'B0NEW');
        $this->assertEquals(3000, $row['forecast']['sales']);
        $this->assertEquals(600, $row['forecast']['adSpend']);
        // Last year's ASP was $8 (80 ÷ 10 units)
        $this->assertEquals(375, $row['forecast']['units']);
        $values = DB::table('target_parent_values')->where('parent_asin', 'B0NEW')->where('metric', 'cogs')->pluck('value')->map(fn ($v) => (float) $v)->all();
        $this->assertEqualsWithDelta([312.5, 312.5, 312.5], $values, 0.01); // COGS 25 ÷ 80 of each 1000
    }

    public function test_validation_and_permissions(): void
    {
        $admin = $this->makeUser(Role::Admin);
        $this->save($admin, [['parent' => 'B0TESTP001', 'base' => 'ly', 'salesGrowth' => 9]], 422);
        $this->save($admin, [['parent' => 'B0TESTP001', 'base' => 'manual']], 422);
        $this->save($admin, [['parent' => 'B0TESTP001', 'base' => 'yesterday']], 422);

        $viewer = $this->makeUser(Role::ClientViewer, [$this->client]);
        $this->as($viewer)->getJson('/api/targets/forecasts?client=acme&marketplace=US&month=2026-11')->assertOk()->assertJsonPath('canEdit', false);
        $this->save($viewer, [['parent' => 'B0TESTP001', 'base' => 'ly']], 403);
    }
}
