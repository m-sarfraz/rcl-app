<?php

namespace App\Providers;

use App\Repositories\Eloquent\EditionRepository;
use App\Repositories\Eloquent\PlayerRepository;
use App\Repositories\Eloquent\ScoringRepository;
use App\Repositories\Interfaces\EditionRepositoryInterface;
use App\Repositories\Interfaces\PlayerRepositoryInterface;
use App\Repositories\Interfaces\ScoringRepositoryInterface;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(EditionRepositoryInterface::class, EditionRepository::class);
        $this->app->bind(ScoringRepositoryInterface::class, ScoringRepository::class);
        $this->app->bind(PlayerRepositoryInterface::class,  PlayerRepository::class);
    }

    public function boot(): void
    {
        Schema::defaultStringLength(191);
        Paginator::defaultView('vendor.pagination.rcl');
        Paginator::defaultSimpleView('vendor.pagination.rcl-simple');

        $this->registerRateLimiters();
    }

    /**
     * Every bucket is keyed by the signed-in user when there is one and by IP
     * otherwise. Per-user keys matter on match day: a whole ground of fans can
     * sit behind one mobile-network IP, and they must not throttle each other.
     */
    private function registerRateLimiters(): void
    {
        $by = fn (Request $request, string $bucket): string => $bucket.':'.(($uid = $request->user('sanctum')?->id) ? 'u'.$uid : 'ip'.$request->ip());

        // Public reads: generous per person, with a ceiling per IP for scrapers.
        RateLimiter::for('api', fn (Request $request) => [
            Limit::perMinute(180)->by($by($request, 'read')),
            Limit::perMinute(1500)->by('read-ip:'.$request->ip()),
        ]);

        // Sign-in, sign-up, reset — the doors that must not be brute-forced.
        // AuthController adds a tighter per-identifier limit on top.
        RateLimiter::for('auth', fn (Request $request) => [
            Limit::perMinute(10)->by('auth-ip:'.$request->ip()),
            Limit::perHour(60)->by('auth-ip-h:'.$request->ip()),
        ]);

        // Management writes from the app.
        RateLimiter::for('writes', fn (Request $request) =>
            Limit::perMinute(60)->by($by($request, 'write'))
        );

        RateLimiter::for('uploads', fn (Request $request) =>
            Limit::perMinute(15)->by($by($request, 'upload'))
        );

        // Ball-by-ball bursts hard during an over and the sync worker replays
        // queues — high enough that a real scorer never notices.
        RateLimiter::for('scoring-write', fn (Request $request) =>
            Limit::perMinute(600)->by($by($request, 'score'))
        );

        RateLimiter::for('votes', fn (Request $request) =>
            Limit::perMinute(20)->by($by($request, 'vote'))
        );

        // Web dashboard login form: per account+IP, and per IP.
        RateLimiter::for('login', fn (Request $request) => [
            Limit::perMinute(5)->by('web-login:'.$request->ip().'|'.mb_strtolower((string) $request->input('email'))),
            Limit::perMinute(20)->by('web-login-ip:'.$request->ip()),
        ]);

        // The retired passkey endpoint now only answers "update the app".
        RateLimiter::for('scoring-verify', fn (Request $request) =>
            Limit::perMinute(10)->by($request->ip())
        );
    }
}
