<?php

namespace App\Support\Tenancy;

use App\Models\Client;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;

/**
 * Resolves the `client` parameter of a request to a Client the user may access.
 *
 * Unknown and inaccessible clients produce the same 403, so a user cannot probe which client
 * ids exist. This is the single entry point every client-scoped endpoint goes through.
 */
class ClientAccess
{
    public function resolve(User $user, ?string $slug): Client
    {
        $client = $slug ? Client::query()->with('marketplaces')->where('slug', $slug)->first() : null;

        if (! $client || ! $user->canAccessClient($client)) {
            throw new AuthorizationException('You do not have access to this client.');
        }

        return $client;
    }
}
