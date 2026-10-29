<?php

namespace Tests\Support;

use App\Enums\Role;
use App\Enums\UserStatus;
use App\Models\Alert;
use App\Models\Client;
use App\Models\Product;
use App\Models\User;
use App\Models\WorkspaceTask;
use Database\Seeders\AlertRuleSeeder;
use Database\Seeders\MarketplaceSeeder;
use Illuminate\Support\Facades\DB;

/**
 * Small, exact fixture data for tests (not the demo seeder). Every number is chosen by hand so
 * assertions can check exact totals.
 */
trait Fixtures
{
    public const PASSWORD = 'Test-password-123';

    /** The last data day used by fixtures (a Wednesday, so bi-week presets end on it) */
    public const END = '2026-10-21';

    protected function seedReference(): void
    {
        $this->seed([MarketplaceSeeder::class, AlertRuleSeeder::class]);
    }

    protected function makeClient(string $slug, array $marketplaces = ['US', 'UK']): Client
    {
        $client = Client::create(['slug' => $slug, 'name' => ucfirst($slug).' Co', 'timezone' => 'America/New_York']);
        foreach ($marketplaces as $mp) {
            $client->marketplaces()->create(['marketplace' => $mp]);
        }

        return $client->load('marketplaces');
    }

    protected function makeUser(Role $role, array $clients = [], UserStatus $status = UserStatus::Active, array $attrs = []): User
    {
        $user = User::create(array_merge([
            'name' => ucfirst($role->value).' '.uniqid(),
            'email' => uniqid($role->value).'@example.test',
            'password' => self::PASSWORD,
            'role' => $role,
            'status' => $status,
            'timezone' => 'Europe/Berlin',
            'default_marketplace' => 'US',
        ], $attrs));
        $user->clients()->sync(array_map(fn (Client $c) => $c->id, $clients));

        return $user;
    }

    /** A parent with two children plus one standalone product, listed in the given marketplaces */
    protected function makeCatalog(Client $client, string $prefix = 'B0TEST', array $marketplaces = ['US']): array
    {
        $parent = Product::create(['client_id' => $client->id, 'asin' => $prefix.'P001', 'is_parent' => true, 'title' => 'Parent '.$prefix, 'category' => 'resin']);
        $a = Product::create(['client_id' => $client->id, 'asin' => $prefix.'A001', 'parent_asin' => $parent->asin, 'title' => 'Child A '.$prefix, 'short_title' => 'Child A', 'sku' => 'SKU-A', 'category' => 'resin', 'launch_date' => '2024-01-01', 'rating' => 4.5, 'review_count' => 100, 'brand' => 'Brand']);
        $b = Product::create(['client_id' => $client->id, 'asin' => $prefix.'B001', 'parent_asin' => $parent->asin, 'title' => 'Child B '.$prefix, 'short_title' => 'Child B', 'sku' => 'SKU-B', 'category' => 'resin', 'launch_date' => '2024-01-01', 'rating' => 4.1, 'review_count' => 50, 'brand' => 'Brand']);
        $s = Product::create(['client_id' => $client->id, 'asin' => $prefix.'S001', 'title' => 'Standalone '.$prefix, 'short_title' => 'Standalone', 'sku' => 'SKU-S', 'category' => 'tool', 'launch_date' => '2024-01-01', 'rating' => 4.8, 'review_count' => 10, 'brand' => 'Brand']);
        foreach ([$a, $b, $s] as $p) {
            foreach ($marketplaces as $mp) {
                $p->marketplaces()->create(['marketplace' => $mp, 'price' => 10.00, 'bsr' => 1234]);
            }
        }

        return ['parent' => $parent, 'a' => $a, 'b' => $b, 's' => $s];
    }

    /** One metrics row; money in the marketplace's local currency */
    protected function metric(Product $p, string $mp, string $date, array $values = []): void
    {
        DB::table('daily_product_metrics')->insert(array_merge([
            'client_id' => $p->client_id, 'product_id' => $p->id, 'marketplace' => $mp, 'date' => $date,
            'units' => 10, 'orders' => 9, 'sessions' => 100, 'buy_box_pct' => 0.95,
            'sales' => 100.00, 'ad_spend' => 10.00, 'ad_sales' => 30.00, 'ad_orders' => 3, 'clicks' => 20, 'impressions' => 4000,
            'sp_spend' => 7.00, 'sb_spend' => 2.00, 'sd_spend' => 1.00, 'sp_sales' => 21.00, 'sb_sales' => 6.00, 'sd_sales' => 3.00,
            'referral_fees' => 15.00, 'fba_fees' => 20.00, 'storage_fees' => 1.00, 'refunds' => 2.00, 'cogs' => 25.00,
            'created_at' => now(), 'updated_at' => now(),
        ], $values));
    }

    protected function makeAlert(Client $client, string $mp = 'US', array $attrs = []): Alert
    {
        return Alert::create(array_merge([
            'client_id' => $client->id, 'marketplace' => $mp, 'fingerprint' => uniqid('fp', true),
            'severity' => 'high', 'source' => 'Sales', 'title' => 'Test alert '.uniqid(), 'description' => 'Something happened',
            'status' => 'open', 'is_read' => false,
        ], $attrs));
    }

    protected function makeTask(Client $client, array $attrs = []): WorkspaceTask
    {
        return WorkspaceTask::create(array_merge([
            'client_id' => $client->id, 'marketplace' => 'US', 'title' => 'Task '.uniqid(), 'status' => 'todo',
            'due_date' => self::END, 'priority' => 'normal', 'tags' => ['ads'], 'sort_order' => 1,
        ], $attrs));
    }

    protected function token(User $user): string
    {
        return $user->createToken('test', ['*'], now()->addHour())->plainTextToken;
    }

    /** Default report filters for the fixture period (a whole Thu→Wed bi-week ending on END) */
    protected function q(string $client, array $extra = []): string
    {
        return '?'.http_build_query(array_merge([
            'client' => $client, 'marketplace' => 'ALL', 'from' => '2026-10-08', 'to' => self::END, 'compare' => 'previous',
        ], $extra));
    }
}
