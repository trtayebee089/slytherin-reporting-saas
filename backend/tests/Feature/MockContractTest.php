<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\ReviewComment;
use App\Models\ReviewSection;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Mock-versus-real contract compatibility. Responses captured from the Nuxt mock server
 * (tests/Fixtures/mock, refreshed with tests/Fixtures/capture-mock.mjs) are compared with the
 * real API's responses for the same request: every object must have exactly the same keys and
 * every value the same JSON type, recursively. Nulls and empty arrays on either side are
 * skipped, since they carry no shape.
 */
class MockContractTest extends ApiTestCase
{
    private User $admin;

    private string $asin;

    private string $launchAsin;

    protected function setUp(): void
    {
        parent::setUp();
        $client = $this->makeClient('wavesrx', ['US', 'UK']);
        $this->admin = $this->makeUser(Role::Admin, attrs: ['name' => 'Ada Admin', 'email' => 'ada@example.test']);
        $this->makeUser(Role::Analyst, [$client], attrs: ['name' => 'Andy Analyst']);
        $cat = $this->makeCatalog($client, 'B0WAVE', ['US', 'UK']);
        $this->asin = $cat['a']->asin;
        $cat['b']->update(['launch_date' => '2026-08-01']);
        $this->launchAsin = $cat['b']->asin;
        $now = now();

        foreach (['2026-09-24', '2026-10-01', '2026-10-08', '2026-10-15', '2026-10-21'] as $d) {
            foreach (['US', 'UK'] as $mp) {
                foreach ([$cat['a'], $cat['b'], $cat['s']] as $p) {
                    $this->metric($p, $mp, $d);
                }
            }
        }
        $this->metric($cat['a'], 'US', '2025-10-15');

        // Ads: one campaign → group → target → search term with metrics
        $c = DB::table('ad_campaigns')->insertGetId(['client_id' => $client->id, 'marketplace' => 'US', 'external_id' => 'c1', 'name' => 'SP | Test', 'type' => 'SP', 'status' => 'enabled', 'targeting' => 'manual', 'daily_budget' => 50, 'created_at' => $now, 'updated_at' => $now]);
        DB::table('ad_campaign_products')->insert(['ad_campaign_id' => $c, 'product_id' => $cat['a']->id]);
        $g = DB::table('ad_groups')->insertGetId(['ad_campaign_id' => $c, 'external_id' => 'g1', 'name' => 'Main', 'status' => 'enabled', 'default_bid' => 1.1, 'created_at' => $now, 'updated_at' => $now]);
        $t = DB::table('ad_targets')->insertGetId(['ad_group_id' => $g, 'ad_campaign_id' => $c, 'external_id' => 't1', 'text' => 'epoxy', 'match_type' => 'exact', 'status' => 'enabled', 'bid' => 1.2, 'created_at' => $now, 'updated_at' => $now]);
        $t2 = DB::table('ad_targets')->insertGetId(['ad_group_id' => $g, 'ad_campaign_id' => $c, 'external_id' => 't2', 'text' => 'wasted', 'match_type' => 'phrase', 'status' => 'enabled', 'bid' => 1.2, 'created_at' => $now, 'updated_at' => $now]);
        $st = DB::table('ad_search_terms')->insertGetId(['ad_target_id' => $t, 'ad_campaign_id' => $c, 'text' => 'epoxy resin', 'created_at' => $now, 'updated_at' => $now]);
        foreach (['2026-10-10', '2026-10-01'] as $d) {
            $m = ['date' => $d, 'impressions' => 1000, 'clicks' => 10, 'spend' => 12.5, 'sales' => 40, 'orders' => 2, 'created_at' => $now, 'updated_at' => $now];
            DB::table('ad_target_daily_metrics')->insert(['ad_target_id' => $t, 'ad_campaign_id' => $c] + $m);
            DB::table('ad_target_daily_metrics')->insert(['ad_target_id' => $t2, 'ad_campaign_id' => $c, 'sales' => 0] + $m);
            DB::table('ad_search_term_daily_metrics')->insert(['ad_search_term_id' => $st, 'ad_campaign_id' => $c] + $m);
        }

        // Operations
        DB::table('inventory_snapshots')->insert([
            ['client_id' => $client->id, 'product_id' => $cat['a']->id, 'marketplace' => 'US', 'snapshot_date' => self::END, 'available' => 40, 'inbound' => 24, 'reserved' => 3, 'created_at' => $now, 'updated_at' => $now],
            ['client_id' => $client->id, 'product_id' => $cat['b']->id, 'marketplace' => 'US', 'snapshot_date' => self::END, 'available' => 500, 'inbound' => 0, 'reserved' => 3, 'created_at' => $now, 'updated_at' => $now],
        ]);
        DB::table('fba_capacity')->insert([
            ['client_id' => $client->id, 'marketplace' => 'US', 'month' => '2026-10-01', 'limit_cubic_feet' => 500, 'used_cubic_feet' => 300, 'projected_cubic_feet' => null, 'created_at' => $now, 'updated_at' => $now],
            ['client_id' => $client->id, 'marketplace' => 'US', 'month' => '2026-11-01', 'limit_cubic_feet' => 450, 'used_cubic_feet' => null, 'projected_cubic_feet' => 320, 'created_at' => $now, 'updated_at' => $now],
        ]);
        DB::table('inbound_shipments')->insert(['client_id' => $client->id, 'marketplace' => 'US', 'external_id' => 'FBA1', 'name' => 'US restock', 'status' => 'shipped', 'units' => 24, 'skus' => 1, 'created_on' => '2026-10-10', 'eta' => '2026-10-30', 'destination' => 'ONT8', 'created_at' => $now, 'updated_at' => $now]);
        DB::table('account_health_snapshots')->insert(['client_id' => $client->id, 'marketplace' => 'US', 'snapshot_date' => self::END, 'on_time_delivery_rate' => 0.95, 'on_time_delivery_target' => 0.9, 'late_shipment_rate' => 0.01, 'late_shipment_target' => 0.04, 'order_defect_rate' => 0.002, 'compliance_issues' => 1, 'created_at' => $now, 'updated_at' => $now]);
        DB::table('product_review_stats')->insert(['product_id' => $cat['a']->id, 'month' => '2026-10-01', 'rating' => 4.5, 'reviews' => 100, 'new_reviews' => 5, 'created_at' => $now, 'updated_at' => $now]);
        DB::table('listing_issues')->insert(['client_id' => $client->id, 'product_id' => $cat['a']->id, 'severity' => 'low', 'title' => 'Only 5 of 7 images', 'detail' => 'Add images', 'detected_on' => '2026-10-10', 'created_at' => $now, 'updated_at' => $now]);
        DB::table('product_notes')->insert(['client_id' => $client->id, 'product_id' => $cat['a']->id, 'user_id' => $this->admin->id, 'author_name' => 'Ada Admin', 'body' => 'Note', 'created_at' => $now, 'updated_at' => $now]);
        DB::table('monthly_goals')->insert(['client_id' => $client->id, 'marketplace' => 'US', 'month' => '2026-10', 'sales_target' => 1000, 'margin_target' => 0.22, 'tacos_ceiling' => 0.165, 'created_at' => $now, 'updated_at' => $now]);
        DB::table('data_connections')->insert(['client_id' => $client->id, 'provider' => 'amazon_sp_api', 'status' => 'error', 'last_sync_at' => $now, 'detail' => 'Token expired', 'accounts' => json_encode(['NA']), 'created_at' => $now, 'updated_at' => $now]);

        $this->makeAlert($client, 'US', ['product_id' => $cat['a']->id, 'owner_id' => $this->admin->id, 'snoozed_until' => '2026-10-30', 'metric' => ['name' => 'Sales', 'format' => 'money', 'threshold' => 1.5, 'series' => [['date' => self::END, 'value' => 1.5]]]]);
        $this->makeTask($client, ['assignee_id' => $this->admin->id, 'clickup_url' => 'https://app.clickup.com/t/1']);
        DB::table('marketplace_notes')->insert(['client_id' => $client->id, 'marketplace' => 'US', 'body' => 'Note', 'updated_by_id' => $this->admin->id, 'updated_by_name' => 'Ada Admin', 'created_at' => $now, 'updated_at' => $now]);
        DB::table('activity_logs')->insert(['client_id' => $client->id, 'user_id' => $this->admin->id, 'actor_name' => 'Ada Admin', 'action' => 'edited', 'target' => 'x', 'icon' => 'i-lucide-pencil', 'created_at' => $now]);
    }

