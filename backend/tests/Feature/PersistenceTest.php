<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\Client;
use App\Models\User;

/** Writes go to the database and come back on the next read. */
class PersistenceTest extends ApiTestCase
{
    private Client $client;

    private User $lead;

    protected function setUp(): void
    {
        parent::setUp();
        $this->client = $this->makeClient('acme', ['US', 'UK']);
        $this->lead = $this->makeUser(Role::TeamLead, [$this->client], attrs: ['name' => 'Lena Lead']);
    }

    public function test_alert_assign_snooze_resolve_and_bulk(): void
    {
        $a1 = $this->makeAlert($this->client, 'US', ['severity' => 'critical']);
        $a2 = $this->makeAlert($this->client, 'UK', ['severity' => 'low']);

        $this->as($this->lead)->patchJson("/api/alerts/{$a1->id}?client=acme", ['owner' => 'Lena Lead', 'read' => true])
            ->assertOk()->assertJsonPath('owner', 'Lena Lead')->assertJsonPath('read', true)->assertJsonPath('id', (string) $a1->id);
        $this->as($this->lead)->patchJson("/api/alerts/{$a1->id}?client=acme", ['status' => 'snoozed', 'snoozedUntil' => '2099-01-01'])
            ->assertOk()->assertJsonPath('status', 'snoozed')->assertJsonPath('snoozedUntil', '2099-01-01');

        $list = $this->as($this->lead)->getJson('/api/alerts'.$this->q('acme', ['status' => 'snoozed', 'owner' => 'Lena Lead']))->assertOk();
        $list->assertJsonPath('total', 1)->assertJsonPath('items.0.id', (string) $a1->id);
        $this->as($this->lead)->getJson('/api/alerts'.$this->q('acme', ['owner' => 'unassigned']))->assertJsonPath('total', 1)->assertJsonPath('unread', 1);

        $this->as($this->lead)->postJson('/api/alerts/bulk?client=acme', ['ids' => [(string) $a1->id, (string) $a2->id], 'status' => 'resolved'])
            ->assertOk()->assertJsonCount(2)->assertJsonPath('0.status', 'resolved')->assertJsonPath('0.snoozedUntil', null);
        $this->assertDatabaseHas('activity_logs', ['client_id' => $this->client->id, 'action' => 'resolved', 'target' => '2 alerts']);
    }

    public function test_expired_snoozes_reopen(): void
    {
        $a = $this->makeAlert($this->client, 'US', ['status' => 'snoozed', 'snoozed_until' => '2020-01-01']);
        $this->as($this->lead)->getJson('/api/alerts'.$this->q('acme'))->assertOk();
        $this->assertSame('open', $a->fresh()->status);
    }

    public function test_alert_rules_create_and_update(): void
    {
        $admin = $this->makeUser(Role::Admin);
        $rule = ['id' => 'rule_new', 'name' => 'Custom', 'metric' => 'acos', 'condition' => 'above', 'threshold' => 0.35, 'marketplace' => 'US', 'channel' => 'email', 'severity' => 'low', 'enabled' => true, 'lastTriggeredAt' => '2000-01-01T00:00:00Z'];
        $this->as($admin)->putJson('/api/alerts/rules/rule_new', $rule)->assertOk()->assertJsonPath('lastTriggeredAt', null)->assertJsonPath('threshold', 0.35);
        $this->as($admin)->putJson('/api/alerts/rules/rule_new', ['enabled' => false] + $rule)->assertOk()->assertJsonPath('enabled', false);
        $this->assertSame(1, collect($this->as($this->lead)->getJson('/api/alerts/rules')->json())->where('id', 'rule_new')->count());
    }

    public function test_task_moves_with_fractional_order_and_assignee_by_name(): void
    {
        $t = $this->makeTask($this->client);
        $this->as($this->lead)->patchJson("/api/workspace/tasks/{$t->id}?client=acme", ['status' => 'in_progress', 'order' => 2.5, 'assignee' => 'Lena Lead'])
            ->assertOk()->assertJsonPath('status', 'in_progress')->assertJsonPath('order', 2.5)->assertJsonPath('assignee', 'Lena Lead');

        $ws = $this->as($this->lead)->getJson('/api/workspace?client=acme&marketplace=ALL')->assertOk();
        $ws->assertJsonPath('tasks.0.order', 2.5)->assertJsonPath('activity.0.action', 'moved');
        $this->as($this->lead)->patchJson("/api/workspace/tasks/{$t->id}?client=acme", ['assignee' => 'Nobody Here'])->assertStatus(422);
    }

    public function test_marketplace_note_upsert(): void
    {
        $this->as($this->lead)->putJson('/api/workspace/notes/us?client=acme', ['body' => 'First'])->assertOk()->assertJsonPath('marketplace', 'US')->assertJsonPath('updatedBy', 'Lena Lead');
        $this->as($this->lead)->putJson('/api/workspace/notes/US?client=acme', ['body' => 'Second'])->assertOk()->assertJsonPath('body', 'Second');
        $this->assertDatabaseCount('marketplace_notes', 1);
        $this->as($this->lead)->putJson('/api/workspace/notes/AU?client=acme', ['body' => 'x'])->assertNotFound();
    }

