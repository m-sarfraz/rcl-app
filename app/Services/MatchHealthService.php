<?php

namespace App\Services;

use App\Models\CricketMatch;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Finds matches whose stored numbers disagree with their own ball log, or
 * that were left half-done — the damage the pre-1.1 sync bugs could leave.
 *
 * Every check is read-only. Fixing happens in the app's Scorebook mode, which
 * edits the balls and rebuilds everything from them.
 */
class MatchHealthService
{
    public const ERROR = 'error';
    public const WARN  = 'warning';

    /**
     * @return Collection<int, array{match: CricketMatch, issues: array<int, array{level:string, code:string, message:string}>}>
     */
    public function report(?int $editionId = null): Collection
    {
        $matches = CricketMatch::with(['homeTeam:id,short_code,name', 'awayTeam:id,short_code,name', 'innings'])
            ->when($editionId, fn ($q) => $q->where('edition_id', $editionId))
            ->orderBy('scheduled_at')
            ->get();

        $ballTotals = $this->ballTotals($matches->pluck('id')->all());
        $overCounts = $this->overCounts($matches->pluck('id')->all());

        return $matches->map(function (CricketMatch $m) use ($ballTotals, $overCounts) {
            return ['match' => $m, 'issues' => $this->issuesFor($m, $ballTotals, $overCounts)];
        })->filter(fn ($row) => $row['issues'] !== [])->values();
    }

    /** @return array<int, array{level:string, code:string, message:string}> */
    public function check(CricketMatch $match): array
    {
        $match->loadMissing('innings');

        return $this->issuesFor($match, $this->ballTotals([$match->id]), $this->overCounts([$match->id]));
    }

    private function issuesFor(CricketMatch $m, array $ballTotals, array $overCounts): array
    {
        $issues = [];
        $add = function (string $level, string $code, string $message) use (&$issues) {
            $issues[] = compact('level', 'code', 'message');
        };

        $placeholder = $this->isPlaceholder($m);
        $past = $m->scheduled_at && $m->scheduled_at->lt(now()->subDay());
        $innings = $m->innings->sortBy('innings_number');

        if ($m->status === 'live' && $past) {
            $add(self::ERROR, 'stuck_live', 'Still marked live a day after it was scheduled — never finished.');
        }

        if ($m->status === 'upcoming' && $past && ! $placeholder && $innings->isEmpty()) {
            $add(self::WARN, 'never_scored', 'Scheduled date has passed and no ball was ever recorded.');
        }

        if ($m->status === 'upcoming' && $placeholder && $past) {
            $add(self::WARN, 'stale_placeholder', 'Knockout placeholder fixture (teams never filled in) — remove it or set the real teams.');
        }

        if ($m->status === 'completed' && ! $m->finalized_at) {
            $add(self::WARN, 'not_finalized', 'Marked completed but never finalized — stats may not include it.');
        }

        if ($m->status === 'live' && $innings->count() >= 2 && $innings->every(fn ($i) => $i->is_completed)) {
            $add(self::ERROR, 'needs_finalize', 'Both innings are closed but the match was never finalized.');
        }

        $quotaBalls = max(1, (int) $m->overs_per_side) * 6;

        foreach ($innings as $inn) {
            $label = $inn->innings_number >= 3 ? 'Super over' : 'Innings '.$inn->innings_number;
            $t = $ballTotals[$inn->id] ?? ['runs' => 0, 'wickets' => 0, 'legal' => 0, 'balls' => 0];
            $quota = $inn->innings_number >= 3 ? 6 : $quotaBalls;

            if ($t['balls'] === 0 && ((int) $inn->total_runs > 0 || (int) $inn->total_balls > 0)) {
                $add(self::ERROR, 'no_balls', "{$label}: shows {$inn->total_runs}/{$inn->total_wickets} but has no balls on record.");
                continue;
            }

            if ((int) $inn->total_runs !== $t['runs'] || (int) $inn->total_wickets !== $t['wickets'] || (int) $inn->total_balls !== $t['legal']) {
                $add(self::ERROR, 'totals_mismatch', sprintf(
                    '%s: saved as %d/%d in %d balls, but the balls add up to %d/%d in %d. Rebuild fixes this.',
                    $label, $inn->total_runs, $inn->total_wickets, $inn->total_balls, $t['runs'], $t['wickets'], $t['legal']
                ));
            }

            if ($t['legal'] > $quota) {
                $add(self::ERROR, 'too_many_balls', "{$label}: {$t['legal']} legal balls in a {$quota}-ball innings — extra or duplicated balls.");
            }

            $overs = $overCounts[$inn->id] ?? [];
            $lastOver = $overs ? max(array_keys($overs)) : 0;
            $bad = [];

            foreach ($overs as $over => $legal) {
                if ($legal > 6 || ($legal < 6 && $over < $lastOver)) {
                    $bad[] = "over {$over}: {$legal}";
                }
            }

            if ($bad) {
                $add(self::ERROR, 'over_ball_count', "{$label}: overs without 6 legal balls — ".implode(', ', array_slice($bad, 0, 6)).(count($bad) > 6 ? '…' : ''));
            }

            $restarts = $this->restarts[$inn->id] ?? [];
            if ($restarts) {
                $add(self::ERROR, 'ball_numbers_restart', "{$label}: ball numbers jump backwards in over ".implode(', ', array_slice($restarts, 0, 8))
                    .' — balls were probably recorded twice (the old sync bug). Compare with the scorebook.');
            }

            $gaps = $lastOver ? array_diff(range(1, $lastOver), array_keys($overs)) : [];
            if ($gaps) {
                $add(self::ERROR, 'missing_overs', "{$label}: no balls at all in over ".implode(', ', array_slice($gaps, 0, 8)).'.');
            }

            if (! $inn->is_completed && in_array($m->status, ['completed'], true)) {
                $add(self::WARN, 'innings_open', "{$label} is still open on a completed match.");
            }
        }

        return $issues;
    }

