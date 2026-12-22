<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** `Accept-Language: ur` → Urdu messages; anything else → English. */
class SetLocale
{
    public const SUPPORTED = ['en', 'ur'];

    public function handle(Request $request, Closure $next): Response
    {
        $header = strtolower(substr((string) $request->header('Accept-Language', 'en'), 0, 2));

        app()->setLocale(in_array($header, self::SUPPORTED, true) ? $header : 'en');

        return $next($request);
    }
}