    public function test_product_notes_persist_and_show_on_the_product(): void
    {
        $cat = $this->makeCatalog($this->client);
        $this->as($this->lead)->postJson("/api/products/{$cat['a']->asin}/notes?client=acme", ['body' => '  Coupon live  '])
            ->assertCreated()->assertJsonPath('body', 'Coupon live')->assertJsonPath('author', 'Lena Lead')->assertJsonStructure(['id', 'author', 'body', 'createdAt']);
        $this->as($this->lead)->getJson("/api/products/{$cat['a']->asin}".$this->q('acme'))->assertJsonPath('notes.0.body', 'Coupon live');
    }

    public function test_review_edit_is_sanitized_versioned_and_approval_locks(): void
    {
        $q = $this->q('acme', ['marketplace' => 'US']);
        $doc = $this->as($this->lead)->getJson('/api/reviews/weekly'.$q)->assertOk();
        $doc->assertJsonPath('sections.0.status', 'draft')->assertJsonPath('sections.0.updatedBy', 'System draft');

        $html = '<p onclick="steal()">Hi <b>there</b><script>alert(1)</script> <a href="javascript:x">bad</a> <a href="https://ok.example">ok</a></p><img src=x onerror=1>';
        $this->as($this->lead)->patchJson('/api/reviews/weekly/US'.$q, ['narrativeHtml' => $html])
            ->assertOk()
            ->assertJsonPath('narrativeHtml', '<p>Hi <strong>there</strong> <a>bad</a> <a href="https://ok.example" target="_blank" rel="noopener noreferrer">ok</a></p>')
            ->assertJsonPath('updatedBy', 'Lena Lead');

        $this->as($this->lead)->patchJson('/api/reviews/weekly/US'.$q, ['status' => 'approved'])->assertOk()->assertJsonPath('approvedBy', 'Lena Lead');
        // Approved sections are locked for edits until moved back
        $this->as($this->lead)->patchJson('/api/reviews/weekly/US'.$q, ['narrativeHtml' => '<p>late</p>'])->assertForbidden();

        $versions = $this->as($this->lead)->getJson('/api/reviews/weekly'.$q)->json('versions');
        $this->assertSame(['v2', 'v1'], array_column($versions, 'label'));
        $this->assertSame('Status set to approved', $versions[0]['summary']);
        // The overview checklist now reports the US section as ready
        $this->as($this->lead)->getJson('/api/overview'.$q)->assertJsonPath('checklist.0.status', 'ready');
    }

    public function test_monthly_review_always_covers_a_whole_month(): void
    {
        $cat = $this->makeCatalog($this->client);
        $this->metric($cat['a'], 'US', self::END);
        $this->as($this->lead)->getJson('/api/reviews/monthly'.$this->q('acme'))
            ->assertOk()->assertJsonPath('period.current', ['from' => '2026-09-01', 'to' => '2026-09-30']);
    }

    public function test_goals_replace_the_clients_list(): void
    {
        $goals = [
            ['marketplace' => 'US', 'month' => '2026-11', 'salesTarget' => 12345.67, 'marginTarget' => 0.22, 'tacosCeiling' => 0.165, 'currency' => 'USD'],
            ['marketplace' => 'UK', 'month' => '2026-11', 'salesTarget' => 5000, 'marginTarget' => 0.2, 'tacosCeiling' => 0.15, 'currency' => 'GBP'],
        ];
        $this->as($this->lead)->putJson('/api/settings/goals?client=acme', $goals)->assertOk()->assertJsonCount(2)->assertJsonPath('0.salesTarget', 12345.67);
        $this->as($this->lead)->putJson('/api/settings/goals?client=acme', [$goals[1]])->assertOk()->assertJsonCount(1)->assertJsonPath('0.currency', 'GBP');
        $this->assertDatabaseCount('monthly_goals', 1);
    }

    public function test_profile_and_preferences_flow_into_auth_me(): void
    {
        $viewer = $this->makeUser(Role::ClientViewer, [$this->client], attrs: ['email' => 'v@example.test']);
        $this->as($viewer)->putJson('/api/settings/profile', ['name' => 'Vera', 'timezone' => 'America/Toronto', 'defaultMarketplace' => 'UK', 'email' => 'hacked@example.test'])
            ->assertOk()->assertExactJson(['name' => 'Vera', 'email' => 'v@example.test', 'timezone' => 'America/Toronto', 'avatarUrl' => null, 'defaultMarketplace' => 'UK']);
        $this->as($viewer)->getJson('/api/auth/me')->assertJsonPath('preferences', ['timezone' => 'America/Toronto', 'defaultMarketplace' => 'UK']);

        $prefs = ['channels' => ['email' => false, 'slack' => true, 'clickup' => false], 'digest' => 'weekly', 'events' => ['critical_alerts' => true, 'review_ready' => false, 'review_approved' => true, 'sync_errors' => false, 'mentions' => true]];
        $this->as($viewer)->putJson('/api/settings/notifications', $prefs)->assertOk()->assertExactJson($prefs);
        $this->assertSame($prefs, $viewer->fresh()->notificationPrefs());
    }
}
