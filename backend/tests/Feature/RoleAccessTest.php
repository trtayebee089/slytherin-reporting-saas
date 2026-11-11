<?php

namespace Tests\Feature;

use App\Enums\Role;
use PHPUnit\Framework\Attributes\DataProvider;

/** Server-side role enforcement (the UI hiding a page is not authorization). */
class RoleAccessTest extends ApiTestCase
{
    public static function matrix(): array
    {
        // [method, path, expected status per role: admin, team_lead, analyst, client_viewer]
        return [
            'overview' => ['GET', '/api/overview', [200, 200, 200, 200]],
            'profit' => ['GET', '/api/profit', [200, 200, 200, 403]],
            'workspace' => ['GET', '/api/workspace', [200, 200, 200, 403]],
            'settings' => ['GET', '/api/settings', [200, 200, 200, 403]],
            'inventory' => ['GET', '/api/inventory', [200, 200, 200, 200]],
            'alert rules (read)' => ['GET', '/api/alerts/rules', [200, 200, 200, 200]],
        ];
    }

    #[DataProvider('matrix')]
    public function test_role_matrix(string $method, string $path, array $expected): void
    {
        $client = $this->makeClient('acme');
        foreach ([Role::Admin, Role::TeamLead, Role::Analyst, Role::ClientViewer] as $i => $role) {
            $user = $this->makeUser($role, [$client]);
            $this->as($user)->json($method, $path.$this->q('acme'))->assertStatus($expected[$i]);
        }
    }

    public function test_client_viewer_cannot_change_anything(): void
    {
        $client = $this->makeClient('acme');
        $viewer = $this->makeUser(Role::ClientViewer, [$client]);
        $alert = $this->makeAlert($client);
        $catalog = $this->makeCatalog($client);

        $this->as($viewer)->patchJson("/api/alerts/{$alert->id}?client=acme", ['status' => 'resolved'])->assertForbidden();
        $this->as($viewer)->postJson('/api/alerts/bulk?client=acme', ['ids' => [(string) $alert->id], 'read' => true])->assertForbidden();
        $this->as($viewer)->postJson("/api/products/{$catalog['a']->asin}/notes?client=acme", ['body' => 'hi'])->assertForbidden();
        $this->as($viewer)->patchJson('/api/reviews/weekly/US'.$this->q('acme'), ['narrativeHtml' => '<p>x</p>'])->assertForbidden();
        $this->as($viewer)->getJson('/api/team/members')->assertOk()->assertExactJson([]);
        $this->assertSame('open', $alert->fresh()->status);
    }

    public function test_analyst_limits(): void
    {
        $client = $this->makeClient('acme');
        $analyst = $this->makeUser(Role::Analyst, [$client]);

        $this->as($analyst)->putJson('/api/settings/goals?client=acme', [])->assertForbidden();
        $this->as($analyst)->postJson('/api/settings/users/invite', ['email' => 'n@example.test', 'role' => 'analyst', 'clients' => ['acme']])->assertForbidden();
        $this->as($analyst)->postJson('/api/settings/clients', ['name' => 'New', 'marketplaces' => ['US'], 'timezone' => 'UTC'])->assertForbidden();
        // Can edit a review, cannot approve it
        $this->as($analyst)->patchJson('/api/reviews/weekly/US'.$this->q('acme'), ['narrativeHtml' => '<p>Edited</p>', 'status' => 'in_review'])->assertOk();
        $this->as($analyst)->patchJson('/api/reviews/weekly/US'.$this->q('acme'), ['status' => 'approved'])->assertForbidden();
        // Settings for analysts never include the user list
        $this->as($analyst)->getJson('/api/settings?client=acme')->assertOk()->assertJsonPath('users', []);
    }

