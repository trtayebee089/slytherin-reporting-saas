<?php

namespace App\Http\Resources;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** UserProfile */
class UserProfileResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        /** @var User $user */
        $user = $this->resource;

        return [
            'name' => $user->name,
            'email' => $user->email,
            'timezone' => $user->timezone,
            'avatarUrl' => $user->avatar_url,
            'defaultMarketplace' => $user->default_marketplace,
        ];
    }
}
