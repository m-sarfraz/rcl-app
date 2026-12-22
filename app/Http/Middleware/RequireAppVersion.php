<?php

namespace App\Http\Middleware;

use App\Support\ApiResponse;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Builds older than `rcl.min_app_version` (or sending no `X-App-Version` at
 * all — every pre-1.1 build) get a clear 426 "please update" instead of
 * failing in confusing ways against endpoints that changed shape.
 *
 * Applied to sign-in, management and scoring routes only; public read
 * endpoints stay open to old builds.
 */
class RequireAppVersion
{
    public function handle(Request $request, Closure $next): Response
    {
        $version = (string) $request->header('X-App-Version', '0');

        if (! preg_match('/^\d+(\.\d+){0,2}$/', $version) || version_compare($version, config('rcl.min_app_version'), '<')) {
            return ApiResponse::error(__('auth.update_required'), 426, [
                'min_version'  => [config('rcl.min_app_version')],
                'download_url' => [config('rcl.app_download_url')],
            ], 'app_update_required');
        }

        return $next($request);
    }
}
