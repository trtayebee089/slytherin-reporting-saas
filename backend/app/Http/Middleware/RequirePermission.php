<?php

namespace App\Http\Middleware;

use App\Enums\Permission;
use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Route-level role check: ->middleware('permission:profit.view'). Several permissions separated
 * by "|" pass when the user has any of them. Record-level rules live in the policies.
 */
class RequirePermission
{
    public function handle(Request $request, Closure $next, string $permissions): Response
    {
        $user = $request->user();
        foreach (explode('|', $permissions) as $name) {
            if ($user && $user->hasPermission(Permission::from($name))) {
                return $next($request);
            }
        }

        throw new AuthorizationException('Your role does not allow this action.');
    }
}
