<?php

namespace App\Http\Resources;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** AuthUser (GET /auth/me, POST /auth/login → user) */
class AuthUserResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        /** @var User $user */
        $user = $this->resource;

        return [
            'id' => (string) $user->id,
            'name' => $user->name,
            'email' => $user->email,
            'role' => $user->role->value,
            'avatarUrl' => $user->avatar_url,
            'clients' => $user->accessibleClients()->pluck('slug')->values()->all(),
            'preferences' => [
                'timezone' => $user->timezone,
                'defaultMarketplace' => $user->default_marketplace,
            ],
        ];
    }
}
