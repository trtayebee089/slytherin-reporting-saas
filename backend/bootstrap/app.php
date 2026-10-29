<?php

use App\Exceptions\ApiError;
use App\Http\Middleware\EnsureUserIsActive;
use App\Http\Middleware\RequirePermission;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->alias([
            'active' => EnsureUserIsActive::class,
            'permission' => RequirePermission::class,
        ]);
        // Bearer-token API: never redirect unauthenticated requests to a login page
        $middleware->redirectGuestsTo(fn () => null);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(fn (Request $request) => $request->is('api/*') || $request->expectsJson());

        $exceptions->render(function (Throwable $e, Request $request) {
            if (! $request->is('api/*') && ! $request->expectsJson()) {
                return null;
            }

            return match (true) {
                $e instanceof ValidationException => ApiError::response($e->status, $e->getMessage(), $e->errors()),
                $e instanceof AuthenticationException => ApiError::response(401, 'Unauthenticated.'),
                $e instanceof AuthorizationException => ApiError::response(403, $e->getMessage() ?: 'Forbidden.'),
                $e instanceof AccessDeniedHttpException => ApiError::response(403, $e->getMessage() ?: 'Forbidden.'),
                $e instanceof ModelNotFoundException,
                $e instanceof NotFoundHttpException => ApiError::response(404, $e instanceof NotFoundHttpException && $e->getMessage() && ! str_contains($e->getMessage(), 'could not be found')
                    ? $e->getMessage()
                    : 'Not found.'),
                $e instanceof ThrottleRequestsException => ApiError::response(429, 'Too many requests.'),
                $e instanceof HttpExceptionInterface => ApiError::response($e->getStatusCode(), $e->getMessage() ?: 'Request failed.'),
                default => config('app.debug') ? null : ApiError::response(500, 'Server error.'),
            };
        });
    })
    ->booted(function () {
        // Responses are the bare contract types from frontend/app/types/api.ts, never {"data": …}
        JsonResource::withoutWrapping();
    })
    ->create();
