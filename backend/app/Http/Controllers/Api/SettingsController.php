<?php

namespace App\Http\Controllers\Api;

use App\Enums\Role;
use App\Http\Controllers\Controller;
use App\Http\Requests\CreateClientRequest;
use App\Http\Requests\InviteUserRequest;
use App\Http\Requests\NotificationPrefsRequest;
use App\Http\Requests\UpdateClientRequest;
use App\Http\Requests\UpdateGoalsRequest;
use App\Http\Requests\UpdateProfileRequest;
use App\Http\Requests\UpdateUserRequest;
use App\Http\Resources\ClientResource;
use App\Http\Resources\TeamMemberResource;
use App\Http\Resources\UserProfileResource;
use App\Models\User;
use App\Services\SettingsService;
use App\Support\Tenancy\ClientAccess;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

class SettingsController extends Controller
{
    /** GET /settings?client */
    public function index(Request $request, SettingsService $service): JsonResponse
    {
        // A brand-new workspace has no clients yet: Settings must still open so an admin can add
        // the first one (connections and goals are per client, so they are empty until then).
        $user = $request->user();
        $client = $user->accessibleClients()->exists()
            ? app(ClientAccess::class)->resolve($user, (string) $request->query('client'))
            : null;

        return response()->json($service->get($client, $user));
    }

    /** PUT /settings/profile → UserProfile (any signed-in user, own profile only) */
    public function profile(UpdateProfileRequest $request, SettingsService $service): JsonResponse
    {
        return response()->json(new UserProfileResource($service->updateProfile($request->user(), $request->validated())));
    }

    /** PUT /settings/notifications → NotificationPrefs (own preferences) */
    public function notifications(NotificationPrefsRequest $request): JsonResponse
    {
        $user = $request->user();
        $user->forceFill(['notification_prefs' => $request->prefs()])->save();

        return response()->json($user->notificationPrefs());
    }

    /** POST /settings/users/invite → TeamMember (201) */
    public function invite(InviteUserRequest $request, SettingsService $service): JsonResponse
    {
        $actor = $request->user();
        $data = $request->validated();
        $role = Role::from($data['role']);
        if (! Gate::forUser($actor)->allows('assignRole', [User::class, $role])) {
            throw new AuthorizationException('Only admins can invite admins.');
        }
        $data['clients'] ??= [];
        $allowed = $actor->accessibleClients()->pluck('slug')->all();
        if ($outside = array_diff($data['clients'], $allowed)) {
            throw ValidationException::withMessages(['clients' => 'You cannot grant access to clients you do not manage: '.implode(', ', $outside)]);
        }

        return response()->json(new TeamMemberResource($service->invite($data)), 201);
    }

    /** PATCH /settings/users/:id → TeamMember */
    public function updateUser(UpdateUserRequest $request, SettingsService $service, string $id): JsonResponse
    {
        $actor = $request->user();
        $target = User::query()->find($id);
        abort_if(! $target, 404, 'User not found');
        if (! Gate::forUser($actor)->allows('manage', $target)) {
            throw new AuthorizationException($actor->is($target) ? 'You cannot change your own role or status.' : 'You cannot manage this user.');
        }
        $data = $request->validated();
        if (isset($data['role']) && ! Gate::forUser($actor)->allows('assignRole', [User::class, Role::from($data['role'])])) {
            throw new AuthorizationException('Only admins can grant the admin role.');
        }

        return response()->json(new TeamMemberResource($service->updateUser($target, $data)));
    }

    /** DELETE /settings/users/:id → { ok: true }. Permanent; their past work keeps their name. */
    public function deleteUser(Request $request, SettingsService $service, string $id): JsonResponse
    {
        $service->deleteUser($this->manageable($request, $id), $request->user());

        return response()->json(['ok' => true]);
    }

    /**
     * POST /settings/users/:id/send-reset → { ok: true, kind: "reset" | "invite" }
     * Active users get a password-reset email; invited users get their invitation again.
     */
    public function sendReset(Request $request, SettingsService $service, string $id): JsonResponse
    {
        return response()->json(['ok' => true, 'kind' => $service->sendReset($this->manageable($request, $id))]);
    }

    /** A user the requester may manage (not themselves; team leads cannot manage admins) */
    private function manageable(Request $request, string $id): User
    {
        $actor = $request->user();
        $target = User::query()->find($id);
        abort_if(! $target, 404, 'User not found');
        if (! Gate::forUser($actor)->allows('manage', $target)) {
            throw new AuthorizationException($actor->is($target) ? 'Use your own profile to manage your account.' : 'You cannot manage this user.');
        }

        return $target;
    }

    /** POST /settings/clients → Client (201) */
    public function createClient(CreateClientRequest $request, SettingsService $service): JsonResponse
    {
        return response()->json(new ClientResource($service->createClient($request->validated())), 201);
    }

    /** PATCH /settings/clients/:id → Client */
    public function updateClient(UpdateClientRequest $request, SettingsService $service, string $id): JsonResource
    {
        $client = $request->user()->accessibleClientList()->firstWhere('slug', $id);
        abort_if(! $client, 404, 'Client not found.');

        return new ClientResource($service->updateClient($client, $request->validated()));
    }

    /**
     * DELETE /settings/clients/:id { confirm: "<client name>" } → { ok: true }
     * Permanently deletes the client and everything imported or written for it. The client's
     * name must be typed back to confirm.
     */
    public function deleteClient(Request $request, SettingsService $service, string $id): JsonResponse
    {
        $client = $request->user()->accessibleClientList()->firstWhere('slug', $id);
        abort_if(! $client, 404, 'Client not found.');
        $confirm = $request->validate(['confirm' => ['required', 'string', 'max:120']])['confirm'];
        if (trim($confirm) !== $client->name) {
            throw ValidationException::withMessages(['confirm' => "Type the client name exactly (\"{$client->name}\") to confirm."]);
        }
        $service->deleteClient($client, $request->user());

        return response()->json(['ok' => true]);
    }

    /**
     * POST /settings/connections/:id/reconnect → DataConnection
     * Blocked: reconnecting needs the provider OAuth apps (SP-API, Ads, ClickUp, Google), whose
     * credentials do not exist yet. Answering 501 is honest; faking "connected" would not be.
     */
    public function reconnect(Request $request, string $id): JsonResponse
    {
        abort_unless(array_key_exists($id, SettingsService::CONNECTIONS), 404, 'Connection not found');

        abort(501, 'Connecting this data source is not available yet: the integration is not configured.');
    }

    /** PUT /settings/goals?client → MonthlyGoal[] */
    public function goals(UpdateGoalsRequest $request, SettingsService $service): JsonResponse
    {
        return response()->json($service->saveGoals($request->client(), $request->goals()));
    }
}
