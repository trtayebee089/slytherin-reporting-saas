<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\Client;
use App\Models\User;

/**
 * A user assigned to client A must never read or change client B's data, whatever they put in
 * the URL, the query string or the body.
 */
class TenantIsolationTest extends ApiTestCase
{
    private Client $a;

    private Client $b;

    private User $analystA;

    private array $catalogA;

    private array $catalogB;

    protected function setUp(): void
    {
        parent::setUp();
        $this->a = $this->makeClient('alpha');
        $this->b = $this->makeClient('beta');
        $this->analystA = $this->makeUser(Role::Analyst, [$this->a]);
        $this->catalogA = $this->makeCatalog($this->a, 'B0AAAA');
        $this->catalogB = $this->makeCatalog($this->b, 'B0BBBB');
        $this->metric($this->catalogA['a'], 'US', '2026-10-10', ['sales' => 111.00]);
        $this->metric($this->catalogB['a'], 'US', '2026-10-10', ['sales' => 999.00]);
    }

    public function test_other_clients_data_is_forbidden_on_every_client_parameter(): void
    {
        foreach (['/api/overview', '/api/sales', '/api/products', '/api/alerts', '/api/inventory', '/api/reviews/weekly', '/api/products/options', '/api/workspace', '/api/settings'] as $path) {
            $this->as($this->analystA)->getJson($path.$this->q('beta'))->assertForbidden()->assertJsonPath('statusCode', 403);
        }
        // Unknown client ids look exactly the same as forbidden ones
        $this->as($this->analystA)->getJson('/api/overview'.$this->q('does-not-exist'))->assertForbidden();
    }

    public function test_meta_and_me_only_list_assigned_clients(): void
    {
        $this->as($this->analystA)->getJson('/api/meta')->assertOk()->assertJsonCount(1, 'clients')->assertJsonPath('clients.0.id', 'alpha');
        $this->as($this->analystA)->getJson('/api/auth/me')->assertJsonPath('clients', ['alpha']);
    }

    public function test_asin_filter_cannot_pull_in_another_clients_product(): void
    {
        $res = $this->as($this->analystA)->getJson('/api/sales'.$this->q('alpha', ['asin' => $this->catalogB['a']->asin]))->assertOk();
        $this->assertSame(0, $res->json('kpis.sales.value'));
        $this->as($this->analystA)->getJson('/api/sales'.$this->q('alpha'))->assertJsonPath('kpis.sales.value', 111);
    }

    public function test_record_ids_from_another_client_are_not_found(): void
    {
        $alertB = $this->makeAlert($this->b);
        $taskB = $this->makeTask($this->b);

        // Own client in the query, other client's id in the path: not found, nothing changed
        $this->as($this->analystA)->patchJson("/api/alerts/{$alertB->id}?client=alpha", ['status' => 'resolved'])->assertNotFound();
        $this->as($this->analystA)->postJson('/api/alerts/bulk?client=alpha', ['ids' => [(string) $alertB->id], 'status' => 'resolved'])->assertOk()->assertExactJson([]);
        $this->as($this->analystA)->patchJson("/api/workspace/tasks/{$taskB->id}?client=alpha", ['status' => 'done'])->assertNotFound();
        $this->as($this->analystA)->getJson("/api/products/{$this->catalogB['a']->asin}".$this->q('alpha'))->assertNotFound();
        $this->as($this->analystA)->postJson("/api/products/{$this->catalogB['a']->asin}/notes?client=alpha", ['body' => 'sneaky'])->assertNotFound();
        $this->as($this->analystA)->getJson("/api/launches/{$this->catalogB['a']->asin}/curve".$this->q('alpha'))->assertNotFound();
        // Other client in the query: forbidden
        $this->as($this->analystA)->patchJson("/api/alerts/{$alertB->id}?client=beta", ['status' => 'resolved'])->assertForbidden();

        $this->assertSame('open', $alertB->fresh()->status);
        $this->assertSame('todo', $taskB->fresh()->status);
        $this->assertDatabaseCount('product_notes', 0);
    }

    public function test_assignees_must_belong_to_the_client(): void
    {
        $alertA = $this->makeAlert($this->a);
        $outsider = $this->makeUser(Role::Analyst, [$this->b], attrs: ['name' => 'Outsider Olga']);

        $this->as($this->analystA)->patchJson("/api/alerts/{$alertA->id}?client=alpha", ['owner' => $outsider->name])
            ->assertStatus(422)->assertJsonValidationErrors(['owner']);
        $this->assertNull($alertA->fresh()->owner_id);
    }

    public function test_goals_cannot_target_marketplaces_the_client_does_not_sell_in(): void
    {
        $lead = $this->makeUser(Role::TeamLead, [$this->a]);
        $this->as($lead)->putJson('/api/settings/goals?client=alpha', [
            ['marketplace' => 'AU', 'month' => '2026-11', 'salesTarget' => 1000, 'marginTarget' => 0.2, 'tacosCeiling' => 0.15, 'currency' => 'AUD'],
        ])->assertStatus(422);
    }

    public function test_team_lead_cannot_manage_users_of_other_clients_or_grant_them(): void
    {
        $lead = $this->makeUser(Role::TeamLead, [$this->a]);
        $userB = $this->makeUser(Role::Analyst, [$this->b]);

        $this->as($lead)->patchJson("/api/settings/users/{$userB->id}", ['role' => 'team_lead'])->assertForbidden();
        $this->as($lead)->postJson('/api/settings/users/invite', ['email' => 'x@example.test', 'role' => 'analyst', 'clients' => ['beta']])
            ->assertStatus(422)->assertJsonValidationErrors(['clients']);
        // Settings only lists users who share a client with the team lead
        $emails = collect($this->as($lead)->getJson('/api/settings?client=alpha')->json('users'))->pluck('email');
        $this->assertNotContains($userB->email, $emails);
    }
}
