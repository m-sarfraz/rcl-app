<?php

use App\Http\Controllers\Api\V1\Manage\ActionsController;
use App\Http\Controllers\Api\V1\Manage\LeagueController;
use App\Http\Controllers\Api\V1\Manage\ManageController;
use App\Http\Controllers\Api\V1\Manage\SummaryController;
use App\Manage\Registry;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Management API  —  /api/v1/manage/*
|--------------------------------------------------------------------------
| Loaded inside: app.version, auth:sanctum, app.session, idempotent.
| Reads ride the general api throttle; every write adds throttle:writes
| (and throttle:uploads where pictures can be sent). Every route names its
| permission explicitly — RouteSecurityTest checks that.
|
| Updates accept PUT/PATCH, or POST with `_method=PATCH` for multipart
| uploads (PHP does not parse multipart PATCH bodies).
*/

Route::get('options', [ActionsController::class, 'options'])->name('manage.options');

// ── Actions that aren't plain CRUD ─────────────────────────────────────
Route::middleware('throttle:writes')->group(function () {
    Route::patch('fines/{fine}/status', [ActionsController::class, 'fineStatus'])->middleware('permission:fines.status');
    Route::put('teams/{team}/squad', [ActionsController::class, 'updateSquad'])->middleware('permission:teams.edit');
    Route::put('teams/{team}/captains', [ActionsController::class, 'captains'])->middleware('permission:teams.captains');
    Route::post('editions/{edition}/current', [ActionsController::class, 'makeCurrent'])->middleware('permission:editions.edit');
    Route::put('matches/{match}/result', [ActionsController::class, 'result'])->middleware('permission:matches.result');
    Route::put('settings/meeting', [ActionsController::class, 'saveMeeting'])->middleware('permission:settings.manage');

    // Club status per edition; captains of a banned club become view-only at once.
    Route::put('teams/{team}/status', [LeagueController::class, 'setTeamStatus'])->middleware('permission:teams.status');

    // Accounts. `users.manage` is deliberately NOT in the permission catalogue,
    // so no role can hold it: only the super admin (who bypasses) passes.
    Route::post('users/{user}/access', [LeagueController::class, 'userAccess'])->middleware('permission:users.manage');

    // Tournament summary: step-by-step draft, submit, reopen.
    Route::put('summary/{edition}/steps/{step}', [SummaryController::class, 'saveStep'])->middleware('permission:editions.summarise');
    Route::post('summary/{edition}/submit', [SummaryController::class, 'submit'])->middleware('permission:editions.summarise');
    Route::post('summary/{edition}/reopen', [SummaryController::class, 'reopen'])->middleware('permission:editions.summarise');
});

Route::get('team-status', [LeagueController::class, 'teamStatuses'])->middleware('permission:teams.status');
Route::get('users', [LeagueController::class, 'users'])->middleware('permission:users.manage');
Route::get('summary/{edition}', [SummaryController::class, 'show'])->middleware('permission:editions.summarise');
Route::get('finance-ledger', [LeagueController::class, 'ledger'])->middleware('permission:finance.view|finance.manage|finance.expense');

Route::get('teams/{team}/squad', [ActionsController::class, 'squad'])
    ->middleware('permission:teams.edit|teams.captains|players.edit|scoring.players');
Route::get('settings/meeting', [ActionsController::class, 'meeting'])->middleware('permission:settings.manage');

// ── Generic CRUD, one block per module ─────────────────────────────────
foreach (Registry::all() as $key => $module) {
    $perm = $module->permissions();
    $writes = $module->images() ? ['throttle:writes', 'throttle:uploads'] : ['throttle:writes'];

    Route::prefix($key)->name("manage.{$key}.")->group(function () use ($key, $module, $perm, $writes) {
        Route::get('/', [ManageController::class, 'index'])->name('index')
            ->middleware('permission:'.$module->viewPermission())->defaults('module', $key);
        Route::get('{id}', [ManageController::class, 'show'])->name('show')->whereNumber('id')
            ->middleware('permission:'.$module->viewPermission())->defaults('module', $key);

        Route::post('/', [ManageController::class, 'store'])->name('store')
            ->middleware([...$writes, 'permission:'.$perm['create']])->defaults('module', $key);
        Route::match(['put', 'patch'], '{id}', [ManageController::class, 'update'])->name('update')->whereNumber('id')
            ->middleware([...$writes, 'permission:'.$perm['edit']])->defaults('module', $key);
        Route::delete('{id}', [ManageController::class, 'destroy'])->name('destroy')->whereNumber('id')
            ->middleware(['throttle:writes', 'permission:'.$perm['delete']])->defaults('module', $key);
    });
}