    /** @return array<int, array{runs:int, wickets:int, legal:int, balls:int}> keyed by innings id */
    private function ballTotals(array $matchIds): array
    {
        if (! $matchIds) {
            return [];
        }

        return DB::table('ball_by_ball_logs')
            ->whereIn('match_id', $matchIds)
            ->groupBy('innings_id')
            ->selectRaw("innings_id,
                SUM(runs_scored + extra_runs) runs,
                SUM(CASE WHEN is_wicket = 1 AND (wicket_type IS NULL OR wicket_type <> 'retired_hurt') THEN 1 ELSE 0 END) wickets,
                SUM(CASE WHEN is_wide = 0 AND is_no_ball = 0 AND is_penalty = 0 THEN 1 ELSE 0 END) legal,
                COUNT(*) balls")
            ->get()
            ->mapWithKeys(fn ($r) => [(int) $r->innings_id => [
                'runs' => (int) $r->runs, 'wickets' => (int) $r->wickets, 'legal' => (int) $r->legal, 'balls' => (int) $r->balls,
            ]])->all();
    }

    /** @var array<int, int[]> innings id → overs where a legal ball number went backwards */
    private array $restarts = [];

    /** @return array<int, array<int, int>> innings id → over number → legal balls */
    private function overCounts(array $matchIds): array
    {
        if (! $matchIds) {
            return [];
        }

        $this->restarts = [];
        $last = [];

        DB::table('ball_by_ball_logs')
            ->whereIn('match_id', $matchIds)
            ->where('is_wide', false)->where('is_no_ball', false)->where('is_penalty', false)
            ->orderBy('innings_id')->orderByRaw('COALESCE(sequence, 2147483647)')->orderBy('id')
            ->get(['innings_id', 'over_number', 'ball_number'])
            ->each(function ($b) use (&$last) {
                $inn = (int) $b->innings_id;
                $over = (int) $b->over_number;
                $prev = $last[$inn] ?? null;

                if ($prev && $prev[0] === $over && (int) $b->ball_number <= $prev[1]
                    && ! in_array($over, $this->restarts[$inn] ?? [], true)) {
                    $this->restarts[$inn][] = $over;
                }

                $last[$inn] = [$over, (int) $b->ball_number];
            });

        $out = [];

        DB::table('ball_by_ball_logs')
            ->whereIn('match_id', $matchIds)
            ->groupBy('innings_id', 'over_number')
            ->selectRaw('innings_id, over_number, SUM(CASE WHEN is_wide = 0 AND is_no_ball = 0 AND is_penalty = 0 THEN 1 ELSE 0 END) legal')
            ->get()
            ->each(function ($r) use (&$out) {
                $out[(int) $r->innings_id][(int) $r->over_number] = (int) $r->legal;
            });

        return $out;
    }

    private function isPlaceholder(CricketMatch $m): bool
    {
        $codes = [$m->homeTeam?->short_code, $m->awayTeam?->short_code];

        foreach ($codes as $c) {
            if ($c !== null && preg_match('/^([A-D][12]|W_(QF|SF)\d)$/', $c)) {
                return true;
            }
        }

        return false;
    }
}
