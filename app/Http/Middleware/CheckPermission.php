<?php

namespace App\Http\Middleware;

use App\Support\ApiResponse;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * `permission:teams.edit` — or `permission:scoring.edit|scoring.score` for
 * "any of". Deny by default: no user, an inactive user, or a missing
 * permission is refused before the controller runs.
 */
class CheckPermission
{
    public function handle(Request $request, Closure $next, string $permissions): Response
    {
        $user = $request->user();
        $wanted = explode('|', $permissions);

        if (! $user) {
            return $this->deny($request, 401, __('auth.unauthenticated'), 'unauthenticated');
        }

        if (! $user->is_active) {
            return $this->deny($request, 403, __('auth.inactive'), 'account_inactive');
        }

        if ($user->isFrozen()) {
            return $this->deny($request, 403, __('auth.frozen'), 'account_frozen');
        }

        if ($user->isTeamFrozen()) {
            return $this->deny($request, 403, __('auth.team_frozen'), 'team_frozen');
        }

        if (! $user->hasAnyPermission($wanted)) {
            return $this->deny($request, 403, __('auth.forbidden'), 'forbidden');
        }

        return $next($request);
    }

    private function deny(Request $request, int $status, string $message, string $code): Response
    {
        if ($request->is('api/*') || $request->expectsJson()) {
            return ApiResponse::error($message, $status, [], $code);
        }

        abort($status, $message);
    }
}
