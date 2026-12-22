<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The web dashboard belongs to super admins only (v1.0.1). Everything other
 * roles do now happens in the app, against permission-checked API routes.
 */
class AdminMiddleware
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! auth()->check()) {
            return redirect('/');
        }

        $user = auth()->user();

        if (! $user->is_active || ! $user->isSuperAdmin()) {
            auth()->logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            return redirect('/')->with('error', 'The dashboard is for super admins only.');
        }

        if ($user->must_change_password && ! $request->routeIs('admin.password.*')) {
            return redirect()->route('admin.password.edit');
        }

        return $next($request);
    }
}
