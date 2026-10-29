<?php

namespace App\Services\Collaboration;

use App\Models\ActivityLog;
use App\Models\Client;
use App\Models\User;

/** Writes the team workspace activity feed. */
class ActivityLogger
{
    public function log(Client $client, ?User $user, string $action, string $target, string $icon): void
    {
        ActivityLog::create([
            'client_id' => $client->id,
            'user_id' => $user?->id,
            'actor_name' => $user ? ($user->name ?: $user->email) : 'System',
            'action' => $action,
            'target' => mb_substr($target, 0, 250),
            'icon' => $icon,
            'created_at' => now(),
        ]);
    }
}
