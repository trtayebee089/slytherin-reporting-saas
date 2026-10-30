<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Enums\UserStatus;
use Illuminate\Support\Facades\Password;

/** Regression tests for the defects found in the 2026-10-29 audit (docs/audit-2026-10-29.md). */
class SecurityAuditTest extends ApiTestCase
{
    /** A-02: agency-wide alert rules can only be changed by admins (who see every client) */
    public function test_only_admins_change_agency_wide_alert_rules(): void
    {
        $client = $this->makeClient('acme');
        $rule = ['name' => 'X', 'metric' => 'tacos', 'condition' => 'above', 'threshold' => 0.2, 'marketplace' => 'ALL', 'channel' => 'email', 'severity' => 'low', 'enabled' => true];

        foreach ([Role::TeamLead, Role::Analyst, Role::ClientViewer] as $role) {
            $this->as($this->makeUser($role, [$client]))->putJson('/api/alerts/rules/rule_tacos', $rule)->assertForbidden();
        }
        $this->assertDatabaseHas('alert_rules', ['public_id' => 'rule_tacos', 'name' => 'TACoS above ceiling']);
        $this->as($this->makeUser(Role::Admin))->putJson('/api/alerts/rules/rule_tacos', $rule)->assertOk()->assertJsonPath('name', 'X');
        // Team leads and analysts still manage the alerts themselves
        $alert = $this->makeAlert($client);
        $this->as($this->makeUser(Role::Analyst, [$client]))->patchJson("/api/alerts/{$alert->id}?client=acme", ['read' => true])->assertOk();
    }

    /** A-03: a single IP cannot spray passwords across many emails */
    public function test_login_is_throttled_per_ip_across_emails(): void
    {
        for ($i = 0; $i < 30; $i++) {
            $this->postJson('/api/auth/login', ['email' => "user{$i}@example.test", 'password' => 'whatever-1'])->assertStatus(422);
        }
        $this->postJson('/api/auth/login', ['email' => 'user99@example.test', 'password' => 'whatever-1'])->assertStatus(429);
    }

    /** A-04: invitation links stay valid for 72 h; ordinary reset links still expire after 60 min */
    public function test_invitation_links_outlive_reset_links_but_only_for_invited_users(): void
    {
        $invited = $this->makeUser(Role::Analyst, status: UserStatus::Invited, attrs: ['email' => 'inv@example.test', 'password' => null]);
        $active = $this->makeUser(Role::Analyst, attrs: ['email' => 'act@example.test']);
        $inviteToken = Password::broker('invites')->createToken($invited);
        $resetToken = Password::broker()->createToken($active);

        $this->travel(3)->hours();
        $body = fn ($email, $token) => ['token' => $token, 'email' => $email, 'password' => 'Brand-new-pass-9', 'password_confirmation' => 'Brand-new-pass-9'];

        $this->postJson('/api/auth/reset-password', $body('act@example.test', $resetToken))->assertStatus(422);
        $this->postJson('/api/auth/reset-password', $body('inv@example.test', $inviteToken))->assertOk();
        $this->assertSame(UserStatus::Active, $invited->fresh()->status);

        $this->travel(70)->hours();
        $late = $this->makeUser(Role::Analyst, status: UserStatus::Invited, attrs: ['email' => 'late@example.test', 'password' => null]);
        $lateToken = Password::broker('invites')->createToken($late);
        $this->travel(73)->hours();
        $this->postJson('/api/auth/reset-password', $body('late@example.test', $lateToken))->assertStatus(422);
    }

    /** R-01: a comparison window before the first loaded day is unavailable, not a partial baseline */
    public function test_comparison_before_first_data_day_is_unavailable(): void
    {
        $client = $this->makeClient('acme', ['US']);
        $cat = $this->makeCatalog($client);
        // Data only starts on 2026-10-01; the previous window 09-24 → 10-07 is half missing
        foreach (['2026-10-01', '2026-10-05', '2026-10-10', '2026-10-20'] as $d) {
            $this->metric($cat['a'], 'US', $d);
        }
        $admin = $this->makeUser(Role::Admin);

        $res = $this->as($admin)->getJson('/api/overview'.$this->q('acme'))->assertOk();
        $res->assertJsonPath('period.comparison', null)
            ->assertJsonPath('kpis.sales.previous', null)
            ->assertJsonPath('kpis.sales.change', null)
            ->assertJsonPath('kpis.sales.value', 200);

        // A comparison fully inside the loaded data still works
        $ok = $this->as($admin)->getJson('/api/sales'.$this->q('acme', ['from' => '2026-10-15', 'to' => '2026-10-21']))->assertOk();
        $ok->assertJsonPath('period.comparison', ['from' => '2026-10-08', 'to' => '2026-10-14'])->assertJsonPath('kpis.sales.previous', 100);
    }
}
