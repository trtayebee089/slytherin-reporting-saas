<?php

namespace App\Policies;

use App\Enums\Permission;
use App\Enums\Role;
use App\Models\User;

/**
 * User management rules (Settings › Users & roles). Ambiguities resolved here are documented in
 * docs/architecture.md:
 * - only admins may grant, revoke or modify the admin role;
 * - nobody changes their own role or status (no self-escalation, no self-lockout);
 * - team leads manage only people who share at least one of their clients.
 */
class UserPolicy
{
    public function manage(User $actor, User $target): bool
    {
        if (! $actor->hasPermission(Permission::SettingsUsers) || $actor->is($target)) {
            return false;
        }
        if ($actor->role === Role::Admin) {
            return true;
        }
        if ($target->role === Role::Admin) {
            return false;
        }

        return $target->clients()->whereIn('clients.id', $actor->clients()->select('clients.id'))->exists();
    }

    public function assignRole(User $actor, Role $role): bool
    {
        return $actor->hasPermission(Permission::SettingsUsers)
            && ($role !== Role::Admin || $actor->role === Role::Admin);
    }
}
