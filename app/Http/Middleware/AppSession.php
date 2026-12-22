<?php

namespace App\Http\Middleware;

use App\Support\ApiResponse;
use Closure;
use Illuminate\Http\Request;
use Laravel\Sanctum\PersonalAccessToken;
use Symfony\Component\HttpFoundation\Response;

/**
 * Runs after `auth:sanctum` on every signed-in app route:
 *  - refuses deactivated accounts and revokes their tokens on the spot;
 *  - slides the token's expiry forward while it is in use, so an active
 *    scorer is never logged out mid-match, while an abandoned phone's token
 *    still dies after `rcl.tokens.lifetime_days`.
 */
class AppSession
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user && ! $user->is_active) {
            $user->revokeAllTokens();

            return ApiResponse::error(__('auth.inactive'), 403, [], 'account_inactive');
        }

        $token = $user?->currentAccessToken();

        if ($token instanceof PersonalAccessToken && $token->expires_at) {
            $renewAt = now()->addDays(config('rcl.tokens.renew_days'));

            if ($token->expires_at->lt($renewAt)) {
                $token->forceFill(['expires_at' => now()->addDays(config('rcl.tokens.lifetime_days'))])->save();
            }
        }

        return $next($request);
    }
}
