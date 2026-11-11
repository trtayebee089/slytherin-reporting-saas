<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Enums\UserStatus;
use App\Models\User;

class AdminCommandsTest extends ApiTestCase
{
    public function test_create_admin_can_print_a_password_instead_of_emailing(): void
    {
        $this->artisan('app:create-admin', ['email' => 'Boss@Example.com', '--show-password' => true])
            ->expectsOutputToContain('Password:')
            ->assertSuccessful();

        $user = User::query()->where('email', 'boss@example.com')->firstOrFail();
        $this->assertSame(Role::Admin, $user->role);
        $this->assertSame(UserStatus::Active, $user->status);
        $this->assertNotNull($user->password);
    }

    public function test_set_password_activates_an_invited_user(): void
    {
        $this->artisan('app:create-admin', ['email' => 'invited@example.com'])->assertSuccessful();
        $this->artisan('app:set-password', ['email' => 'invited@example.com'])->assertSuccessful();
        $user = User::query()->where('email', 'invited@example.com')->firstOrFail();
        $this->assertSame(UserStatus::Active, $user->status);
        $this->assertNotNull($user->password);
    }

    public function test_set_password_refuses_unknown_users(): void
    {
        $this->artisan('app:set-password', ['email' => 'nobody@example.com'])->assertFailed();
    }
}