    /** Requests mirror tests/Fixtures/capture-mock.mjs */
    public static function endpoints(): array
    {
        $f = 'client=wavesrx&marketplace=ALL&from=2026-10-08&to=2026-10-21&compare=previous';

        return [
            'me' => ['me', 'GET', '/api/auth/me'],
            'meta' => ['meta', 'GET', '/api/meta'],
            'products-options' => ['products-options', 'GET', "/api/products/options?$f"],
            'team-members' => ['team-members', 'GET', '/api/team/members'],
            'overview' => ['overview', 'GET', "/api/overview?$f"],
            'sales' => ['sales', 'GET', "/api/sales?$f&granularity=week"],
            'sales-asins' => ['sales-asins', 'GET', "/api/sales/asins?$f&pageSize=3"],
            'advertising' => ['advertising', 'GET', "/api/advertising?$f"],
            'advertising-campaigns' => ['advertising-campaigns', 'GET', "/api/advertising/campaigns?$f&pageSize=3"],
            'advertising-ad-groups' => ['advertising-ad-groups', 'GET', "/api/advertising/ad-groups?$f&pageSize=3"],
            'advertising-targets' => ['advertising-targets', 'GET', "/api/advertising/targets?$f&pageSize=3"],
            'advertising-search-terms' => ['advertising-search-terms', 'GET', "/api/advertising/search-terms?$f&pageSize=3"],
            'products' => ['products', 'GET', "/api/products?$f&pageSize=3"],
            'product-detail' => ['product-detail', 'GET', "/api/products/{asin}?$f"],
            'product-note' => ['product-note', 'POST', '/api/products/{asin}/notes?client=wavesrx', ['body' => 'Captured note']],
            'inventory' => ['inventory', 'GET', "/api/inventory?$f"],
            'forecast' => ['forecast', 'GET', "/api/forecast?$f"],
            'profit' => ['profit', 'GET', "/api/profit?$f"],
            'launches' => ['launches', 'GET', "/api/launches?$f"],
            'launch-curve' => ['launch-curve', 'GET', "/api/launches/{launch}/curve?$f"],
            'alerts' => ['alerts', 'GET', "/api/alerts?$f&pageSize=3"],
            'alert-rules' => ['alert-rules', 'GET', '/api/alerts/rules'],
            'reviews-weekly' => ['reviews-weekly', 'GET', "/api/reviews/weekly?$f"],
            'ask' => ['ask', 'POST', "/api/ask?$f", ['question' => 'What were my top 5 products by sales?']],
            'ask-suggestions' => ['ask-suggestions', 'GET', '/api/ask/suggestions'],
            'workspace' => ['workspace', 'GET', '/api/workspace?client=wavesrx&marketplace=ALL'],
            'settings' => ['settings', 'GET', '/api/settings?client=wavesrx'],
        ];
    }

