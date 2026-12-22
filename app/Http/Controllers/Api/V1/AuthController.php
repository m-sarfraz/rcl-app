<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Resources\AccountResource;
use App\Models\PasswordResetCode;
use App\Models\Role;
use App\Models\User;
use App\Rules\ValidPhone;
use App\Support\ApiResponse;
use App\Support\Audit;
use App\Support\Phone;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * App accounts: sign up with name + phone + password, sign in with phone or
 * email + password or Google, reset by emailed code.
 *
 * Security notes:
 *  - one error message for "no such account" and "wrong password", and a
 *    password hash checked either way, so neither the reply nor its timing
 *    reveals whether an account exists;
 *  - attempts limited per identifier+IP here, per IP at the route;
 *  - role, team and activation are never taken from the request.
 */
class AuthController extends Controller
{
    private static ?string $dummyHash = null;

    public function register(Request $request): JsonResponse
    {
        $request->merge(['phone' => Phone::normalize($request->input('phone')) ?? $request->input('phone')]);

        $data = $request->validate([
            'name'        => ['required', 'string', 'min:2', 'max:80'],
            'phone'       => ['required', 'string', new ValidPhone, Rule::unique('users', 'phone')],
            'email'       => ['nullable', 'email:rfc', 'max:191', Rule::unique('users', 'email')],
            'password'    => ['required', 'confirmed', $this->passwordRule()],
            'locale'      => ['nullable', Rule::in(['en', 'ur'])],
            'device_name' => ['nullable', 'string', 'max:80'],
        ], [
            'phone.unique' => __('auth.phone_taken'),
            'email.unique' => __('auth.email_taken'),
        ]);

        $user = DB::transaction(function () use ($data) {
            $user = new User([
                'name'     => trim(strip_tags($data['name'])),
                'phone'    => $data['phone'],
                'email'    => isset($data['email']) ? mb_strtolower($data['email']) : null,
                'password' => $data['password'],
                'locale'   => $data['locale'] ?? app()->getLocale(),
            ]);
            $user->forceFill([
                'role_id'             => Role::defaultRole()?->id,
                'is_active'           => true,
                'password_changed_at' => now(),
                'last_login_at'       => now(),
            ])->save();

            return $user;
        });

        return $this->issue($user, $data['device_name'] ?? null, __('auth.registered'), 201);
    }

    public function login(Request $request): JsonResponse
    {
        $data = $request->validate([
            'identifier'  => ['required', 'string', 'max:191'],
            'password'    => ['required', 'string', 'max:128'],
            'device_name' => ['nullable', 'string', 'max:80'],
        ]);

        $identifier = trim($data['identifier']);
        $isEmail = str_contains($identifier, '@');
        $lookup = $isEmail ? mb_strtolower($identifier) : Phone::normalize($identifier);

        $key = 'login:'.sha1(($lookup ?? $identifier).'|'.$request->ip());
        $this->guardAttempts($key, 5);

        $user = $lookup ? User::where($isEmail ? 'email' : 'phone', $lookup)->first() : null;

        $ok = Hash::check($data['password'], $user?->password ?? (self::$dummyHash ??= Hash::make('rcl-timing-guard')));

        if (! $user || ! $user->password || ! $ok) {
            RateLimiter::hit($key, 60 * min(15, 1 + RateLimiter::attempts($key)));
            throw ValidationException::withMessages(['identifier' => [__('auth.failed')]]);
        }

        if (! $user->is_active) {
            return ApiResponse::error(__('auth.inactive'), 403, [], 'account_inactive');
        }

        RateLimiter::clear($key);
        $user->forceFill(['last_login_at' => now()])->saveQuietly();
        Audit::log('login', $user, 'Signed in');

        return $this->issue($user, $data['device_name'] ?? null, __('auth.signed_in'));
    }

