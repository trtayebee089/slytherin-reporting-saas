<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Enums\UserStatus;
use App\Models\User;
use App\Notifications\InviteNotification;
use App\Notifications\ResetPasswordNotification;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;

/** Own account (profile, email, password) and admin user actions (delete, send reset). */
class AccountAndUserAdminTest extends ApiTestCase
{
    public function test_every_role_can_read_their_own_account(): void
    {
        $viewer = $this->makeUser(Role::ClientViewer, attrs: ['name' => 'Cleo', 'email' => 'cleo@example.test']);

        $this->as($viewer)->getJson('/api/account')->assertOk()
            ->assertJsonPath('profile.email', 'cleo@example.test')
            ->assertJsonStructure(['profile' => ['name', 'email', 'timezone', 'defaultMarketplace'], 'notifications']);
        $this->as($viewer)->getJson('/api/settings')->assertForbidden();
    }

    public function test_changing_password_needs_the_current_one_and_signs_out_other_devices(): void
    {
        $user = $this->makeUser(Role::Analyst, attrs: ['email' => 'pw@example.test', 'password' => 'Old-password-1']);
        $other = $user->createToken('other-device')->plainTextToken;
        $token = $this->postJson('/api/auth/login', ['email' => 'pw@example.test', 'password' => 'Old-password-1'])->assertOk()->json('token');

        $this->withToken($token)->putJson('/api/account/password', ['currentPassword' => 'wrong', 'password' => 'New-password-22', 'password_confirmation' => 'New-password-22'])
            ->assertStatus(422)->assertJsonValidationErrors(['currentPassword']);
        $this->withToken($token)->putJson('/api/account/password', ['currentPassword' => 'Old-password-1', 'password' => 'short', 'password_confirmation' => 'short'])
            ->assertStatus(422)->assertJsonValidationErrors(['password']);

        // Any 8+ character password is accepted: no upper/lowercase, number or symbol needed
        $this->withToken($token)->putJson('/api/account/password', ['currentPassword' => 'Old-password-1', 'password' => 'sunshine', 'password_confirmation' => 'sunshine'])
            ->assertOk();

        $this->assertTrue(Hash::check('sunshine', $user->fresh()->password));
        $this->assertSame(1, $user->tokens()->count(), 'only the current session remains');
        $this->app['auth']->forgetGuards();
        $this->withToken($other)->getJson('/api/auth/me')->assertUnauthorized();
    }

    public function test_changing_email_needs_the_current_password_and_a_free_address(): void
    {
        $this->makeUser(Role::Analyst, attrs: ['email' => 'taken@example.test']);
        $user = $this->makeUser(Role::ClientViewer, attrs: ['email' => 'me@example.test', 'password' => 'My-password-1']);

        $this->as($user)->putJson('/api/account/email', ['email' => 'new@example.test', 'currentPassword' => 'nope'])
            ->assertStatus(422)->assertJsonValidationErrors(['currentPassword']);
        $this->as($user)->putJson('/api/account/email', ['email' => 'taken@example.test', 'currentPassword' => 'My-password-1'])
            ->assertStatus(422)->assertJsonValidationErrors(['email']);

        $this->as($user)->putJson('/api/account/email', ['email' => 'New@Example.test', 'currentPassword' => 'My-password-1'])
            ->assertOk()->assertJsonPath('email', 'new@example.test');
        $this->postJson('/api/auth/login', ['email' => 'new@example.test', 'password' => 'My-password-1'])->assertOk();
    }

    public function test_admin_sends_a_reset_to_active_users_and_a_new_invitation_to_invited_users(): void
    {
        Notification::fake();
        $admin = $this->makeUser(Role::Admin);
        $active = $this->makeUser(Role::Analyst);
        $invited = $this->makeUser(Role::Analyst, status: UserStatus::Invited, attrs: ['password' => null]);
        $disabled = $this->makeUser(Role::Analyst, status: UserStatus::Disabled);

        $this->as($admin)->postJson("/api/settings/users/{$active->id}/send-reset")->assertOk()->assertJsonPath('kind', 'reset');
        Notification::assertSentTo($active, ResetPasswordNotification::class);

        $this->as($admin)->postJson("/api/settings/users/{$invited->id}/send-reset")->assertOk()->assertJsonPath('kind', 'invite');
        Notification::assertSentTo($invited, InviteNotification::class);

        $this->as($admin)->postJson("/api/settings/users/{$disabled->id}/send-reset")->assertStatus(422);
        $this->as($admin)->postJson("/api/settings/users/{$admin->id}/send-reset")->assertForbidden();
        $this->as($admin)->postJson('/api/settings/users/999999/send-reset')->assertNotFound();
    }

    public function test_admin_deletes_users_but_not_themselves_and_team_leads_cannot_delete_admins(): void
    {
        $admin = $this->makeUser(Role::Admin);
        $client = $this->makeClient('acme', ['US']);
        $lead = $this->makeUser(Role::TeamLead, [$client]);
        $otherAdmin = $this->makeUser(Role::Admin, [$client]);
        $analyst = $this->makeUser(Role::Analyst, [$client]);
        $analyst->createToken('t');

        $this->as($lead)->deleteJson("/api/settings/users/{$otherAdmin->id}")->assertForbidden();
        $this->as($admin)->deleteJson("/api/settings/users/{$admin->id}")->assertForbidden();
        $this->as(User::query()->find($analyst->id))->deleteJson("/api/settings/users/{$lead->id}")->assertForbidden();

        $this->as($lead)->deleteJson("/api/settings/users/{$analyst->id}")->assertOk();
        $this->assertDatabaseMissing('users', ['id' => $analyst->id]);
        $this->assertDatabaseMissing('personal_access_tokens', ['tokenable_id' => $analyst->id, 'tokenable_type' => User::class]);
        $this->assertDatabaseHas('audit_events', ['event' => 'user.deleted', 'subject_id' => $analyst->id]);
    }
}
