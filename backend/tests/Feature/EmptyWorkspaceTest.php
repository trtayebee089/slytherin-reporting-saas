<?php

namespace Tests\Feature;

use App\Enums\Role;

/** A fresh production install: one admin, no clients yet. */
class EmptyWorkspaceTest extends ApiTestCase
{
    public function test_settings_opens_without_any_client_so_the_first_one_can_be_added(): void
    {
        $admin = $this->makeUser(Role::Admin);

        // The panel still sends its default client slug, which does not exist yet
        $this->as($admin)->getJson('/api/settings?client=wavesrx')->assertOk()
            ->assertJsonPath('clients', [])
            ->assertJsonPath('connections', [])
            ->assertJsonPath('goals', [])
            ->assertJsonPath('profile.email', $admin->email);
        $this->as($admin)->getJson('/api/meta')->assertOk()->assertJsonPath('clients', []);

        $this->as($admin)->postJson('/api/settings/clients', [
            'name' => 'First Client', 'marketplaces' => ['US'], 'timezone' => 'America/New_York',
        ])->assertCreated();

        $slug = $this->as($admin)->getJson('/api/meta')->assertOk()->json('clients.0.id');
        $this->assertNotEmpty($slug);
        $this->as($admin)->getJson('/api/settings?client='.$slug)->assertOk()->assertJsonCount(1, 'clients');
        $this->as($admin)->getJson('/api/overview'.$this->q($slug))->assertOk();
    }

    public function test_once_clients_exist_settings_still_refuses_a_client_the_user_cannot_open(): void
    {
        $this->makeClient('acme');
        $this->makeClient('other');
        $analyst = $this->makeUser(Role::Analyst, [$this->makeClient('mine')]);

        $this->as($analyst)->getJson('/api/settings?client=acme')->assertForbidden();
        $this->as($analyst)->getJson('/api/settings?client=mine')->assertOk();
    }
}