    /**
     * Google: the app sends the ID token it got from Google; we check it with
     * Google and accept only our own client IDs.
     */
    public function google(Request $request): JsonResponse
    {
        $data = $request->validate([
            'id_token'    => ['required', 'string', 'max:4096'],
            'device_name' => ['nullable', 'string', 'max:80'],
        ]);

        $clientIds = config('rcl.google_client_ids');
        if (! $clientIds) {
            return ApiResponse::error(__('auth.google_disabled'), 503, [], 'google_disabled');
        }

        try {
            $info = Http::timeout(8)->get('https://oauth2.googleapis.com/tokeninfo', ['id_token' => $data['id_token']]);
        } catch (Throwable) {
            return ApiResponse::error(__('auth.google_invalid'), 502, [], 'google_unreachable');
        }

        $claims = $info->ok() ? $info->json() : null;

        $valid = is_array($claims)
            && in_array($claims['aud'] ?? null, $clientIds, true)
            && in_array($claims['iss'] ?? null, ['accounts.google.com', 'https://accounts.google.com'], true)
            && (int) ($claims['exp'] ?? 0) > time()
            && filter_var($claims['email_verified'] ?? false, FILTER_VALIDATE_BOOLEAN)
            && ! empty($claims['sub']) && ! empty($claims['email']);

        if (! $valid) {
            return ApiResponse::error(__('auth.google_invalid'), 401, [], 'google_invalid');
        }

        $email = mb_strtolower($claims['email']);

        $user = DB::transaction(function () use ($claims, $email) {
            $user = User::where('google_id', $claims['sub'])->lockForUpdate()->first()
                ?? User::where('email', $email)->lockForUpdate()->first();

            if ($user) {
                $user->forceFill(['google_id' => $claims['sub'], 'email_verified_at' => $user->email_verified_at ?? now()]);
                $user->avatar ??= $claims['picture'] ?? null;
                $user->save();

                return $user;
            }

            $user = new User([
                'name'   => mb_substr($claims['name'] ?? strstr($email, '@', true), 0, 80),
                'email'  => $email,
                'avatar' => $claims['picture'] ?? null,
                'locale' => app()->getLocale(),
            ]);
            $user->forceFill([
                'google_id'         => $claims['sub'],
                'email_verified_at' => now(),
                'role_id'           => Role::defaultRole()?->id,
                'is_active'         => true,
            ])->save();

            return $user;
        });

        if (! $user->is_active) {
            return ApiResponse::error(__('auth.inactive'), 403, [], 'account_inactive');
        }

        $user->forceFill(['last_login_at' => now()])->saveQuietly();

        return $this->issue($user, $data['device_name'] ?? null, __('auth.signed_in'));
    }

    public function me(Request $request): JsonResponse
    {
        return ApiResponse::success(new AccountResource($request->user()->load(['role', 'team'])));
    }

    public function updateProfile(Request $request): JsonResponse
    {
        $user = $request->user();

        $data = $request->validate([
            'name'   => ['sometimes', 'string', 'min:2', 'max:80'],
            'email'  => ['sometimes', 'nullable', 'email:rfc', 'max:191', Rule::unique('users', 'email')->ignore($user->id)],
            'locale' => ['sometimes', Rule::in(['en', 'ur'])],
        ], ['email.unique' => __('auth.email_taken')]);

        if (array_key_exists('name', $data)) {
            $data['name'] = trim(strip_tags($data['name']));
        }
        if (array_key_exists('email', $data) && $data['email'] !== null) {
            $data['email'] = mb_strtolower($data['email']);
        }

        $user->fill($data)->save();

        return ApiResponse::success(new AccountResource($user->fresh(['role', 'team'])), __('auth.profile_saved'));
    }

    /** Required after a Google sign-up; also used to change the number. */
    public function updatePhone(Request $request): JsonResponse
    {
        $user = $request->user();
        $request->merge(['phone' => Phone::normalize($request->input('phone')) ?? $request->input('phone')]);

        $data = $request->validate([
            'phone' => ['required', 'string', new ValidPhone, Rule::unique('users', 'phone')->ignore($user->id)],
        ], ['phone.unique' => __('auth.phone_taken')]);

        $user->forceFill(['phone' => $data['phone']])->save();

        return ApiResponse::success(new AccountResource($user->fresh(['role', 'team'])), __('auth.phone_added'));
    }

    public function changePassword(Request $request): JsonResponse
    {
        $user = $request->user();

        $data = $request->validate([
            'current_password' => [$user->password ? 'required' : 'nullable', 'string', 'max:128'],
            'password'         => ['required', 'confirmed', $this->passwordRule()],
        ]);

        $key = 'pwd-change:'.$user->id;
        $this->guardAttempts($key, 5);

        if ($user->password && ! Hash::check($data['current_password'] ?? '', $user->password)) {
            RateLimiter::hit($key, 300);
            throw ValidationException::withMessages(['current_password' => [__('auth.password')]]);
        }

        RateLimiter::clear($key);

        $current = $user->currentAccessToken();
        $user->forceFill([
            'password'             => $data['password'],
            'must_change_password' => false,
            'password_changed_at'  => now(),
        ])->save();

        // Sign out every other device; keep this one.
        $user->tokens()->when($current, fn ($q) => $q->where('id', '!=', $current->id))->delete();

        return ApiResponse::success(new AccountResource($user->fresh(['role', 'team'])), __('auth.password_changed'));
    }

