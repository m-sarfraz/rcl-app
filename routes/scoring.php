<?php

use App\Http\Controllers\Api\V1\ScoringController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Scoring console API  —  /api/v1/scoring/*
|--------------------------------------------------------------------------
| Loaded inside: app.version, auth:sanctum, app.session, throttle:scoring-write,
| permission:scoring.score|scoring.edit. Finer permissions per route below;
| ScoringGuard adds the per-match rules (closed matches need scoring.edit)
| and the single-active-scorer lock on every write.
*/

Route::get('session', [ScoringController::class, 'session']);
Route::get('matches', [ScoringController::class, 'matches']);

Route::prefix('matches/{match}')->group(function () {
    Route::get('setup',            [ScoringController::class, 'setup']);
    Route::get('state',            [ScoringController::class, 'state']);
    Route::get('health',           [ScoringController::class, 'health']);
    Route::get('finalize-preview', [ScoringController::class, 'finalizePreview']);

    Route::post('claim',     [ScoringController::class, 'claim']);
    Route::post('heartbeat', [ScoringController::class, 'claim']);
    Route::post('release',   [ScoringController::class, 'release']);

    Route::post('toss',         [ScoringController::class, 'toss']);
    Route::patch('settings',    [ScoringController::class, 'settings']);
    Route::post('squad',        [ScoringController::class, 'saveSquad']);
    Route::post('quick-player', [ScoringController::class, 'addQuickPlayer'])->middleware('permission:scoring.players');
    Route::post('innings',      [ScoringController::class, 'startInnings']);

    Route::post('finalize', [ScoringController::class, 'finalize'])->middleware('permission:scoring.finalize');
    Route::post('abandon',  [ScoringController::class, 'abandon'])->middleware('permission:scoring.abandon');
    Route::post('rebuild',  [ScoringController::class, 'rebuild'])->middleware('permission:scoring.edit');
    Route::post('reopen',   [ScoringController::class, 'reopen'])->middleware('permission:scoring.edit');
});

Route::prefix('innings/{innings}')->group(function () {
    Route::post('sync',      [ScoringController::class, 'sync']);
    Route::post('sync-full', [ScoringController::class, 'syncFull']);
    Route::post('balls',     [ScoringController::class, 'recordBall']);
    Route::delete('balls/last',   [ScoringController::class, 'undoBall']);
    Route::put('balls/{uuid}',    [ScoringController::class, 'updateBall']);
    Route::delete('balls/{uuid}', [ScoringController::class, 'deleteBall']);

    Route::patch('/',     [ScoringController::class, 'updateInnings'])->middleware('permission:scoring.edit');
    Route::post('end',    [ScoringController::class, 'endInnings']);
    Route::post('reopen', [ScoringController::class, 'reopenInnings']);
});
