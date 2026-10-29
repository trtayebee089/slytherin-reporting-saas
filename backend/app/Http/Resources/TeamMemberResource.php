<?php

namespace App\Http\Resources;

use App\Enums\Role;
use App\Models\Client;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** TeamMember */
class TeamMemberResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        /** @var User $user */
        $user = $this->resource;
        $clients = $user->role === Role::Admin
            ? Client::query()->orderBy('name')->pluck('slug')
            : $user->clients->sortBy('name')->pluck('slug');

        return [
            'id' => (string) $user->id,
            'name' => $user->name,
            'email' => $user->email,
            'role' => $user->role->value,
            'status' => $user->status->value,
            'clients' => $clients->values()->all(),
            'lastActiveAt' => $user->last_active_at?->toIso8601ZuluString(),
        ];
    }
}
