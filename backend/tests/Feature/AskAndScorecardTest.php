<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\Client;
use App\Models\User;
use App\Services\Ask\AskModel;
use Illuminate\Support\Facades\DB;

/** Ask the Data metric answers and the overview report grid, from imported marketplace totals. */
class AskAndScorecardTest extends ApiTestCase
{
    private Client $client;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->client = $this->makeClient('acme', ['US', 'UK']);
        $this->admin = $this->makeUser(Role::Admin);
        // Current bi-week 2026-10-08 → 2026-10-21, previous 2026-09-24 → 2026-10-07, last year 2025-10-08 → 2025-10-21 (calendar dates)
        $this->imported('US', '2026-10-08', ['sales' => 1000.00, 'units' => 40, 'orders' => 38, 'ppc_cost' => 150.00, 'ppc_sales' => 600.00, 'ppc_orders' => 12, 'ppc_clicks' => 300, 'ppc_impressions' => 30000, 'refund_cost' => 20.00, 'cost_of_goods' => 200.00]);
        $this->imported('US', '2026-09-30', ['sales' => 800.00, 'units' => 30, 'ppc_cost' => 200.00, 'ppc_sales' => 500.00]);
        $this->imported('US', '2025-10-09', ['sales' => 500.00, 'units' => 20, 'ppc_cost' => 50.00, 'ppc_sales' => 250.00]);
        $this->imported('UK', '2026-10-10', ['sales' => 100.00, 'units' => 5, 'ppc_cost' => 10.00, 'ppc_sales' => 40.00]);
        $this->imported('US', '2025-01-01', ['sales' => 1.00]); // history, so comparisons are available
    }

    private function imported(string $market, string $date, array $values = []): void
    {
        $batch = DB::table('import_batches')->insertGetId([
            'client_id' => $this->client->id, 'import_type' => 'marketplace_daily_metrics', 'source' => 'scale_insights', 'status' => 'committed',
            'original_filename' => 'export.csv', 'file_hash' => hash('sha256', uniqid('', true)), 'file_size' => 1, 'file_format' => 'csv',
            'market' => $market, 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('marketplace_daily_metrics')->insert($values + [
            'client_id' => $this->client->id, 'import_batch_id' => $batch, 'import_row_number' => 2, 'source' => 'scale_insights',
            'market' => $market, 'currency' => $market === 'UK' ? 'GBP' : 'USD', 'date' => $date,
            'sales' => 0, 'units' => 0, 'ppc_cost' => 0, 'ppc_sales' => 0, 'ppc_orders' => 0, 'ppc_units' => 0, 'ppc_impressions' => 0, 'ppc_clicks' => 0,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function ask(User $user, string $question, array $filters = [])
    {
        return $this->as($user)->postJson('/api/ask'.$this->q('acme', $filters), ['question' => $question]);
    }

    public function test_overview_scorecard_has_previous_current_and_last_year(): void
    {
        $res = $this->as($this->admin)->getJson('/api/overview'.$this->q('acme'))->assertOk();
        $res->assertJsonPath('scorecard.ranges.previous', ['from' => '2026-09-24', 'to' => '2026-10-07'])
            ->assertJsonPath('scorecard.ranges.lastYear', ['from' => '2025-10-08', 'to' => '2025-10-21']);
        $blocks = collect($res->json('scorecard.blocks'))->keyBy('marketplace');
        $this->assertSame(['ALL', 'US', 'UK'], $blocks->keys()->all());

        $us = collect($blocks['US']['rows'])->keyBy('key');
        $this->assertEquals(1000, $us['sales']['current']);
        $this->assertEquals(800, $us['sales']['previous']);
        $this->assertEquals(500, $us['sales']['lastYear']);
        $this->assertEquals(0.25, $us['sales']['previousChange']);
        $this->assertEquals(1, $us['sales']['lastYearChange']);
        $this->assertEquals(400, $us['organicSales']['current']);
        $this->assertEquals(0.15, $us['tacos']['current']);
        $this->assertEquals(0.25, $us['acos']['current']);
        $this->assertEquals(0.04, $us['cvr']['current']);   // 12 ad orders / 300 clicks
        $this->assertEquals(0.01, $us['ctr']['current']);
        $this->assertSame('down', $us['ppcSpend']['better']);
        // 1000 − 150 ads − 20 refunds − 200 COGS
        $this->assertEquals(630, $us['contribution']['current']);

        $uk = collect($blocks['UK']['rows'])->keyBy('key');
        $this->assertSame('GBP', $blocks['UK']['currency']);
        $this->assertEquals(100, $uk['sales']['current']);
        $this->assertNull($uk['sales']['previousChange']); // no UK sales in the previous window
        // All marketplaces in USD: 1000 + 100 × 1.27
        $this->assertEquals(1127, collect($blocks['ALL']['rows'])->firstWhere('key', 'sales')['current']);
    }

    public function test_scorecard_hides_profit_rows_from_client_viewers(): void
    {
        $viewer = $this->makeUser(Role::ClientViewer, [$this->client]);
        $keys = collect($this->as($viewer)->getJson('/api/overview'.$this->q('acme', ['marketplace' => 'US']))->assertOk()->json('scorecard.blocks.0.rows'))->pluck('key');
        $this->assertContains('sales', $keys);
        $this->assertNotContains('contribution', $keys);
        $this->assertNotContains('margin', $keys);
    }

    public function test_sellerboard_profit_row_appears_when_a_period_matches(): void
    {
        $batch = DB::table('import_batches')->insertGetId([
            'client_id' => $this->client->id, 'import_type' => 'marketplace_period_metrics', 'source' => 'sellerboard', 'status' => 'committed',
            'original_filename' => 'sb.csv', 'file_hash' => hash('sha256', 'sb'), 'file_size' => 1, 'file_format' => 'csv', 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('marketplace_period_metrics')->insert([
            'client_id' => $this->client->id, 'import_batch_id' => $batch, 'import_row_number' => 2, 'source' => 'sellerboard', 'market' => 'US', 'currency' => 'USD',
            'period_start' => '2026-10-08', 'period_end' => '2026-10-21', 'sales' => 1000, 'units' => 40, 'advertising_cost' => 150, 'net_profit' => 321.50,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $rows = collect($this->as($this->admin)->getJson('/api/overview'.$this->q('acme', ['marketplace' => 'US']))->assertOk()->json('scorecard.blocks.0.rows'))->keyBy('key');
        $this->assertEquals(321.5, $rows['sellerboardProfit']['current']);
        $this->assertNull($rows['sellerboardProfit']['previous']);
    }

    public function test_ask_answers_a_metric_question_with_the_previous_period(): void
    {
        $res = $this->ask($this->admin, 'What were sales and TACoS in the US?')->assertOk();
        $res->assertJsonPath('engine', 'rules')->assertJsonPath('currency', 'USD')->assertJsonPath('visualization.type', 'table');
        $rows = collect($res->json('visualization.rows'))->keyBy('metric');
        $this->assertSame('$1,000.00', $rows['Total Sales']['value']);
        $this->assertSame('$800.00', $rows['Total Sales']['previous']);
        $this->assertSame('▲ 25.00%', $rows['Total Sales']['change']);
        $this->assertSame('15.00%', $rows['TACOS']['value']);
        $this->assertStringContainsString('marketplace_daily_metrics', $res->json('query'));
        $this->assertDatabaseHas('ask_queries', ['client_id' => $this->client->id, 'intent' => 'metrics']);
    }

    public function test_ask_reads_dates_and_marketplace_breakdowns(): void
    {
        $res = $this->ask($this->admin, 'Sales by marketplace for 2026-10-01 to 2026-10-21')->assertOk();
        $res->assertJsonPath('visualization.type', 'bar')->assertJsonPath('visualization.categories', ['US', 'UK']);
        $this->assertEquals([1000, 127], $res->json('visualization.series.0.data'));

        $daily = $this->ask($this->admin, 'Show daily PPC spend in the US this month')->assertOk();
        $daily->assertJsonPath('visualization.type', 'line');
        $this->assertSame('2026-10-01', $daily->json('visualization.categories.0'));
        $this->assertEquals(150, $daily->json('visualization.series.0.data.7')); // 2026-10-08

        $this->ask($this->admin, 'sales in CA last month')->assertOk(); // not a client marketplace: falls back to the filter
        $this->ask($this->admin, 'sales 2024-01-01 to 2024-01-31')->assertOk()->assertJsonPath('visualization', null);
    }

    public function test_ask_withholds_profit_from_roles_without_profit_view(): void
    {
        $viewer = $this->makeUser(Role::ClientViewer, [$this->client]);
        $res = $this->ask($viewer, 'What was my profit and margin?')->assertOk();
        $this->assertStringContainsString('not available for your role', $res->json('answer'));
        $this->assertNotContains('Contribution Profit', array_column($res->json('visualization.rows'), 'metric'));
        $this->assertEmpty(array_filter($this->as($viewer)->getJson('/api/ask/suggestions')->assertOk()->json(), fn ($s) => str_contains(strtolower($s), 'profit')));

        $admin = $this->ask($this->admin, 'What was my profit and margin?')->assertOk();
        $this->assertContains('Contribution Profit', array_column($admin->json('visualization.rows'), 'metric'));
    }

    public function test_ask_is_tenant_scoped(): void
    {
        $other = $this->makeClient('other', ['US']);
        $analyst = $this->makeUser(Role::Analyst, [$other]);
        $this->as($analyst)->postJson('/api/ask'.$this->q('acme'), ['question' => 'sales?'])->assertForbidden();
    }

    public function test_a_configured_model_words_the_answer_from_the_computed_figures(): void
    {
        $fake = new class implements AskModel
        {
            public ?array $grounding = null;

            public function enabled(): bool
            {
                return true;
            }

            public function name(): string
            {
                return 'gpt-4.1-mini';
            }

            public function answer(string $question, array $grounding): ?string
            {
                $this->grounding = $grounding;

                return 'Sales were $1,000.00.';
            }
        };
        $this->app->instance(AskModel::class, $fake);

        $res = $this->ask($this->admin, 'sales in the US')->assertOk();
        $res->assertJsonPath('engine', 'gpt-4.1-mini')->assertJsonPath('answer', 'Sales were $1,000.00.')->assertJsonPath('visualization.type', 'table');
        $this->assertEquals(1000, $fake->grounding['metrics'][0]['value']);
        $this->assertSame(['US'], $fake->grounding['marketplaces']);
    }
}
