<?php

namespace App\Http\Middleware;

use App\Support\ApiResponse;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\HttpFoundation\Response;

/**
 * Makes a write safe to retry. The app sends `Idempotency-Key: <uuid>` with
 * every create; a retry carrying the same key (double tap, timeout then
 * resend) gets the first response replayed instead of a second record.
 *
 * Keys are scoped to the user and the route, kept for 24 h. Two copies of the
 * same request arriving at once: the second waits briefly for the first,
 * then gets 409 rather than racing it.
 */
class Idempotent
{
    private const TTL = 86400;

    public function handle(Request $request, Closure $next): Response
    {
        $key = (string) $request->header('Idempotency-Key', '');

        if ($request->isMethodSafe() || $key === '') {
            return $next($request);
        }

        if (! preg_match('/^[A-Za-z0-9\-]{8,64}$/', $key)) {
            return ApiResponse::error('Invalid Idempotency-Key.', 422, [], 'bad_idempotency_key');
        }

        $scope = 'idem:'.sha1(($request->user()?->id ?? $request->ip()).'|'.$request->method().'|'.$request->path().'|'.$key);

        if ($cached = Cache::get($scope)) {
            return new JsonResponse($cached['body'], $cached['status'], ['Idempotent-Replayed' => 'true']);
        }

        $lock = Cache::lock($scope.':lock', 30);

        if (! $lock->block(5)) {
            return ApiResponse::error(__('api.duplicate_in_flight'), 409, [], 'duplicate_request');
        }

        try {
            if ($cached = Cache::get($scope)) {
                return new JsonResponse($cached['body'], $cached['status'], ['Idempotent-Replayed' => 'true']);
            }

            $response = $next($request);

            // Only successes are replayed: after a 422/409 the user fixes the
            // form and retries, and must not get the old error back.
            if ($response instanceof JsonResponse && $response->isSuccessful()) {
                Cache::put($scope, ['status' => $response->getStatusCode(), 'body' => $response->getData(true)], self::TTL);
            }

            return $response;
        } finally {
            $lock->release();
        }
    }
}