    public function test_team_lead_limits(): void
    {
        $client = $this->makeClient('acme');
        $lead = $this->makeUser(Role::TeamLead, [$client]);
        $admin = $this->makeUser(Role::Admin);
        $analyst = $this->makeUser(Role::Analyst, [$client]);

        $this->as($lead)->postJson('/api/settings/clients', ['name' => 'New', 'marketplaces' => ['US'], 'timezone' => 'UTC'])->assertForbidden();
        $this->as($lead)->patchJson("/api/settings/users/{$admin->id}", ['role' => 'analyst'])->assertForbidden();
        $this->as($lead)->patchJson("/api/settings/users/{$analyst->id}", ['role' => 'admin'])->assertForbidden();
        $this->as($lead)->postJson('/api/settings/users/invite', ['email' => 'boss@example.test', 'role' => 'admin', 'clients' => []])->assertForbidden();
        $this->as($lead)->patchJson("/api/settings/users/{$lead->id}", ['role' => 'admin'])->assertForbidden();
        // Allowed: promote an analyst on a shared client to team lead, and approve reviews
        $this->as($lead)->patchJson("/api/settings/users/{$analyst->id}", ['role' => 'team_lead'])->assertOk()->assertJsonPath('role', 'team_lead');
        $this->as($lead)->patchJson('/api/reviews/weekly/US'.$this->q('acme'), ['status' => 'approved'])->assertOk()->assertJsonPath('status', 'approved');
    }

    public function test_admin_records_seller_ids_per_client_marketplace(): void
    {
        $admin = $this->makeUser(Role::Admin);
        $lead = $this->makeUser(Role::TeamLead);
        $this->as($admin)->postJson('/api/settings/clients', ['name' => 'Waves RX', 'marketplaces' => ['US', 'UK'], 'timezone' => 'America/New_York', 'sellerIds' => ['US' => ' a1b2c3d4e5f6g7 ', 'UK' => '']])
            ->assertCreated()->assertJsonPath('sellerIds', ['US' => 'A1B2C3D4E5F6G7', 'UK' => null]);
        // Only for marketplaces the client sells in, and only Amazon-shaped IDs
        $this->as($admin)->postJson('/api/settings/clients', ['name' => 'Other', 'marketplaces' => ['US'], 'timezone' => 'UTC', 'sellerIds' => ['UK' => 'A1B2C3D4E5F6G7']])
            ->assertStatus(422)->assertJsonValidationErrors(['sellerIds']);

        $this->as($admin)->patchJson('/api/settings/clients/wavesrx', ['sellerIds' => ['UK' => 'A9Z8Y7X6W5V4U3']])
            ->assertOk()->assertJsonPath('sellerIds', ['US' => 'A1B2C3D4E5F6G7', 'UK' => 'A9Z8Y7X6W5V4U3']);
        $this->as($admin)->patchJson('/api/settings/clients/wavesrx', ['sellerIds' => ['US' => null]])
            ->assertOk()->assertJsonPath('sellerIds.US', null)->assertJsonPath('name', 'Waves RX');
        $this->as($admin)->patchJson('/api/settings/clients/wavesrx', ['sellerIds' => ['US' => 'not-an-id']])
            ->assertStatus(422)->assertJsonValidationErrors(['sellerIds.US']);
        $this->as($admin)->patchJson('/api/settings/clients/wavesrx', ['sellerIds' => ['CA' => 'A1B2C3D4E5F6G7']])
            ->assertStatus(422)->assertJsonValidationErrors(['sellerIds.CA']);
        $this->as($admin)->patchJson('/api/settings/clients/nobody', ['name' => 'X Y'])->assertNotFound();

        // Marketplaces can be added when editing, with their seller ID in the same request
        $this->as($admin)->patchJson('/api/settings/clients/wavesrx', ['addMarketplaces' => ['CA', 'US'], 'sellerIds' => ['CA' => 'A1B2C3D4E5F6G7']])
            ->assertOk()->assertJsonPath('marketplaces', ['US', 'UK', 'CA'])->assertJsonPath('sellerIds.CA', 'A1B2C3D4E5F6G7');
        $this->as($admin)->patchJson('/api/settings/clients/wavesrx', ['addMarketplaces' => ['XX']])
            ->assertStatus(422)->assertJsonValidationErrors(['addMarketplaces.0']);
        $this->as($lead)->patchJson('/api/settings/clients/wavesrx', ['addMarketplaces' => ['AU']])->assertForbidden();

        // Deleting needs the client's name typed back, and removes its imported data too
        $other = $this->as($admin)->postJson('/api/settings/clients', ['name' => 'Gone Soon', 'marketplaces' => ['US'], 'timezone' => 'UTC'])->assertCreated()->json('id');
        $this->as($lead)->deleteJson("/api/settings/clients/$other", ['confirm' => 'Gone Soon'])->assertForbidden();
        $this->as($admin)->deleteJson("/api/settings/clients/$other", ['confirm' => 'gone soon'])->assertStatus(422)->assertJsonValidationErrors(['confirm']);
        $this->as($admin)->deleteJson("/api/settings/clients/$other", ['confirm' => 'Gone Soon'])->assertOk();
        $this->assertDatabaseMissing('clients', ['slug' => $other]);
        $this->assertDatabaseHas('audit_events', ['event' => 'client.deleted', 'client_id' => null]);
        $this->as($admin)->deleteJson("/api/settings/clients/$other", ['confirm' => 'Gone Soon'])->assertNotFound();

        // Seller IDs show wherever the client does; only admins change them
        $this->as($admin)->getJson('/api/meta')->assertOk()->assertJsonPath('clients.0.sellerIds.UK', 'A9Z8Y7X6W5V4U3');
        $this->as($lead)->patchJson('/api/settings/clients/wavesrx', ['sellerIds' => ['US' => 'A1B2C3D4E5F6G7']])->assertForbidden();
    }

