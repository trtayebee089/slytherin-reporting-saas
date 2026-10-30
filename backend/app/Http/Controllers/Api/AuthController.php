<?php

namespace App\Http\Controllers\Api;

use App\Enums\UserStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\LoginRequest;
use App\Http\Resources\AuthUserResource;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class AuthController extends Controller
{
    private const MAX_ATTEMPTS = 5;

    /** POST /auth/login → LoginResponse */
    public function login(LoginRequest $request): JsonResponse
    {
        $data = $request->validated();
        $key = 'login:'.Str::lower($data['email']).'|'.$request->ip();

        if (RateLimiter::tooManyAttempts($key, self::MAX_ATTEMPTS)) {
            throw ValidationException::withMessages([
                'email' => 'Too many sign-in attempts. Try again in '.RateLimiter::availableIn($key).' seconds.',
            ])->status(429);
        }

        $user = User::query()->where('email', Str::lower($data['email']))->first();

        // Same message and (by hashing anyway) similar timing for unknown email and wrong password,
        // so responses do not reveal which accounts exist
        $hash = $user?->password ?? self::dummyHash();
        $valid = Hash::check($data['password'], $hash) && $user?->password;
        if (! $valid) {
            RateLimiter::hit($key, 60);
            throw ValidationException::withMessages(['email' => 'These credentials do not match our records.']);
        }

        RateLimiter::clear($key);

        if ($user->status === UserStatus::Disabled) {
            throw new AuthorizationException('This account has been disabled. Contact your administrator.');
        }
        if ($user->status === UserStatus::Invited) {
            throw new AuthorizationException('Finish setting up your account from the invitation email first.');
        }

        $minutes = $data['remember'] ?? true
            ? config('zonalytics.auth.token_ttl_remember')
            : config('zonalytics.auth.token_ttl_session');
        $token = $user->createToken('dashboard', ['*'], now()->addMinutes($minutes));
        $user->forceFill(['last_active_at' => now()])->save();

        return response()->json([
            'token' => $token->plainTextToken,
            'expiresIn' => $minutes * 60,
            'user' => new AuthUserResource($user),
        ]);
    }

    private static function dummyHash(): string
    {
        static $hash = null;

        return $hash ??= Hash::make('timing-equaliser-'.config('app.key'));
    }

    /** GET /auth/me → AuthUser */
    public function me(Request $request): AuthUserResource
    {
        return new AuthUserResource($request->user());
    }

    /** POST /auth/logout → { ok: true }. Revokes only the token used for this request. */
    public function logout(Request $request): JsonResponse
    {
        $request->user()->currentAccessToken()?->delete();

        return response()->json(['ok' => true]);
    }
}
