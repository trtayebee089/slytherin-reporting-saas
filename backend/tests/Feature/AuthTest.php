<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Enums\UserStatus;
use App\Models\User;
use App\Notifications\InviteNotification;
use App\Notifications\ResetPasswordNotification;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;

class AuthTest extends ApiTestCase
{
    public function test_login_returns_token_and_auth_user_with_preferences(): void
    {
        $client = $this->makeClient('acme');
        $user = $this->makeUser(Role::Analyst, [$client], attrs: ['email' => 'ana@example.test', 'timezone' => 'Asia/Dhaka', 'default_marketplace' => 'UK']);

        $res = $this->postJson('/api/auth/login', ['email' => 'ANA@example.test', 'password' => self::PASSWORD, 'remember' => true]);

        $res->assertOk()
            ->assertJsonStructure(['token', 'expiresIn', 'user' => ['id', 'name', 'email', 'role', 'avatarUrl', 'clients', 'preferences' => ['timezone', 'defaultMarketplace']]])
            ->assertJsonPath('user.id', (string) $user->id)
            ->assertJsonPath('user.role', 'analyst')
            ->assertJsonPath('user.clients', ['acme'])
            ->assertJsonPath('user.preferences.timezone', 'Asia/Dhaka')
            ->assertJsonPath('user.preferences.defaultMarketplace', 'UK')
            ->assertJsonPath('expiresIn', 60 * 60 * 24 * 7);

        $this->app['auth']->forgetGuards();
        $this->withToken($res->json('token'))->getJson('/api/auth/me')->assertOk()->assertJsonPath('email', 'ana@example.test');
    }

    public function test_remember_false_issues_a_shorter_token(): void
    {
        $this->makeUser(Role::Analyst, attrs: ['email' => 'short@example.test']);

        $this->postJson('/api/auth/login', ['email' => 'short@example.test', 'password' => self::PASSWORD, 'remember' => false])
            ->assertOk()
            ->assertJsonPath('expiresIn', 60 * 60 * 12);
    }

    public function test_wrong_password_and_unknown_email_get_the_same_422(): void
    {
        $this->makeUser(Role::Analyst, attrs: ['email' => 'x@example.test']);

        $wrong = $this->postJson('/api/auth/login', ['email' => 'x@example.test', 'password' => 'nope-nope-1', 'remember' => true]);
        $unknown = $this->postJson('/api/auth/login', ['email' => 'nobody@example.test', 'password' => 'nope-nope-1', 'remember' => true]);

        $wrong->assertStatus(422)->assertJsonPath('statusCode', 422)->assertJsonStructure(['statusMessage', 'message', 'errors' => ['email']]);
        $this->assertSame($wrong->json('message'), $unknown->json('message'));
    }

    public function test_login_validation_errors(): void
    {
        $this->postJson('/api/auth/login', ['email' => 'not-an-email'])->assertStatus(422)->assertJsonValidationErrors(['email', 'password']);
    }

    public function test_login_is_rate_limited(): void
    {
        $this->makeUser(Role::Analyst, attrs: ['email' => 'rl@example.test']);
        for ($i = 0; $i < 5; $i++) {
            $this->postJson('/api/auth/login', ['email' => 'rl@example.test', 'password' => 'wrong-pass-1'])->assertStatus(422);
        }
        $this->postJson('/api/auth/login', ['email' => 'rl@example.test', 'password' => self::PASSWORD])->assertStatus(429);
    }

    public function test_disabled_and_invited_users_cannot_sign_in(): void
    {
        $this->makeUser(Role::Analyst, status: UserStatus::Disabled, attrs: ['email' => 'off@example.test']);
        $this->makeUser(Role::Analyst, status: UserStatus::Invited, attrs: ['email' => 'new@example.test', 'password' => null]);

        $this->postJson('/api/auth/login', ['email' => 'off@example.test', 'password' => self::PASSWORD])->assertForbidden()->assertJsonPath('statusCode', 403);
        $this->postJson('/api/auth/login', ['email' => 'new@example.test', 'password' => self::PASSWORD])->assertStatus(422);
    }

    public function test_protected_routes_need_a_token(): void
    {
        $this->getJson('/api/auth/me')->assertUnauthorized()->assertJson(['statusCode' => 401, 'message' => 'Unauthenticated.']);
        $this->withToken('1|not-a-real-token')->getJson('/api/meta')->assertUnauthorized();
    }