    #[DataProvider('endpoints')]
    public function test_real_response_has_the_mock_shape(string $fixture, string $method, string $url, array $body = []): void
    {
        if ($fixture === 'reviews-weekly') {
            // Give the review a comment with a reply so the comment shape is compared too
            $this->as($this->admin)->getJson('/api/reviews/weekly?client=wavesrx&from=2026-10-08&to=2026-10-21');
            $section = ReviewSection::query()->first();
            $c = ReviewComment::create(['review_section_id' => $section->id, 'user_id' => $this->admin->id, 'author_name' => 'Ada Admin', 'body' => 'Check this']);
            ReviewComment::create(['review_section_id' => $section->id, 'parent_id' => $c->id, 'author_name' => 'Ada Admin', 'body' => 'Done']);
            $this->as($this->admin)->patchJson('/api/reviews/weekly/US?client=wavesrx&from=2026-10-08&to=2026-10-21', ['narrativeHtml' => '<p>x</p>']);
        }

        $url = str_replace(['{asin}', '{launch}'], [$this->asin, $this->launchAsin], $url);
        $res = $this->as($this->admin)->json($method, $url, $body);
        $this->assertContains($res->status(), [200, 201], $res->getContent());

        $mock = json_decode(file_get_contents(base_path("tests/Fixtures/mock/$fixture.json")));
        $real = json_decode($res->getContent());
        $this->assertSameShape($mock, $real, $fixture);
    }

    public function test_login_has_the_mock_shape(): void
    {
        $real = json_decode($this->postJson('/api/auth/login', ['email' => 'ada@example.test', 'password' => self::PASSWORD, 'remember' => true])->assertOk()->getContent());
        $this->assertSameShape(json_decode(file_get_contents(base_path('tests/Fixtures/mock/login.json'))), $real, 'login');
    }

    private function type(mixed $v): string
    {
        return match (true) {
            is_int($v), is_float($v) => 'number',
            is_string($v) => 'string',
            is_bool($v) => 'boolean',
            is_array($v) => 'array',
            is_object($v) => 'object',
            default => 'null',
        };
    }

    private function assertSameShape(mixed $mock, mixed $real, string $path): void
    {
        if ($mock === null || $real === null) {
            return;
        }
        $this->assertSame($this->type($mock), $this->type($real), "Type differs at $path");

        if (is_array($mock)) {
            if ($mock && $real) {
                $this->assertSameShape($mock[0], $real[0], $path.'[0]');
            }

            return;
        }
        if (is_object($mock)) {
            $mk = array_keys(get_object_vars($mock));
            $rk = array_keys(get_object_vars($real));
            sort($mk);
            sort($rk);
            $this->assertSame($mk, $rk, "Keys differ at $path");
            foreach ($mk as $k) {
                $this->assertSameShape($mock->{$k}, $real->{$k}, "$path.$k");
            }
        }
    }
}
