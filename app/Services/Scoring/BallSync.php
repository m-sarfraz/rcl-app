<?php

namespace App\Services\Scoring;

use App\Http\Requests\Api\RecordBallRequest;
use App\Models\BallByBallLog;
use App\Models\CricketMatch;
use App\Models\Innings;
use App\Models\MatchSquad;
use App\Models\Player;
use App\Models\User;
use App\Services\MatchStatisticsService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

/**
 * The one way balls reach the database (v1.1).
 *
 * The phone keeps a journal of every ball it has scored, each with a stable
 * `client_uuid` and its bowling-order `sequence`, and sends whatever the
 * server hasn't acknowledged. Here each ball is handled on its own:
 *
 *   new uuid          → saved
 *   known, identical  → duplicate (acknowledged again — retries are safe)
 *   known, different  → updated (an edit made on the phone)
 *   invalid           → rejected with a reason; the rest still go through
 *   listed in deleted → deleted (undo / delete on the phone)
 *
 * With $replace the phone's list is the whole truth for the innings and any
 * other ball is removed: that is the "full resend" used when fingerprints
 * disagree. The server never closes an innings on its own; it only suggests
 * (`suggest_end`) so the scorer confirms in a popup.
 */
class BallSync
{
    public const MAX_BATCH = 600;

    private const COMPARE = [
        'sequence', 'over_number', 'ball_number', 'batsman_id', 'non_striker_id', 'bowler_id',
        'runs_scored', 'extra_runs', 'is_wide', 'is_no_ball', 'is_bye', 'is_leg_bye', 'is_penalty',
        'is_four', 'is_six', 'is_wicket', 'wicket_type', 'out_player_id', 'fielder_id', 'commentary',
    ];

    public function __construct(private readonly MatchStatisticsService $stats)
    {
    }

    /**
     * @param array<int, array<string, mixed>> $balls
     * @param string[] $deleted uuids
     */
    public function sync(Innings $innings, array $balls, array $deleted, User $user, string $source = 'live', bool $replace = false): array
    {
        $results = [];

        DB::transaction(function () use ($innings, $balls, $deleted, $user, $source, $replace, &$results) {
            // One writer per innings at a time: concurrent syncs queue here.
            $innings = Innings::whereKey($innings->id)->lockForUpdate()->firstOrFail();

            $uuids = array_values(array_filter(array_map(fn ($b) => is_array($b) ? (string) ($b['client_uuid'] ?? '') : '', $balls)));
            $existing = BallByBallLog::where('innings_id', $innings->id)->get()->keyBy('client_uuid');
            $foreign = BallByBallLog::whereIn('client_uuid', $uuids)->where('innings_id', '!=', $innings->id)->pluck('client_uuid')->flip();
            $players = $this->knownPlayers($balls);
            $nextSeq = (int) $existing->max('sequence');
            $seen = [];

            foreach ($balls as $i => $raw) {
                $uuid = is_array($raw) ? (string) ($raw['client_uuid'] ?? '') : '';
                $error = $this->problem($raw, $players, $foreign, $seen);

                if ($error) {
                    $results[] = ['uuid' => $uuid ?: null, 'index' => $i, 'status' => 'rejected', 'error' => $error];
                    continue;
                }

                $seen[$uuid] = true;
                $payload = $this->payload($innings, $raw, $user, $source, $nextSeq);
                $ball = $existing->get($uuid);

                if (! $ball) {
                    $existing->put($uuid, BallByBallLog::create($payload));
                    $results[] = ['uuid' => $uuid, 'status' => 'saved'];
                } elseif ($this->differs($ball, $payload)) {
                    $ball->fill(array_diff_key($payload, array_flip(['scored_by', 'source'])))->save();
                    $results[] = ['uuid' => $uuid, 'status' => 'updated'];
                } else {
                    $results[] = ['uuid' => $uuid, 'status' => 'duplicate'];
                }
            }

            $gone = array_values(array_unique(array_filter(array_map('strval', $deleted))));

            if ($replace) {
                $gone = array_merge($gone, $existing->keys()->diff(array_keys($seen))->filter()->values()->all());
                // Legacy balls without a uuid can't be on the phone either.
                BallByBallLog::where('innings_id', $innings->id)->whereNull('client_uuid')->delete();
            }

            if ($gone) {
                BallByBallLog::where('innings_id', $innings->id)->whereIn('client_uuid', $gone)->delete();
            }

            foreach (array_unique($gone) as $uuid) {
                $results[] = ['uuid' => $uuid, 'status' => 'deleted'];
            }

            $this->ensureInSquads($innings, $balls, $players);
            $this->stats->rebuildInnings($innings);

            CricketMatch::whereKey($innings->match_id)->update(['scoring_heartbeat_at' => now()]);
        });

        Cache::forget("live_match_{$innings->match_id}");

        return $this->state($innings->fresh('match')) + ['results' => $results];
    }