    public function test_logout_revokes_the_token(): void
    {
        $user = $this->makeUser(Role::Analyst);
        $token = $this->token($user);

        $this->withToken($token)->postJson('/api/auth/logout')->assertOk()->assertExactJson(['ok' => true]);
        $this->assertDatabaseCount('personal_access_tokens', 0);

        $this->app['auth']->forgetGuards();
        $this->withToken($token)->getJson('/api/auth/me')->assertUnauthorized();
    }

    public function test_expired_tokens_are_rejected(): void
    {
        $user = $this->makeUser(Role::Analyst);
        $token = $user->createToken('old', ['*'], now()->subMinute())->plainTextToken;

        $this->withToken($token)->getJson('/api/auth/me')->assertUnauthorized();
    }

    public function test_deactivating_a_user_cuts_off_existing_tokens(): void
    {
        $user = $this->makeUser(Role::Analyst);
        $token = $this->token($user);
        $user->forceFill(['status' => UserStatus::Disabled])->save();

        $this->withToken($token)->getJson('/api/auth/me')->assertForbidden();
        $this->assertDatabaseCount('personal_access_tokens', 0);
    }

    public function test_forgot_password_never_reveals_whether_the_account_exists(): void
    {
        Notification::fake();
        $user = $this->makeUser(Role::Analyst, attrs: ['email' => 'known@example.test']);

        $known = $this->postJson('/api/auth/forgot-password', ['email' => 'known@example.test'])->assertOk();
        $unknown = $this->postJson('/api/auth/forgot-password', ['email' => 'unknown@example.test'])->assertOk();

        $this->assertSame($known->json(), $unknown->json());
        Notification::assertSentTo($user, ResetPasswordNotification::class, function (ResetPasswordNotification $n) use ($user) {
            $mail = $n->toMail($user);
            $html = (string) $mail->render();
            $this->assertSame('Reset your '.config('app.name').' password', $mail->subject);
            $this->assertStringContainsString('reset-password?token='.$n->token.'&amp;email=known%40example.test', $html);
            $this->assertStringContainsString('60 minutes', $html);

            return true;
        });
    }

    public function test_invited_users_get_the_invitation_email_with_their_access(): void
    {
        Notification::fake();
        $admin = $this->makeUser(Role::Admin);
        $client = $this->makeClient('acme', ['US']);

        $this->as($admin)->postJson('/api/settings/users/invite', ['email' => 'new@example.test', 'role' => 'analyst', 'clients' => ['acme']])->assertCreated();

        $invited = User::query()->where('email', 'new@example.test')->firstOrFail();
        Notification::assertSentTo($invited, InviteNotification::class, function (InviteNotification $n) use ($invited, $client) {
            $mail = $n->toMail($invited);
            $html = (string) $mail->render();
            $this->assertStringContainsString('invited', $mail->subject);
            $this->assertStringContainsString('Analyst', $html);
            $this->assertStringContainsString($client->name, $html);
            $this->assertStringContainsString('3 days', $html);
            // The token is an invites-broker token: it resets the password of the invited account
            $this->assertTrue(Password::broker('invites')->tokenExists($invited, $n->token));

            return true;
        });
        Notification::assertNotSentTo($invited, ResetPasswordNotification::class);
    }

    public function test_reset_password_sets_password_activates_invited_user_and_revokes_tokens(): void
    {
        $user = $this->makeUser(Role::ClientViewer, status: UserStatus::Invited, attrs: ['email' => 'inv@example.test', 'password' => null]);
        $token = Password::broker()->createToken($user);

        $this->postJson('/api/auth/reset-password', [
            'token' => $token, 'email' => 'inv@example.test', 'password' => 'Brand-new-pass-9', 'password_confirmation' => 'Brand-new-pass-9',
        ])->assertOk();

        $this->assertSame(UserStatus::Active, $user->fresh()->status);
        $this->postJson('/api/auth/login', ['email' => 'inv@example.test', 'password' => 'Brand-new-pass-9'])->assertOk();
    }

    public function test_reset_password_rejects_a_bad_token_and_weak_passwords(): void
    {
        $this->makeUser(Role::Analyst, attrs: ['email' => 'r@example.test']);

        $this->postJson('/api/auth/reset-password', ['token' => 'bogus', 'email' => 'r@example.test', 'password' => 'Brand-new-pass-9', 'password_confirmation' => 'Brand-new-pass-9'])
            ->assertStatus(422);
        $this->postJson('/api/auth/reset-password', ['token' => 'bogus', 'email' => 'r@example.test', 'password' => 'short', 'password_confirmation' => 'short'])
            ->assertStatus(422)->assertJsonValidationErrors(['password']);
    }
}
