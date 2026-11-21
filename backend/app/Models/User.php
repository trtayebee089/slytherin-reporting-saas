<?php

namespace App\Models;

use App\Enums\Permission;
use App\Enums\Role;
use App\Enums\UserStatus;
use App\Notifications\InviteNotification;
use App\Notifications\ResetPasswordNotification;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Facades\Password;
use Laravel\Sanctum\HasApiTokens;

/**
 * @property int $id
 * @property string $name
 * @property string $email
 * @property Role $role
 * @property UserStatus $status
 * @property string $timezone
 * @property string $default_marketplace
 * @property array<string, mixed>|null $notification_prefs
 */
class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasApiTokens, HasFactory, Notifiable;

    public const DEFAULT_NOTIFICATIONS = [
        'channels' => ['email' => true, 'slack' => false, 'clickup' => false],
        'digest' => 'daily',
        'events' => [
            'critical_alerts' => true,
            'review_ready' => true,
            'review_approved' => false,
            'sync_errors' => true,
            'mentions' => true,
        ],
    ];

    protected $fillable = [
        'name',
        'email',
        'password',
        'role',
        'status',
        'avatar_url',
        'timezone',
        'default_marketplace',
        'notification_prefs',
        'last_active_at',
    ];

    protected $hidden = ['password', 'remember_token'];

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'last_active_at' => 'datetime',
            'password' => 'hashed',
            'role' => Role::class,
            'status' => UserStatus::class,
            'notification_prefs' => 'array',
        ];
    }

    public function clients(): BelongsToMany
    {
        return $this->belongsToMany(Client::class)->withTimestamps();
    }

    public function hasPermission(Permission $permission): bool
    {
        return $this->role->can($permission);
    }

    public function isActive(): bool
    {
        return $this->status === UserStatus::Active;
    }

    /**
     * Clients this user may read. Admins run the agency and see every client; everyone else
     * sees only the clients they are assigned to.
     */
    public function accessibleClients(): Builder
    {
        $query = Client::query()->orderBy('name');

        return $this->role === Role::Admin
            ? $query
            : $query->whereIn('id', $this->clients()->select('clients.id'));
    }

    /** @return Collection<int, Client> */
    public function accessibleClientList(): Collection
    {
        return $this->accessibleClients()->with('marketplaces')->get();
    }

    public function canAccessClient(Client $client): bool
    {
        return $this->role === Role::Admin
            || $this->clients()->whereKey($client->id)->exists();
    }

    public function notificationPrefs(): array
    {
        return array_replace_recursive(self::DEFAULT_NOTIFICATIONS, $this->notification_prefs ?? []);
    }

    /** "Forgot password" email. Invitations use InviteNotification (see sendInvite). */
    public function sendPasswordResetNotification($token): void
    {
        $this->notify(new ResetPasswordNotification($token));
    }

    /** Email a set-password invitation, with a token from the longer-lived "invites" broker. */
    public function sendInvite(): string
    {
        return Password::broker('invites')->sendResetLink(
            ['email' => $this->email],
            fn (self $user, string $token) => $user->notify(new InviteNotification($token)),
        );
    }
}
