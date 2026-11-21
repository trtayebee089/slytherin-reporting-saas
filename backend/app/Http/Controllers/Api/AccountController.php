<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\UserProfileResource;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password as PasswordRule;
use Illuminate\Validation\ValidationException;

/**
 * The signed-in user's own account (any role, including client viewers, who cannot open
 * Settings): profile, sign-in email, password and notification preferences.
 */
class AccountController extends Controller
{
    /** GET /account → { profile, notifications } */
    public function show(Request $request): JsonResponse
    {
        $user = $request->user();

        return response()->json([
            'profile' => (new UserProfileResource($user))->resolve(),
            'notifications' => $user->notificationPrefs(),
        ]);
    }

    /** PUT /account/email { email, currentPassword } → UserProfile */
    public function email(Request $request): JsonResponse
    {
        $user = $request->user();
        $data = $request->validate([
            'email' => ['required', 'email', 'max:255', Rule::unique('users', 'email')->ignore($user->id)],
            'currentPassword' => ['required', 'string'],
        ], ['email.unique' => 'Another account already uses that email.']);
        $this->checkPassword($user, $data['currentPassword']);

        $email = strtolower(trim($data['email']));
        if ($email !== $user->email) {
            DB::transaction(function () use ($user, $email) {
                // Reset or invite links sent to the old address stop working
                DB::table(config('auth.passwords.users.table'))->where('email', $user->email)->delete();
                $user->forceFill(['email' => $email])->save();
            });
        }

        return response()->json(new UserProfileResource($user));
    }

    /** PUT /account/password { currentPassword, password, password_confirmation } → { ok } */
    public function password(Request $request): JsonResponse
    {
        $user = $request->user();
        $data = $request->validate([
            'currentPassword' => ['required', 'string'],
            'password' => ['required', 'confirmed', PasswordRule::defaults(), 'different:currentPassword'],
        ], ['password.different' => 'Choose a password different from the current one.']);
        $this->checkPassword($user, $data['currentPassword']);

        $user->forceFill(['password' => $data['password']])->save();
        // Other devices are signed out; this session stays signed in
        $current = $user->currentAccessToken();
        $user->tokens()->when($current?->id, fn ($q, $id) => $q->whereKeyNot($id))->delete();

        return response()->json(['ok' => true]);
    }

    private function checkPassword(User $user, string $password): void
    {
        if (! $user->password || ! Hash::check($password, $user->password)) {
            throw ValidationException::withMessages(['currentPassword' => 'That is not your current password.']);
        }
    }
}
