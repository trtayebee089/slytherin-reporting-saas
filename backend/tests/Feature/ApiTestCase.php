<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\Fixtures;
use Tests\TestCase;

abstract class ApiTestCase extends TestCase
{
    use Fixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedReference();
    }

    /** Authenticate the next requests with a real Sanctum bearer token for $user */
    protected function as(User $user): static
    {
        // The Sanctum guard caches the user per application instance, and per-request caches
        // (scoped singletons) would otherwise leak from one test request into the next
        $this->app['auth']->forgetGuards();
        $this->app->forgetScopedInstances();

        return $this->withToken($this->token($user))->withHeader('Accept', 'application/json');
    }
}