    public function test_admin_manages_users_and_clients(): void
    {
        $admin = $this->makeUser(Role::Admin);
        $res = $this->as($admin)->postJson('/api/settings/clients', ['name' => 'Nova Labs', 'marketplaces' => ['US', 'CA'], 'timezone' => 'America/Toronto'])
            ->assertCreated()
            ->assertExactJson(['id' => 'novalabs', 'name' => 'Nova Labs', 'marketplaces' => ['US', 'CA'], 'timezone' => 'America/Toronto', 'sellerIds' => ['US' => null, 'CA' => null]]);

        $invited = $this->as($admin)->postJson('/api/settings/users/invite', ['email' => 'Viewer@Example.test', 'role' => 'client_viewer', 'clients' => [$res->json('id')]])
            ->assertCreated()
            ->assertJsonPath('status', 'invited')
            ->assertJsonPath('email', 'viewer@example.test')
            ->assertJsonPath('clients', ['novalabs']);

        // Deactivate and reactivate (status is a backwards-compatible extension of PATCH)
        $this->as($admin)->patchJson('/api/settings/users/'.$invited->json('id'), ['status' => 'disabled'])->assertOk()->assertJsonPath('status', 'disabled');
        $this->as($admin)->patchJson("/api/settings/users/{$admin->id}", ['status' => 'disabled'])->assertForbidden();
        $this->as($admin)->postJson('/api/settings/users/invite', ['email' => 'viewer@example.test', 'role' => 'analyst', 'clients' => ['novalabs']])
            ->assertStatus(422)->assertJsonValidationErrors(['email']);
    }

    public function test_connections_reconnect_is_explicitly_not_implemented(): void
    {
        $admin = $this->makeUser(Role::Admin);
        $this->as($admin)->postJson('/api/settings/connections/amazon_ads/reconnect')->assertStatus(501)->assertJsonPath('statusCode', 501);
        $this->as($admin)->postJson('/api/settings/connections/nope/reconnect')->assertNotFound();
    }
}
