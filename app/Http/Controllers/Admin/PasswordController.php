<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rules\Password;
use Illuminate\View\View;

/** Change your own dashboard password — forced when "must change" is set. */
class PasswordController extends Controller
{
    public function edit(Request $request): View
    {
        return view('admin.password', ['forced' => (bool) $request->user()->must_change_password]);
    }

    public function update(Request $request): RedirectResponse
    {
        $user = $request->user();

        $data = $request->validate([
            'current_password' => ['required', 'string', 'max:128'],
            'password'         => ['required', 'confirmed', 'different:current_password', Password::min(8)->max(128)->letters()->numbers()],
        ]);

        if (! Hash::check($data['current_password'], $user->password)) {
            return back()->withErrors(['current_password' => 'That isn’t your current password.']);
        }

        $user->forceFill([
            'password'             => $data['password'],
            'must_change_password' => false,
            'password_changed_at'  => now(),
        ])->save();

        // Sign out the app on every device; keep this web session.
        $user->revokeAllTokens();
        $request->session()->regenerate();

        return redirect()->route('admin.dashboard')->with('success', 'Password changed.');
    }
}