    /** Always the same reply, whether or not the email belongs to anyone. */
    public function forgot(Request $request): JsonResponse
    {
        $data = $request->validate(['email' => ['required', 'email:rfc', 'max:191']]);
        $email = mb_strtolower($data['email']);

        $key = 'reset-send:'.sha1($email);
        if (RateLimiter::tooManyAttempts($key, 3)) {
            return ApiResponse::success(['hint' => __('auth.reset_no_email')], __('auth.reset_sent'));
        }
        RateLimiter::hit($key, 600);

        $user = User::where('email', $email)->where('is_active', true)->first();

        if ($user) {
            $code = (string) random_int(100000, 999999);

            DB::transaction(function () use ($user, $code) {
                PasswordResetCode::where('user_id', $user->id)->whereNull('used_at')->update(['used_at' => now()]);
                PasswordResetCode::create([
                    'user_id'    => $user->id,
                    'code_hash'  => Hash::make($code),
                    'expires_at' => now()->addMinutes(config('rcl.reset_code.ttl_minutes')),
                ]);
            });

            $this->mailCode($user, $code);
        }

        return ApiResponse::success(['hint' => __('auth.reset_no_email')], __('auth.reset_sent'));
    }

    public function reset(Request $request): JsonResponse
    {
        $data = $request->validate([
            'email'    => ['required', 'email:rfc', 'max:191'],
            'code'     => ['required', 'digits:6'],
            'password' => ['required', 'confirmed', $this->passwordRule()],
        ]);

        $email = mb_strtolower($data['email']);
        $key = 'reset-verify:'.sha1($email.'|'.$request->ip());
        $this->guardAttempts($key, 10);

        $result = DB::transaction(function () use ($email, $data) {
            $user = User::where('email', $email)->where('is_active', true)->lockForUpdate()->first();
            $code = $user ? PasswordResetCode::where('user_id', $user->id)->whereNull('used_at')
                ->where('expires_at', '>', now())->latest('id')->lockForUpdate()->first() : null;

            if (! $code || $code->attempts >= config('rcl.reset_code.max_attempts')) {
                return false;
            }

            if (! Hash::check($data['code'], $code->code_hash)) {
                $code->increment('attempts');

                return false;
            }

            $code->update(['used_at' => now()]);
            $user->forceFill([
                'password'             => $data['password'],
                'must_change_password' => false,
                'password_changed_at'  => now(),
            ])->save();
            $user->revokeAllTokens();

            return true;
        });

        if (! $result) {
            RateLimiter::hit($key, 600);
            throw ValidationException::withMessages(['code' => [__('auth.reset_invalid')]]);
        }

        RateLimiter::clear($key);

        return ApiResponse::success(null, __('auth.reset_done'));
    }

    public function logout(Request $request): JsonResponse
    {
        $request->user()->currentAccessToken()?->delete();

        return ApiResponse::success(null, __('auth.signed_out'));
    }

    /**
     * Store policy: an app that creates accounts must let people delete them.
     * Personal details are removed; the anonymous row stays so the activity
     * log still makes sense.
     */
    public function destroy(Request $request): JsonResponse
    {
        $user = $request->user();

        $request->validate([
            'password' => [$user->password ? 'required' : 'nullable', 'string', 'max:128'],
        ]);

        if ($user->password && ! Hash::check((string) $request->input('password'), $user->password)) {
            throw ValidationException::withMessages(['password' => [__('auth.password')]]);
        }

        if ($user->isSuperAdmin()) {
            return ApiResponse::error(__('auth.forbidden'), 403, [], 'super_admin_cannot_self_delete');
        }

        DB::transaction(function () use ($user) {
            $user->revokeAllTokens();
            $user->forceFill([
                'name' => 'Deleted user', 'email' => null, 'phone' => null, 'google_id' => null,
                'avatar' => null, 'password' => null, 'is_active' => false, 'team_id' => null,
            ])->save();
            $user->delete();
        });

        return ApiResponse::success(null, __('auth.account_deleted'));
    }

    /* ── helpers ──────────────────────────────────────────────── */

    private function issue(User $user, ?string $device, string $message, int $status = 200): JsonResponse
    {
        $name = mb_substr(trim(strip_tags($device ?: 'RCL app')), 0, 80);
        $token = $user->createToken($name, ['*'], now()->addDays(config('rcl.tokens.lifetime_days')));

        return ApiResponse::success([
            'token'      => $token->plainTextToken,
            'expires_at' => $token->accessToken->expires_at?->toIso8601String(),
            'user'       => new AccountResource($user->load(['role', 'team'])),
        ], $message, $status);
    }

    private function passwordRule(): Password
    {
        return Password::min(8)->max(128)->letters()->numbers();
    }

    private function guardAttempts(string $key, int $max): void
    {
        if (RateLimiter::tooManyAttempts($key, $max)) {
            throw ValidationException::withMessages([
                'identifier' => [__('auth.throttle', ['seconds' => RateLimiter::availableIn($key)])],
            ])->status(429);
        }
    }

    private function mailCode(User $user, string $code): void
    {
        $locale = in_array($user->locale, ['en', 'ur'], true) ? $user->locale : 'en';

        try {
            Mail::raw(
                __('auth.reset_line', ['code' => $code, 'minutes' => config('rcl.reset_code.ttl_minutes')], $locale),
                fn ($m) => $m->to($user->email)->subject(__('auth.reset_subject', [], $locale))
            );
        } catch (Throwable $e) {
            report($e);
        }
    }
}
