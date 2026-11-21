<?php

namespace App\Services;

use App\Enums\Marketplace;
use App\Enums\Permission;
use App\Enums\Role;
use App\Enums\UserStatus;
use App\Http\Resources\ClientResource;
use App\Http\Resources\TeamMemberResource;
use App\Http\Resources\UserProfileResource;
use App\Models\Client;
use App\Models\DataConnection;
use App\Models\MonthlyGoal;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use App\Services\DataFeeder\AuditLogger;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class SettingsService
{
    public const CONNECTIONS = [
        'amazon_sp_api' => ['Amazon SP-API', 'Orders, inventory, fees and catalog data'],
        'amazon_ads' => ['Amazon Ads', 'Sponsored Products, Brands and Display reports'],
        'clickup' => ['ClickUp', 'Review tasks and team workflow'],
        'google_sheets' => ['Google Sheets', 'COGS and goals import'],
        'meta_ads' => ['Meta Ads', 'Daily Meta spend, purchases and clicks for the Shopify report'],
    ];

    /** GET /settings → SettingsResponse */
    public function get(?Client $client, User $user): array
    {
        return [
            'profile' => (new UserProfileResource($user))->resolve(),
            'users' => TeamMemberResource::collection($this->manageableUsers($user))->resolve(),
            'clients' => ClientResource::collection($user->accessibleClientList())->resolve(),
            'connections' => $client ? $this->connections($client) : [],
            'goals' => $client ? $this->goals($client) : [],
            'notifications' => $user->notificationPrefs(),
        ];
    }

    /** Users the requester may see in Settings › Users (none without settings.users) */
    public function manageableUsers(User $user)
    {
        if (! $user->hasPermission(Permission::SettingsUsers)) {
            return collect();
        }
        $query = User::query()->with('clients')->orderByRaw("FIELD(status, 'active', 'invited', 'disabled')")->orderBy('name');
        if ($user->role !== Role::Admin) {
            $clientIds = $user->clients()->pluck('clients.id');
            $query->where(fn ($q) => $q->whereKey($user->id)->orWhereHas('clients', fn ($c) => $c->whereIn('clients.id', $clientIds)));
        }

        return $query->get();
    }

    public function connections(Client $client): array
    {
        $rows = DataConnection::query()->where('client_id', $client->id)->get()->keyBy('provider');

        return array_values(array_map(function ($provider) use ($rows) {
            [$name, $description] = self::CONNECTIONS[$provider];
            $c = $rows[$provider] ?? null;

            return [
                'id' => $provider,
                'name' => $name,
                'description' => $description,
                'status' => $c->status ?? 'not_connected',
                'lastSyncAt' => $c?->last_sync_at?->toIso8601ZuluString(),
                'detail' => $c?->detail,
                'accounts' => $c?->accounts ?? [],
            ];
        }, array_keys(self::CONNECTIONS)));
    }

    public function goals(Client $client): array
    {
        return MonthlyGoal::query()
            ->where('client_id', $client->id)
            ->orderBy('month')
            ->orderByRaw("FIELD(marketplace, 'US', 'UK', 'CA', 'AU')")
            ->get()
            ->map(fn (MonthlyGoal $g) => [
                'marketplace' => $g->marketplace,
                'month' => $g->month,
                'salesTarget' => (float) $g->sales_target,
                'marginTarget' => (float) $g->margin_target,
                'tacosCeiling' => (float) $g->tacos_ceiling,
                'currency' => Marketplace::from($g->marketplace)->currency(),
            ])->all();
    }

    /** PUT /settings/goals: the body is the client's complete goal list */
    public function saveGoals(Client $client, array $goals): array
    {
        DB::transaction(function () use ($client, $goals) {
            $keep = [];
            foreach ($goals as $g) {
                $row = MonthlyGoal::query()->updateOrCreate(
                    ['client_id' => $client->id, 'marketplace' => $g['marketplace'], 'month' => $g['month']],
                    ['sales_target' => $g['salesTarget'], 'margin_target' => $g['marginTarget'], 'tacos_ceiling' => $g['tacosCeiling']],
                );
                $keep[] = $row->id;
            }
            MonthlyGoal::query()->where('client_id', $client->id)->whereNotIn('id', $keep ?: [0])->delete();
        });

        return $this->goals($client);
    }

    public function updateProfile(User $user, array $patch): User
    {
        $map = ['name' => 'name', 'timezone' => 'timezone', 'avatarUrl' => 'avatar_url', 'defaultMarketplace' => 'default_marketplace'];
        foreach ($map as $in => $column) {
            if (array_key_exists($in, $patch)) {
                $user->{$column} = $patch[$in];
            }
        }
        $user->save();

        return $user;
    }

    /** POST /settings/users/invite: creates an invited user and emails a set-password link */
    public function invite(array $data): User
    {
        $user = DB::transaction(function () use ($data) {
            $user = User::create([
                'email' => Str::lower($data['email']),
                'name' => '',
                'role' => $data['role'],
                'status' => UserStatus::Invited,
                'password' => null,
            ]);
            $user->clients()->sync(Client::query()->whereIn('slug', $data['clients'])->pluck('id'));

            return $user;
        });
        $user->sendInvite();

        return $user->load('clients');
    }

    /** PATCH /settings/users/:id: role and (extension) status */
    public function updateUser(User $target, array $data): User
    {
        if (isset($data['role'])) {
            $target->role = Role::from($data['role']);
        }
        if (isset($data['status'])) {
            $target->status = UserStatus::from($data['status']);
            if ($target->status === UserStatus::Disabled) {
                $target->tokens()->delete();
            }
        }
        $target->save();

        return $target->load('clients');
    }

    /** DELETE /settings/users/:id: sign-ins and pending links go with the account */
    public function deleteUser(User $target, User $by): void
    {
        $before = ['email' => $target->email, 'name' => $target->name, 'role' => $target->role->value, 'status' => $target->status->value];
        DB::transaction(function () use ($target) {
            $target->tokens()->delete();
            DB::table(config('auth.passwords.users.table'))->where('email', $target->email)->delete();
            $target->clients()->detach();
            $target->delete();
        });
        app(AuditLogger::class)->log(null, $by, 'user.deleted', 'user', $target->id, $before, null);
    }

    /** POST /settings/users/:id/send-reset → "reset" | "invite" */
    public function sendReset(User $target): string
    {
        if ($target->status === UserStatus::Disabled) {
            throw ValidationException::withMessages(['user' => 'This account is disabled. Enable it first.']);
        }
        $invite = $target->status === UserStatus::Invited;
        $status = $invite ? $target->sendInvite() : Password::broker()->sendResetLink(['email' => $target->email]);
        if ($status === Password::RESET_THROTTLED) {
            throw ValidationException::withMessages(['user' => 'An email was sent to this user less than a minute ago. Try again shortly.']);
        }
        if ($status !== Password::RESET_LINK_SENT) {
            throw ValidationException::withMessages(['user' => __($status)]);
        }

        return $invite ? 'invite' : 'reset';
    }

    /** POST /settings/clients */
    public function createClient(array $data): Client
    {
        return DB::transaction(function () use ($data) {
            $base = Str::slug($data['name'], '') ?: 'client';
            $base = substr($base, 0, 32);
            $slug = $base;
            for ($i = 2; Client::query()->where('slug', $slug)->exists(); $i++) {
                $slug = $base.$i;
            }
            $client = Client::create(['slug' => $slug, 'name' => $data['name'], 'timezone' => $data['timezone']]);
            foreach (array_values(array_unique($data['marketplaces'])) as $mp) {
                $client->marketplaces()->create(['marketplace' => $mp, 'seller_id' => $data['sellerIds'][$mp] ?? null]);
            }
            foreach (array_keys(self::CONNECTIONS) as $provider) {
                DataConnection::create(['client_id' => $client->id, 'provider' => $provider, 'status' => 'not_connected']);
            }

            return $client->load('marketplaces');
        });
    }

    /**
     * DELETE /settings/clients/:id: the client and all its data. Imported facts are removed first
     * (they hold their import batch with ON DELETE RESTRICT); every other table cascades from
     * clients. Uploaded files are removed after the transaction commits.
     */
    public function deleteClient(Client $client, User $by): void
    {
        $id = $client->id;
        $before = ['slug' => $client->slug, 'name' => $client->name, 'marketplaces' => $client->marketplaceCodes()];
        DB::transaction(function () use ($client, $id) {
            foreach (['marketplace_daily_metrics', 'marketplace_period_metrics', 'daily_product_metrics', 'daily_unattributed_ad_metrics', 'shopify_daily_metrics', 'shopify_period_costs'] as $table) {
                DB::table($table)->where('client_id', $id)->delete();
            }
            $client->delete();
        });
        Storage::disk('local')->deleteDirectory("imports/$id");
        // Kept without a client (the client's own audit trail is deleted with it)
        app(AuditLogger::class)->log(null, $by, 'client.deleted', 'client', $id, $before, null);
    }

    /** PATCH /settings/clients/:id: name, timezone, added marketplaces and seller IDs (marketplaces are never removed) */
    public function updateClient(Client $client, array $data): Client
    {
        DB::transaction(function () use ($client, $data) {
            $client->update(array_intersect_key($data, array_flip(['name', 'timezone'])));
            $existing = $client->marketplaces()->pluck('marketplace')->all();
            foreach (array_diff(array_unique($data['addMarketplaces'] ?? []), $existing) as $mp) {
                $client->marketplaces()->create(['marketplace' => $mp, 'seller_id' => null]);
            }
            foreach ($data['sellerIds'] ?? [] as $mp => $sellerId) {
                $row = $client->marketplaces()->where('marketplace', $mp)->first();
                if (! $row) {
                    throw ValidationException::withMessages(["sellerIds.$mp" => ["{$client->name} does not sell in $mp."]]);
                }
                $row->update(['seller_id' => $sellerId]);
            }
        });

        return $client->load('marketplaces');
    }
}
