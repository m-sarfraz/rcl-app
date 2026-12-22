<?php

namespace App\Services;

use App\Models\CricketMatch;
use App\Models\Innings;
use App\Models\MatchSquad;
use App\Repositories\Interfaces\ScoringRepositoryInterface;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Match-level scoring: toss, optional line-ups, innings, finalisation and
 * rebuilds. Deliveries go through Scoring\BallSync.
 *
 * v1.1: the server never closes an innings by itself any more — the scorer
 * confirms "all out", "overs complete" and "target reached" in the app.
 */
class ScoringService
{
    public function __construct(
        private readonly ScoringRepositoryInterface $scoring,
        private readonly CalculationEngineService   $calculator,
        private readonly MatchStatisticsService     $stats,
    ) {}

    /* ── Setup ─────────────────────────────────────────────────────── */

    public function recordToss(CricketMatch $match, int $tossWinnerId, string $decision): CricketMatch
    {
        $match->update([
            'toss_winner_id' => $tossWinnerId,
            'toss_decision'  => $decision,
            'status'         => $match->status === 'upcoming' ? 'live' : $match->status,
        ]);

        Cache::forget("live_match_{$match->id}");

        return $match->fresh(['homeTeam', 'awayTeam', 'tossWinner']);
    }

    /**
     * Optional line-up for one side (the console offers it with a Skip
     * button). Players who bat or bowl join the squad automatically anyway.
     *
     * @param  array<int, array{player_id:int, batting_order?:int, is_captain?:bool, is_wicket_keeper?:bool}>  $players
     */
    public function saveSquad(CricketMatch $match, int $teamId, array $players): int
    {
        return DB::transaction(function () use ($match, $teamId, $players) {
            $ids = array_map(fn ($p) => (int) $p['player_id'], $players);

            // Keep anyone who already has balls in this match — removing them
            // would orphan their scorecard.
            $involved = DB::table('ball_by_ball_logs')->where('match_id', $match->id)
                ->selectRaw('batsman_id id')->union(DB::table('ball_by_ball_logs')->where('match_id', $match->id)->selectRaw('bowler_id id'))
                ->union(DB::table('ball_by_ball_logs')->where('match_id', $match->id)->whereNotNull('non_striker_id')->selectRaw('non_striker_id id'))
                ->pluck('id')->map(fn ($v) => (int) $v)->all();

            MatchSquad::where('match_id', $match->id)->where('team_id', $teamId)
                ->whereNotIn('player_id', array_merge($ids, $involved))->delete();

            foreach (array_values($players) as $index => $p) {
                MatchSquad::updateOrCreate(
                    ['match_id' => $match->id, 'player_id' => (int) $p['player_id']],
                    [
                        'team_id'          => $teamId,
                        'batting_order'    => (int) ($p['batting_order'] ?? $index + 1),
                        'is_captain'       => (bool) ($p['is_captain'] ?? false),
                        'is_wicket_keeper' => (bool) ($p['is_wicket_keeper'] ?? false),
                    ]
                );
            }

            return count($players);
        });
    }

    /* ── Innings ───────────────────────────────────────────────────── */

    public function startInnings(int $matchId, int $battingTeamId, int $bowlingTeamId, int $inningsNumber, ?int $target = null): Innings
    {
        return DB::transaction(function () use ($matchId, $battingTeamId, $bowlingTeamId, $inningsNumber, $target) {
            CricketMatch::whereKey($matchId)->lockForUpdate()->first();

            // A chase (2nd innings, or the super-over chase) needs one more than the innings before.
            if ($target === null && in_array($inningsNumber, [2, 4], true)) {
                $before = Innings::where('match_id', $matchId)->where('innings_number', $inningsNumber - 1)->first();
                $target = $before ? (int) $before->total_runs + 1 : null;
            }

            $existing = Innings::where('match_id', $matchId)->where('innings_number', $inningsNumber)->first();

            if ($existing) {
                // Re-opening the console must not create a duplicate.
                $existing->update([
                    'batting_team_id' => $battingTeamId,
                    'bowling_team_id' => $bowlingTeamId,
                    'target'          => $target ?? $existing->target,
                ]);

                return $existing->fresh();
            }

            // Moving on closes the earlier innings; its unsent balls can still
            // sync later (closed innings of a live match accept balls).
            Innings::where('match_id', $matchId)->where('innings_number', '<', $inningsNumber)
                ->where('is_completed', false)->update(['is_completed' => true]);

            CricketMatch::where('id', $matchId)->where('status', 'upcoming')->update(['status' => 'live']);

            return $this->scoring->createInnings([
                'match_id'        => $matchId,
                'batting_team_id' => $battingTeamId,
                'bowling_team_id' => $bowlingTeamId,
                'innings_number'  => $inningsNumber,
                'target'          => $target,
            ]);
        });
    }

