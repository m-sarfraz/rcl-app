<?php

namespace App\Services\Scoring;

use App\Models\CricketMatch;
use App\Models\User;
use App\Support\ApiResponse;
use App\Support\Audit;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Facades\DB;

/**
 * Who may write to a match's scoring, and the single-active-scorer lock.
 *
 * - A live or upcoming match: anyone with scoring.score (or scoring.edit).
 *   Closed innings of a live match still accept balls, so a phone that was
 *   offline can always deliver what it scored.
 * - A completed, abandoned or postponed match: scoring.edit only (scorebook
 *   corrections, rebuilds).
 * - One scorer at a time: the console claims the match and keeps it with a
 *   heartbeat; a second phone is refused (423) until the first has been quiet
 *   for LOCK_SECONDS, or someone with scoring.edit takes over.
 */
class ScoringGuard
{
    public const LOCK_SECONDS = 120;

    public function ensureCanWrite(User $user, CricketMatch $match): void
    {
        if (in_array($match->status, ['upcoming', 'live'], true)) {
            return;
        }

        if (! $user->hasPermission('scoring.edit')) {
            throw new HttpResponseException(ApiResponse::error(
                'This match is closed. Correcting it needs the “Correct scoring” permission.', 403, [], 'needs_edit_permission'
            ));
        }
    }

    /** Take or keep the lock; refuse when another scorer holds it. */
    public function ensureLock(User $user, CricketMatch $match): void
    {
        $this->claim($user, $match, false);
    }

    /** @return array{holder: array{id:int, name:string}|null, took_over: bool} */
    public function claim(User $user, CricketMatch $match, bool $force): array
    {
        return DB::transaction(function () use ($user, $match, $force) {
            $row = CricketMatch::whereKey($match->id)->lockForUpdate()->first(['id', 'scoring_user_id', 'scoring_heartbeat_at']);
            $holder = $row->scoring_user_id;
            $fresh = $row->scoring_heartbeat_at && now()->diffInSeconds($row->scoring_heartbeat_at, true) < self::LOCK_SECONDS;
            $tookOver = false;

            if ($holder && (int) $holder !== $user->id && $fresh) {
                if (! $force || ! $user->hasPermission('scoring.edit')) {
                    $name = User::whereKey($holder)->value('name') ?? 'another scorer';

                    throw new HttpResponseException(ApiResponse::error(
                        "{$name} is scoring this match right now. Only one phone can score at a time.",
                        423, ['holder' => [$name]], 'scoring_locked'
                    ));
                }

                $tookOver = true;
                Audit::log('scoring_takeover', $match, "{$user->name} took over scoring", ['from_user_id' => (int) $holder]);
            }

            CricketMatch::whereKey($match->id)->update(['scoring_user_id' => $user->id, 'scoring_heartbeat_at' => now()]);

            return ['holder' => ['id' => $user->id, 'name' => $user->name], 'took_over' => $tookOver];
        });
    }

    public function release(User $user, CricketMatch $match): void
    {
        CricketMatch::whereKey($match->id)->where('scoring_user_id', $user->id)
            ->update(['scoring_user_id' => null, 'scoring_heartbeat_at' => null]);
    }
}
