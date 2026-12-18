<?php

namespace App\Http\Middleware;

use App\Support\ApiError;
use Closure;
use Illuminate\Http\Request;

/** route middleware: type:admin | type:merchant | type:partner */
class EnsureUserType
{
    public function handle(Request $request, Closure $next, string ...$types)
    {
        $user = $request->user();
        if (! $user) {
            throw ApiError::make('UNAUTHENTICATED', 'Please sign in.', 401);
        }
        $ok = collect($types)->contains(fn ($t) => $t === 'admin' ? $user->isAdmin() : $user->type === $t);
        if (! $ok) {
            throw ApiError::make('FORBIDDEN', 'You do not have access to this area.', 403);
        }
        // Restricted accounts can still sign in to view records, but cannot change anything.
        if (! $user->isAdmin() && in_array($user->status, ['blocked'], true)) {
            throw ApiError::make('ACCOUNT_BLOCKED', 'Your account is blocked. Contact support.', 403);
        }
        if ($user->isAdmin() && $user->status !== 'active') {
            throw ApiError::make('ACCOUNT_INACTIVE', 'Your admin account is not active.', 403);
        }
        return $next($request);
    }
}