    /** What the phone needs after any write: totals, fingerprint, end suggestion. */
    public function state(Innings $innings): array
    {
        $balls = BallByBallLog::where('innings_id', $innings->id)->inOrder()->get();
        $match = $innings->match ?? CricketMatch::find($innings->match_id);

        return [
            'innings_id'  => $innings->id,
            'fingerprint' => Fingerprint::of($balls),
            'totals'      => [
                'runs'    => (int) $innings->total_runs,
                'wickets' => (int) $innings->total_wickets,
                'balls'   => (int) $innings->total_balls,
                'target'  => $innings->target ? (int) $innings->target : null,
            ],
            'is_completed' => (bool) $innings->is_completed,
            'suggest_end'  => $this->suggestEnd($match, $innings),
        ];
    }

    /** null, or why the innings looks finished: all_out | overs_complete | target_reached. */
    public function suggestEnd(CricketMatch $match, Innings $innings): ?string
    {
        $superOver = (int) $innings->innings_number >= 3;
        $wickets = $superOver ? 2 : max(1, (int) ($match->players_per_side ?: 11) - 1);
        $quota = $superOver ? 6 : (int) $match->overs_per_side * 6;

        return match (true) {
            $innings->target !== null && (int) $innings->total_runs >= (int) $innings->target => 'target_reached',
            (int) $innings->total_wickets >= $wickets => 'all_out',
            (int) $innings->total_balls >= $quota => 'overs_complete',
            default => null,
        };
    }

    private function problem(mixed $raw, array $players, $foreign, array $seen): ?string
    {
        if (! is_array($raw)) {
            return 'Not a ball.';
        }

        $v = Validator::make($raw, [
            'client_uuid'    => ['required', 'string', 'max:64', 'regex:/^[A-Za-z0-9\-]{8,64}$/'],
            'sequence'       => ['nullable', 'integer', 'min:0', 'max:100000'],
            'batsman_id'     => ['required', 'integer'],
            'non_striker_id' => ['nullable', 'integer', 'different:batsman_id'],
            'bowler_id'      => ['required', 'integer'],
            'over_number'    => ['required', 'integer', 'min:1', 'max:100'],
            'ball_number'    => ['required', 'integer', 'min:0', 'max:20'],
            'runs_scored'    => ['required', 'integer', 'min:0', 'max:12'],
            'extra_runs'     => ['required', 'integer', 'min:0', 'max:12'],
            'is_wide'        => ['boolean'], 'is_no_ball' => ['boolean'], 'is_bye' => ['boolean'],
            'is_leg_bye'     => ['boolean'], 'is_penalty' => ['boolean'], 'is_four' => ['boolean'],
            'is_six'         => ['boolean'], 'is_wicket' => ['boolean'],
            'wicket_type'    => ['nullable', Rule::in(RecordBallRequest::WICKET_TYPES)],
            'out_player_id'  => ['nullable', 'integer'],
            'fielder_id'     => ['nullable', 'integer'],
            'commentary'     => ['nullable', 'string', 'max:255'],
        ]);

        if ($v->fails()) {
            return $v->errors()->first();
        }

        $uuid = (string) $raw['client_uuid'];

        if (isset($seen[$uuid])) {
            return 'The same ball was sent twice in one batch.';
        }

        if (isset($foreign[$uuid])) {
            return 'This ball belongs to another innings.';
        }

        if ($rule = $this->cricketRule($raw)) {
            return $rule;
        }

        foreach (['batsman_id', 'non_striker_id', 'bowler_id', 'out_player_id', 'fielder_id'] as $field) {
            if (! empty($raw[$field]) && ! isset($players[(int) $raw[$field]])) {
                return "Unknown player in {$field}.";
            }
        }

        return null;
    }

    /**
     * Deliveries that cannot happen in cricket. Only real impossibilities are
     * refused — a missing detail (say, the fielder) is accepted, because a
     * refused ball is a ball that never reaches the scorecard.
     */
    private function cricketRule(array $d): ?string
    {
        $on = fn ($k) => ! empty($d[$k]);
        $runs = (int) $d['runs_scored'];
        $extras = (int) $d['extra_runs'];
        $type = (string) ($d['wicket_type'] ?? '');

        return match (true) {
            $on('is_wicket') && $type === '' => 'A wicket needs its type.',
            $on('is_wide') && $on('is_no_ball') => 'A delivery cannot be both a wide and a no-ball.',
            $on('is_bye') && $on('is_leg_bye') => 'A delivery cannot be both a bye and a leg-bye.',
            $on('is_wide') && $extras < 1 => 'A wide is worth at least one extra run.',
            $on('is_no_ball') && $extras < 1 => 'A no-ball is worth at least one extra run.',
            ($on('is_bye') || $on('is_leg_bye') || $on('is_wide')) && $runs > 0 => 'Byes, leg-byes and wides are extras, not runs off the bat.',
            $on('is_penalty') && $extras < 1 => 'A penalty award is worth at least one run.',
            $on('is_penalty') && $runs > 0 => 'A penalty is an award, not runs off the bat.',
            $on('is_penalty') && ($on('is_wide') || $on('is_no_ball') || $on('is_wicket')) => 'A penalty award is recorded on its own.',
            $on('is_wicket') && $type === 'stumped' && $on('is_no_ball') => 'A batter cannot be stumped off a no-ball.',
            $on('is_wicket') && $on('is_wide') && ! in_array($type, ['run_out', 'stumped', 'hit_wicket', 'obstructing_field'], true)
                => 'Only a run-out, stumping, hit wicket or obstruction can happen off a wide.',
            default => null,
        };
    }

