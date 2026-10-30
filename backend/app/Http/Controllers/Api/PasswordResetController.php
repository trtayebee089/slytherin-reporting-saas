<?php

namespace App\Http\Controllers\Api;

use App\Enums\UserStatus;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Password;
use Illuminate\Validation\Rules\Password as PasswordRule;
use Illuminate\Validation\ValidationException;

/**
 * Password reset with Laravel's password broker (hashed, expiring, single-use tokens).
 * The same flow sets the first password of invited users, which activates them.
 * Not part of the original 42-endpoint contract; the login page still says "Ask your admin".
 */
class PasswordResetController extends Controller
{
    /** POST /auth/forgot-password { email } → always { ok: true } (no account enumeration) */
    public function forgot(Request $request): JsonResponse
    {
        $data = $request->validate(['email' => ['required', 'email', 'max:255']]);
        $user = User::query()->where('email', strtolower($data['email']))->first();

        if ($user && $user->status !== UserStatus::Disabled) {
            Password::broker()->sendResetLink(['email' => $user->email]);
        }

        return response()->json([
            'ok' => true,
            'message' => 'If that address belongs to an account, a reset link is on its way.',
        ]);
    }

    /** POST /auth/reset-password { token, email, password, password_confirmation } → { ok: true } */
    public function reset(Request $request): JsonResponse
    {
        $data = $request->validate([
            'token' => ['required', 'string'],
            'email' => ['required', 'email'],
            'password' => ['required', 'confirmed', PasswordRule::defaults()],
        ]);

        $credentials = ['email' => strtolower($data['email']), 'token' => $data['token'], 'password' => $data['password']];
        $apply = function (User $user, string $password) {
            if ($user->status === UserStatus::Disabled) {
                return;
            }
            $user->forceFill([
                'password' => $password,
                'status' => UserStatus::Active,
                'email_verified_at' => $user->email_verified_at ?? now(),
            ])->save();
            // A new password signs the account out everywhere
            $user->tokens()->delete();
        };

        $status = Password::broker()->reset($credentials, $apply);
        // Invitation links live longer (72 h) but only ever work for accounts still invited
        $invited = User::query()->where('email', $credentials['email'])->where('status', UserStatus::Invited)->exists();
        if ($status === Password::INVALID_TOKEN && $invited) {
            $status = Password::broker('invites')->reset($credentials, $apply);
        }

        if ($status !== Password::PASSWORD_RESET) {
            throw ValidationException::withMessages(['email' => __($status)]);
        }

        return response()->json(['ok' => true]);
    }
}
