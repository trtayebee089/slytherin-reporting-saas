<?php

namespace App\Services\Collaboration;

use App\Enums\Role;
use App\Enums\UserStatus;
use App\Models\Client;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Validation\ValidationException;

/**
 * Who can be assigned work. The contract identifies owners and assignees by display name, so
 * names are resolved here against the people who may actually work on the client.
 */
class TeamDirectory
{
    /** Active staff (not client viewers) who can access the client */
    public function assignable(Client $client): Builder
    {
        return User::query()
            ->where('status', UserStatus::Active)
            ->where('role', '!=', Role::ClientViewer)
            ->where(fn (Builder $q) => $q
                ->where('role', Role::Admin)
                ->orWhereHas('clients', fn (Builder $c) => $c->whereKey($client->id)))
            ->orderBy('name');
    }

    /** Resolve a display name to an assignable user, or fail validation */
    public function resolve(Client $client, string $name, string $field): User
    {
        $matches = $this->assignable($client)->where('name', $name)->limit(2)->get();
        if ($matches->count() !== 1) {
            throw ValidationException::withMessages([
                $field => $matches->isEmpty()
                    ? "“{$name}” is not a team member on this client."
                    : "More than one team member is called “{$name}”.",
            ]);
        }

        return $matches->first();
    }

    /**
     * GET /team/members: assignable staff across every client the requester can access.
     *
     * @return Collection<int, User>
     */
    public function membersFor(User $user): Collection
    {
        if (! $user->role->isStaff()) {
            return new Collection;
        }
        $clientIds = $user->accessibleClients()->pluck('id');

        return User::query()
            ->with('clients')
            ->where('status', UserStatus::Active)
            ->where('role', '!=', Role::ClientViewer)
            ->where(fn (Builder $q) => $q
                ->where('role', Role::Admin)
                ->orWhereHas('clients', fn (Builder $c) => $c->whereIn('clients.id', $clientIds)))
            ->orderBy('name')
            ->get();
    }

    /**
     * Members shown on a client's workspace (everyone with access, viewers included).
     *
     * @return Collection<int, User>
     */
    public function clientMembers(Client $client): Collection
    {
        return User::query()
            ->with('clients')
            ->where(fn (Builder $q) => $q
                ->where('role', Role::Admin)
                ->orWhereHas('clients', fn (Builder $c) => $c->whereKey($client->id)))
            ->orderBy('name')
            ->get();
    }
}
