<?php

use App\Http\Controllers\Api\V1\AuthController;
use App\Http\Controllers\Api\V1\DisciplineController;
use App\Http\Controllers\Api\V1\EditionController;
use App\Http\Controllers\Api\V1\HomeController;
use App\Http\Controllers\Api\V1\MatchController;
use App\Http\Controllers\Api\V1\PlayerController;
use App\Http\Controllers\Api\V1\PollController;
use App\Http\Controllers\Api\V1\ScoringController;
use App\Http\Controllers\Api\V1\StatsController;
use App\Http\Controllers\Api\V1\TeamController;
use App\Http\Controllers\Api\V1\VccController;
use App\Support\ApiResponse;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| RCL Mobile API (v1)
|--------------------------------------------------------------------------
| Every response comes back in the ApiResponse envelope:
|   { success, message?, data, meta?, errors?, code? }
|
| Tiers:
|   • public   — read-only league data, open to guests
|   • auth     — sign up / sign in / account
|   • manage   — every create/edit/delete, each behind its permission
|   • scoring  — the console, behind scoring permissions
|
| Deny by default: every non-GET route outside `auth/*` (sign-in itself)
| requires a token and a permission. tests/Feature/RouteSecurityTest.php
| fails the build if one slips through.
*/

Route::prefix('v1')->middleware('throttle:api')->group(function () {

    /* ── Discovery ─────────────────────────────────────────────── */
    Route::get('/', fn () => ApiResponse::success([
        'api'             => 'Royal Champions League',
        'version'         => 'v1',
        'min_app_version' => config('rcl.min_app_version'),
    ]));

    Route::get('health', fn () => ApiResponse::success([
        'status'          => 'ok',
        'time'            => now()->toIso8601String(),
        'min_app_version' => config('rcl.min_app_version'),
        'download_url'    => config('rcl.app_download_url'),
    ]));

    /* ── Home & config ─────────────────────────────────────────── */
    Route::get('home',     [HomeController::class, 'index']);
    Route::get('ticker',   [HomeController::class, 'ticker']);
    Route::get('settings', [HomeController::class, 'settings']);

    /* ── Fixtures & scorecards ─────────────────────────────────── */
    Route::get('schedule',                   [MatchController::class, 'index']);
    Route::get('matches',                    [MatchController::class, 'index']);
    Route::get('matches/{match}',            [MatchController::class, 'show']);
    Route::get('matches/{match}/live',       [MatchController::class, 'live']);
    Route::get('matches/{match}/commentary', [MatchController::class, 'commentary']);

    /* ── Editions ──────────────────────────────────────────────── */
    Route::get('editions',                        [EditionController::class, 'index']);
    Route::get('editions/{edition}',              [EditionController::class, 'show']);
    Route::get('editions/{edition}/points-table', [EditionController::class, 'pointsTable']);
    Route::get('editions/{edition}/leaderboards', [EditionController::class, 'leaderboards']);
    Route::get('editions/{edition}/summary',      [\App\Http\Controllers\Api\V1\Manage\SummaryController::class, 'public']);

    /* ── Teams & players ───────────────────────────────────────── */
    Route::get('teams',            [TeamController::class, 'index']);
    Route::get('teams/{team}',     [TeamController::class, 'show']);
    Route::get('players',          [PlayerController::class, 'index']);
    Route::get('players/{player}', [PlayerController::class, 'show']);
    Route::get('players/{player}/profile', [\App\Http\Controllers\Api\V1\BroadcastController::class, 'profile']);

    /* ── Statistics ────────────────────────────────────────────── */
    Route::get('stats',        [StatsController::class, 'index']);
    Route::get('leaderboards', [StatsController::class, 'index']);

    /* ── Player governance ─────────────────────────────────────── */
    Route::get('bans',           [DisciplineController::class, 'bans']);
    Route::get('fines',          [DisciplineController::class, 'fines']);
    Route::get('suspensions',    [DisciplineController::class, 'suspensions']);
    Route::get('captains',       [DisciplineController::class, 'captains']);
    Route::get('demerit-points', [DisciplineController::class, 'demeritPoints']);

    /* ── VCC & sponsors ────────────────────────────────────────── */
    Route::get('vcc',      [VccController::class, 'index']);
    Route::get('meetings',      [\App\Http\Controllers\Api\V1\MeetingController::class, 'index']);
    Route::get('meetings/{id}', [\App\Http\Controllers\Api\V1\MeetingController::class, 'show'])->whereNumber('id');
    Route::get('sponsors', [VccController::class, 'sponsors']);

    /* ── Fan polls — voting needs an account, one vote each ───── */
    Route::get('polls/{poll}', [PollController::class, 'show']);
    Route::middleware(['app.version', 'auth:sanctum', 'app.session', 'throttle:votes'])->group(function () {
        Route::post('polls/{poll}/vote', [PollController::class, 'vote']);
        Route::post('poll/{poll}/vote',  [PollController::class, 'vote']);
    });

    /*
    |----------------------------------------------------------------
    | Accounts
    |----------------------------------------------------------------
    */
    Route::prefix('auth')->middleware('app.version')->group(function () {
        Route::middleware('throttle:auth')->group(function () {
            Route::post('register', [AuthController::class, 'register']);
            Route::post('login',    [AuthController::class, 'login']);
            Route::post('google',   [AuthController::class, 'google']);
            Route::post('forgot',   [AuthController::class, 'forgot']);
            Route::post('reset',    [AuthController::class, 'reset']);
        });

        Route::middleware(['auth:sanctum', 'app.session'])->group(function () {
            Route::get('me', [AuthController::class, 'me']);

            Route::middleware('throttle:writes')->group(function () {
                Route::patch('me',     [AuthController::class, 'updateProfile']);
                Route::delete('me',    [AuthController::class, 'destroy']);
                Route::put('phone',    [AuthController::class, 'updatePhone']);
                Route::put('password', [AuthController::class, 'changePassword']);
                Route::post('logout',  [AuthController::class, 'logout']);
            });
        });
    });

    /*
    |----------------------------------------------------------------
    | Management — every create/edit/delete, each behind a permission
    |----------------------------------------------------------------
    */
    // Director panel — what the stream graphics show.
    Route::prefix('broadcast')
        ->middleware(['app.version', 'auth:sanctum', 'app.session', 'permission:broadcast.control'])
        ->group(function () {
            Route::get('matches/{match}', [\App\Http\Controllers\Api\V1\BroadcastController::class, 'show']);
            Route::put('matches/{match}', [\App\Http\Controllers\Api\V1\BroadcastController::class, 'update'])->middleware('throttle:writes');
        });

    Route::prefix('manage')
        ->middleware(['app.version', 'auth:sanctum', 'app.session', 'idempotent'])
        ->group(base_path('routes/manage.php'));

    /*
    |----------------------------------------------------------------
    | Scoring — signed-in users holding scoring permissions
    |----------------------------------------------------------------
    */
    Route::prefix('scoring')->group(function () {

        // Pre-1.1 builds unlock scoring with the old shared passkey. That
        // door is closed: they now get "please update the app".
        Route::post('verify', [ScoringController::class, 'verify'])->middleware('throttle:scoring-verify');

        Route::middleware(['app.version', 'auth:sanctum', 'app.session', 'throttle:scoring-write', 'permission:scoring.score|scoring.edit'])
            ->group(base_path('routes/scoring.php'));
    });
});

/* Anything else under /api resolves to a JSON 404, never an HTML error page. */
Route::fallback(fn () => ApiResponse::error('Endpoint not found.', 404, [], 'not_found'));