    public function wicketsAvailable(CricketMatch $match, ?Innings $innings = null): int
    {
        if ($innings && (int) $innings->innings_number >= 3) {
            return 2; // super over
        }

        return max(1, (int) ($match->players_per_side ?: 11) - 1);
    }

    /* ── Live read ─────────────────────────────────────────────────── */

    public function getLiveState(int $matchId): array
    {
        return $this->scoring->getLiveMatchState($matchId);
    }

    public function requiredRunRate(?Innings $innings): float
    {
        if (! $innings || ! $innings->target) {
            return 0.00;
        }

        $match = $innings->match ?? CricketMatch::find($innings->match_id);
        $quota = (int) $innings->innings_number >= 3 ? 6 : (int) $match->overs_per_side * 6;

        return $this->calculator->requiredRunRate((int) $innings->target, (int) $innings->total_runs, max(0, $quota - (int) $innings->total_balls));
    }

    /* ── Finalisation & rebuild ────────────────────────────────────── */

    /**
     * Seal a match: rebuild every scorecard, decide the result, pick the
     * player of the match, and refresh the edition tables (top scorer, top
     * bowler, MVP, points table).
     */
    public function finalizeMatch(CricketMatch $match, array $options = []): array
    {
        return DB::transaction(function () use ($match, $options) {
            $this->stats->rebuildMatch($match);
            $match->refresh()->load(['innings', 'homeTeam', 'awayTeam']);
            $match->innings()->update(['is_completed' => true]);

            $result = $this->stats->resolveResult($match);

            $match->update([
                'status'             => 'completed',
                'winner_id'          => $result['winner_id'],
                'result_type'        => $result['result_type'],
                'result_margin'      => $result['result_margin'],
                'result_description' => $options['result_description'] ?? $result['result_description'],
                'notes'              => $options['notes'] ?? $match->notes,
                'finalized_at'       => now(),
                'finalized_by'       => $options['finalized_by'] ?? 'mobile-scorer',
            ]);

            $match->refresh();

            $motm = $options['man_of_match_player_id'] ?? $this->stats->pickManOfTheMatch($match);
            if ($motm) {
                $match->update(['man_of_match_player_id' => (string) $motm]);
                $match->refresh();
            }

            $playersTouched = $this->stats->syncEditionStatsForMatch($match);
            CricketMatch::whereKey($match->id)->update(['scoring_user_id' => null, 'scoring_heartbeat_at' => null]); // release the scorer lock
            $this->forgetCaches($match);

            return [
                'match'           => $match->fresh(['homeTeam', 'awayTeam', 'winner', 'innings']),
                'result'          => $result,
                'man_of_match_id' => $motm ? (int) $motm : null,
                'players_updated' => $playersTouched,
            ];
        });
    }

    /**
     * Recompute everything from the balls — innings totals, scorecards, and
     * for a finished match its result and the edition stats. Safe to run any
     * time; works on finalized matches (the "Rebuild match" button).
     */
    public function rebuildMatch(CricketMatch $match): array
    {
        return DB::transaction(function () use ($match) {
            $this->stats->rebuildMatch($match);
            $match->refresh()->load(['innings', 'homeTeam', 'awayTeam']);

            $result = null;

            if ($match->status === 'completed' && $match->innings->isNotEmpty()) {
                $result = $this->stats->resolveResult($match);
                $match->update([
                    'winner_id'          => $result['winner_id'],
                    'result_type'        => $result['result_type'],
                    'result_margin'      => $result['result_margin'],
                    'result_description' => $result['result_description'],
                ]);
                $this->stats->syncEditionStatsForMatch($match->fresh());
            }

            $this->forgetCaches($match);

            return ['match' => $match->fresh(['homeTeam', 'awayTeam', 'winner', 'innings']), 'result' => $result];
        });
    }

    /** Re-open a finished match for corrections; Finalize seals it again. */
    public function reopenMatch(CricketMatch $match): CricketMatch
    {
        $match->update([
            'status' => 'live', 'finalized_at' => null, 'finalized_by' => null,
            'winner_id' => null, 'result_type' => null, 'result_margin' => null, 'result_description' => null,
        ]);

        // The edition tables must stop counting the old result.
        $this->stats->syncEditionStatsForMatch($match->fresh());
        $this->forgetCaches($match);

        return $match->fresh(['homeTeam', 'awayTeam', 'innings']);
    }

    private function forgetCaches(CricketMatch $match): void
    {
        Cache::forget("live_match_{$match->id}");
        Cache::forget("points_table_{$match->edition_id}");
        $this->stats->flushEditionCaches((int) $match->edition_id);
    }
}
