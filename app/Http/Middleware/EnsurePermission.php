<?php

namespace App\Http\Middleware;

use App\Support\ApiError;
use Closure;
use Illuminate\Http\Request;

/** route middleware: permission:kyc.approve  (any of several: permission:a,b) */
class EnsurePermission
{
    public function handle(Request $request, Closure $next, string ...$keys)
    {
        $user = $request->user();
        $user?->loadMissing('role.permissions');
        if (! $user || ! collect($keys)->contains(fn ($k) => $user->hasPermission($k))) {
            throw ApiError::make('FORBIDDEN', 'You do not have permission for this action.', 403, ['required' => $keys]);
        }
        return $next($request);
    }
}
