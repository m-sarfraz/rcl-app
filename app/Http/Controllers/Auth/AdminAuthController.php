<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class AdminAuthController extends Controller
{
    /**
     * Fails closed: with no ADMIN_ACCESS_TOKEN configured there is no admin URL
     * at all, rather than a literal committed to the repository standing in for
     * the secret.
     */
    private function validToken(string $token): bool
    {
        $expected = config('app.admin_access_token');

        return is_string($expected) && $expected !== '' && hash_equals($expected, $token);
    }

    public function showLogin(string $hash)
    {
        if (!$this->validToken($hash)) {
            abort(404);
        }

        if (Auth::check() && Auth::user()->isSuperAdmin()) {
            return redirect()->route('admin.dashboard');
        }

        return view('auth.admin-login', ['hash' => $hash]);
    }

    public function login(Request $request, string $hash)
    {
        if (!$this->validToken($hash)) {
            abort(404);
        }

        $credentials = $request->validate([
            'email'    => 'required|email',
            'password' => 'required|string',
        ]);

        $credentials['email'] = mb_strtolower(trim($credentials['email']));

        if (Auth::attempt($credentials, false)) {
            $user = Auth::user();

            // Dashboard is super admin only; everyone else works in the app.
            // Same message as a wrong password, so it reveals nothing.
            if (! $user->isSuperAdmin() || ! $user->is_active) {
                Auth::logout();
                $request->session()->invalidate();

                return back()->withErrors(['email' => 'Invalid credentials.'])->withInput($request->only('email'));
            }

            $request->session()->regenerate();
            $user->forceFill(['last_login_at' => now()])->saveQuietly();
            \App\Support\Audit::log('login', $user, 'Signed in to the dashboard');

            return redirect()->intended(route('admin.dashboard'));
        }

        return back()->withErrors(['email' => 'Invalid credentials.'])->withInput($request->only('email'));
    }

    public function logout(Request $request)
    {
        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();
        return redirect('/');
    }
}