    private function payload(Innings $innings, array $d, User $user, string $source, int &$nextSeq): array
    {
        $bool = fn ($k) => (bool) ($d[$k] ?? false);
        $runs = (int) $d['runs_scored'];
        $byes = $bool('is_bye') || $bool('is_leg_bye');
        $wicket = $bool('is_wicket');

        return [
            'client_uuid'    => (string) $d['client_uuid'],
            'innings_id'     => $innings->id,
            'match_id'       => $innings->match_id,
            'sequence'       => isset($d['sequence']) ? (int) $d['sequence'] : ++$nextSeq,
            'over_number'    => (int) $d['over_number'],
            'ball_number'    => (int) $d['ball_number'],
            'batsman_id'     => (int) $d['batsman_id'],
            'non_striker_id' => ! empty($d['non_striker_id']) ? (int) $d['non_striker_id'] : null,
            'bowler_id'      => (int) $d['bowler_id'],
            'runs_scored'    => $runs,
            'extra_runs'     => (int) $d['extra_runs'],
            'is_wide'        => $bool('is_wide'),
            'is_no_ball'     => $bool('is_no_ball'),
            'is_bye'         => $bool('is_bye'),
            'is_leg_bye'     => $bool('is_leg_bye'),
            'is_penalty'     => $bool('is_penalty'),
            'is_four'        => array_key_exists('is_four', $d) ? $bool('is_four') : ($runs === 4 && ! $byes),
            'is_six'         => array_key_exists('is_six', $d) ? $bool('is_six') : ($runs === 6 && ! $byes),
            'is_wicket'      => $wicket,
            'wicket_type'    => $wicket ? $d['wicket_type'] : null,
            'out_player_id'  => $wicket ? (int) ($d['out_player_id'] ?? $d['batsman_id']) : null,
            'fielder_id'     => $wicket && ! empty($d['fielder_id']) ? (int) $d['fielder_id'] : null,
            'commentary'     => isset($d['commentary']) ? mb_substr(strip_tags((string) $d['commentary']), 0, 255) : null,
            'scored_by'      => $user->id,
            'source'         => $source,
            // Running totals are recomputed by the rebuild; seed them sanely.
            'batting_team_score_after'   => 0,
            'batting_team_wickets_after' => 0,
        ];
    }

    private function differs(BallByBallLog $ball, array $payload): bool
    {
        foreach (self::COMPARE as $field) {
            $a = $ball->getAttribute($field);
            $b = $payload[$field] ?? null;

            if (is_bool($b) || is_bool($a)) {
                if ((bool) $a !== (bool) $b) {
                    return true;
                }
            } elseif ((string) $a !== (string) $b) {
                return true;
            }
        }

        return false;
    }

    /** @return array<int, true> */
    private function knownPlayers(array $balls): array
    {
        $ids = [];

        foreach ($balls as $b) {
            if (is_array($b)) {
                foreach (['batsman_id', 'non_striker_id', 'bowler_id', 'out_player_id', 'fielder_id'] as $f) {
                    if (! empty($b[$f]) && is_numeric($b[$f])) {
                        $ids[(int) $b[$f]] = true;
                    }
                }
            }
        }

        return $ids ? Player::withTrashed()->whereIn('id', array_keys($ids))->pluck('id')->flip()->map(fn () => true)->all() : [];
    }

    /**
     * No playing XI is required up front: anyone who bats, bowls or fields
     * joins the match squad of their side automatically, so scorecards and
     * "did not bat" lists stay right.
     */
    private function ensureInSquads(Innings $innings, array $balls, array $players): void
    {
        $want = [];

        foreach ($balls as $b) {
            if (! is_array($b)) {
                continue;
            }
            foreach (['batsman_id', 'non_striker_id'] as $f) {
                if (! empty($b[$f]) && isset($players[(int) $b[$f]])) {
                    $want[(int) $innings->batting_team_id][(int) $b[$f]] = true;
                }
            }
            foreach (['bowler_id', 'fielder_id'] as $f) {
                if (! empty($b[$f]) && isset($players[(int) $b[$f]])) {
                    $want[(int) $innings->bowling_team_id][(int) $b[$f]] = true;
                }
            }
        }

        // A player sits in one squad per match (unique key), whichever side.
        $have = MatchSquad::where('match_id', $innings->match_id)->pluck('player_id')->flip();

        foreach ($want as $teamId => $ids) {
            $order = MatchSquad::where('match_id', $innings->match_id)->where('team_id', $teamId)->max('batting_order') ?? 0;

            foreach (array_keys($ids) as $pid) {
                if (! isset($have[$pid])) {
                    $have[$pid] = true;
                    MatchSquad::create([
                        'match_id' => $innings->match_id, 'team_id' => $teamId, 'player_id' => $pid,
                        'batting_order' => ++$order, 'is_captain' => false, 'is_wicket_keeper' => false,
                    ]);
                }
            }
        }
    }
}
