<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\FinalizeMatchRequest;
use App\Http\Requests\Api\SaveSquadRequest;
use App\Http\Requests\Api\StartInningsRequest;
use App\Http\Requests\Api\TossRequest;
use App\Http\Resources\BallResource;
use App\Http\Resources\InningsResource;
use App\Http\Resources\MatchDetailResource;
use App\Http\Resources\MatchResource;
use App\Http\Resources\PlayerResource;
use App\Models\BallByBallLog;
use App\Models\CricketMatch;
use App\Models\Innings;
use App\Models\MatchCorrection;
use App\Models\MatchSquad;
use App\Models\Player;
use App\Models\PlayerEditionTeam;
use App\Services\MatchHealthService;
use App\Services\MatchStatisticsService;
use App\Services\Scoring\BallSync;
use App\Services\Scoring\Fingerprint;
use App\Services\Scoring\ScoringGuard;
use App\Services\ScoringService;
use App\Support\ApiResponse;
use App\Support\Audit;
use App\Support\Overs;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * The scoring console API (signed-in users with scoring permissions).
 *
 * Balls travel through one path, BallSync: each is acknowledged by uuid,
 * edits and undo are by uuid, and every reply carries the innings
 * fingerprint so the phone can prove nothing went missing before Finalize.
 */
class ScoringController extends Controller
{
    public function __construct(
        private readonly ScoringService $scoring,
        private readonly MatchStatisticsService $stats,
        private readonly BallSync $sync,
        private readonly ScoringGuard $guard,
    ) {}

    /* ══ Access ═══════════════════════════════════════════════════════ */

    /** The shared passkey was retired in v1.1 — old builds are told to update. */
    public function verify(): JsonResponse
    {
        return ApiResponse::error(__('auth.update_required'), 426, [
            'min_version'  => [config('rcl.min_app_version')],
            'download_url' => [config('rcl.app_download_url')],
        ], 'app_update_required');
    }

    public function session(Request $request): JsonResponse
    {
        $user = $request->user();

        return ApiResponse::success([
            'valid'       => true,
            'user'        => ['id' => $user->id, 'name' => $user->name],
            'permissions' => array_values(array_filter(
                $user->isSuperAdmin() ? \App\Support\Permissions::all() : $user->permissionNames(),
                fn ($p) => str_starts_with($p, 'scoring.') || str_starts_with($p, 'broadcast.')
            )),
        ]);
    }

    /* ══ Match selection ══════════════════════════════════════════════ */

    /**
     * Live and upcoming matches. With ?scope=all (scoring.edit) also the
     * finished ones of the edition, each with its health issue count — the
     * list Scorebook mode works from.
     */
    public function matches(Request $request, MatchHealthService $health): JsonResponse
    {
        $all = $request->query('scope') === 'all' && $request->user()->hasPermission('scoring.edit');

        $query = CricketMatch::with(['homeTeam', 'awayTeam', 'edition', 'innings']);

        if ($all) {
            $editionId = $request->integer('edition_id') ?: \App\Manage\Roster::currentEditionId();
            $query->where('edition_id', $editionId)->orderBy('scheduled_at');
            $issues = $health->report($editionId)->mapWithKeys(fn ($row) => [$row['match']->id => count($row['issues'])]);
        } else {
            $query->whereIn('status', ['upcoming', 'live'])
                ->orderByRaw("FIELD(status,'live','upcoming')")->orderBy('scheduled_at');
            $issues = collect();
        }

        $matches = $query->get();

        return ApiResponse::success($matches->map(fn ($m) => array_merge(
            (new MatchResource($m))->resolve($request),
            ['players_per_side' => (int) $m->players_per_side, 'health_issues' => (int) ($issues[$m->id] ?? 0)]
        )));
    }

    /** Everything the console needs: match, both full squads, line-ups, innings. */
    public function setup(CricketMatch $match): JsonResponse
    {
        $match->load(['homeTeam', 'awayTeam', 'edition', 'innings.battingTeam', 'innings.bowlingTeam']);

        return ApiResponse::success([
            'match'            => new MatchDetailResource($match),
            'players_per_side' => (int) $match->players_per_side,
            'home_squad'       => $this->availablePlayers($match, (int) $match->home_team_id),
            'away_squad'       => $this->availablePlayers($match, (int) $match->away_team_id),
            'named_xi'         => $this->namedXI($match),
            'innings'          => InningsResource::collection($match->innings->sortBy('innings_number')->values()),
            'current_innings'  => $this->currentInnings($match)?->id,
            'wickets_available' => [
                (string) $match->home_team_id => $this->scoring->wicketsAvailable($match),
                (string) $match->away_team_id => $this->scoring->wicketsAvailable($match),
            ],
            'lock' => $this->lockInfo($match),
        ]);
    }

    /**
     * Full authoritative state, every innings with its balls and
     * fingerprint — how a phone resumes, or rebuilds its journal.
     */
    public function state(CricketMatch $match): JsonResponse
    {
        $match->load([
            'homeTeam', 'awayTeam', 'edition',
            'innings' => fn ($q) => $q->orderBy('innings_number'),
            'innings.battingTeam', 'innings.bowlingTeam',
            'innings.battingScorecards' => fn ($q) => $q->orderBy('batting_position'),
            'innings.battingScorecards.player', 'innings.bowlingScorecards.player',
        ]);

        $current = $this->currentInnings($match);
        $ballsByInnings = BallByBallLog::where('match_id', $match->id)->inOrder()->get()->groupBy('innings_id');

        $innings = $match->innings->map(function (Innings $inn) use ($ballsByInnings, $match) {
            $balls = $ballsByInnings->get($inn->id, collect());

            return array_merge((new InningsResource($inn))->resolve(request()), [
                'balls'       => BallResource::collection($balls)->resolve(request()),
                'fingerprint' => Fingerprint::of($balls),
                'suggest_end' => $this->sync->suggestEnd($match, $inn),
            ]);
        });

        return ApiResponse::success([
            'match'             => new MatchDetailResource($match),
            'players_per_side'  => (int) $match->players_per_side,
            'named_xi'          => $this->namedXI($match),
            'innings'           => $innings,
            'current_innings'   => $current ? new InningsResource($current) : null,
            // Legacy keys, kept for builds that only read the current innings.
            'balls'             => BallResource::collection($current ? $ballsByInnings->get($current->id, collect()) : collect()),
            'overs_display'     => $current ? Overs::display((int) $current->total_balls) : '0.0',
            'required_run_rate' => $current ? $this->scoring->requiredRunRate($current) : 0.0,
            'lock'              => $this->lockInfo($match),
        ]);
    }

    /* ══ Scorer lock ══════════════════════════════════════════════════ */

    public function claim(Request $request, CricketMatch $match): JsonResponse
    {
        $this->guard->ensureCanWrite($request->user(), $match);
        $out = $this->guard->claim($request->user(), $match, $request->boolean('force'));

        return ApiResponse::success($out + ['lock_seconds' => ScoringGuard::LOCK_SECONDS], $out['took_over'] ? 'You are now scoring this match.' : null);
    }

    public function release(Request $request, CricketMatch $match): JsonResponse
    {
        $this->guard->release($request->user(), $match);

        return ApiResponse::success(null);
    }

    /* ══ Setup writes ═════════════════════════════════════════════════ */

    public function toss(TossRequest $request, CricketMatch $match): JsonResponse
    {
        $this->writable($request, $match);

        $updated = $this->scoring->recordToss($match, $request->integer('toss_winner_id'), $request->string('decision')->toString());

        return ApiResponse::success(new MatchResource($updated), 'Toss recorded.');
    }

    /** Players per side and overs. Before the first ball any scorer; after, scoring.edit. */
    public function settings(Request $request, CricketMatch $match): JsonResponse
    {
        $this->writable($request, $match);

        $data = $request->validate([
            'players_per_side' => ['sometimes', 'integer', 'min:2', 'max:15'],
            'overs_per_side'   => ['sometimes', 'integer', 'min:1', 'max:50'],
        ]);

        if ($match->ballByBallLogs()->exists() && ! $request->user()->hasPermission('scoring.edit')) {
            return ApiResponse::error('Scoring has started — changing this needs the “Correct scoring” permission.', 403, [], 'needs_edit_permission');
        }

        $match->update($data);

        return ApiResponse::success(['players_per_side' => (int) $match->players_per_side, 'overs_per_side' => (int) $match->overs_per_side], 'Saved.');
    }

    /** Optional line-up (the console has a Skip button). */
    public function saveSquad(SaveSquadRequest $request, CricketMatch $match): JsonResponse
    {
        $this->writable($request, $match);

        $teamId  = $request->integer('team_id');
        $players = $request->input('players');

        $blocked = Player::whereIn('id', collect($players)->pluck('player_id'))
            ->with(['fines', 'suspensions'])->get()
            ->map(fn ($p) => ['player_id' => $p->id, 'name' => $p->name, 'reason' => $p->ineligibilityReason()])
            ->filter(fn ($row) => $row['reason'] !== null)->values();

        if ($blocked->isNotEmpty()) {
            return ApiResponse::error('One or more selected players are not eligible.', 422, ['ineligible' => $blocked->all()], 'ineligible_players');
        }

        $count = $this->scoring->saveSquad($match, $teamId, $players);

        return ApiResponse::success(['team_id' => $teamId, 'saved' => $count, 'named_xi' => $this->namedXI($match->fresh())], 'Line-up saved.');
    }

    /** Add a new player to a side mid-match (scoring.players). */
    public function addQuickPlayer(Request $request, CricketMatch $match): JsonResponse
    {
        $this->writable($request, $match);

        $validated = $request->validate([
            'team_id'       => ['required', 'integer', Rule::in([$match->home_team_id, $match->away_team_id])],
            'name'          => ['required', 'string', 'min:2', 'max:100'],
            'role'          => ['nullable', 'string', 'in:batsman,bowler,all_rounder,wicket_keeper'],
            'jersey_number' => ['nullable', 'integer', 'min:0', 'max:999'],
        ]);

        $teamId = (int) $validated['team_id'];
        $role   = $validated['role'] ?? 'all_rounder';

        $player = Player::create([
            'name' => trim(strip_tags($validated['name'])), 'role' => $role,
            'jersey_number' => $validated['jersey_number'] ?? null, 'is_active' => true,
            'batting_style' => 'right_hand', 'bowling_style' => 'none', 'bowling_action_status' => 'legal',
        ]);

        if ($match->edition_id) {
            PlayerEditionTeam::firstOrCreate(['player_id' => $player->id, 'team_id' => $teamId, 'edition_id' => $match->edition_id]);
        }

        $order = (int) MatchSquad::where('match_id', $match->id)->where('team_id', $teamId)->max('batting_order');
        MatchSquad::create([
            'match_id' => $match->id, 'team_id' => $teamId, 'player_id' => $player->id,
            'batting_order' => $order + 1, 'is_captain' => false, 'is_wicket_keeper' => $role === 'wicket_keeper',
        ]);

        return ApiResponse::created([
            'player' => array_merge((new PlayerResource($player))->resolve($request), [
                'is_eligible' => true, 'ineligibility_reason' => null, 'roster_jersey' => $player->jersey_number,
            ]),
            'squad_member' => [
                'player_id' => $player->id, 'name' => $player->name, 'role' => $player->role,
                'batting_order' => $order + 1, 'is_captain' => false, 'is_wicket_keeper' => $role === 'wicket_keeper',
            ],
            'named_xi' => $this->namedXI($match->fresh()),
        ], "Player {$player->name} added.");
    }

    public function startInnings(StartInningsRequest $request, CricketMatch $match): JsonResponse
    {
        $this->writable($request, $match);

        $inningsNumber = $request->integer('innings_number');
        $target        = $request->input('target');

        // Innings 2 chases innings 1; the second super over chases the first.
        if ($target === null && in_array($inningsNumber, [2, 4], true)) {
            $chasing = $match->innings()->where('innings_number', $inningsNumber - 1)->first();
            $target = $chasing ? (int) $chasing->total_runs + 1 : null;
        }

        if ($inningsNumber >= 3) {
            $match->update(['is_super_over' => true]);
        }

        $innings = $this->scoring->startInnings($match->id, $request->integer('batting_team_id'), $request->integer('bowling_team_id'), $inningsNumber, $target);

        return ApiResponse::created(new InningsResource($innings->load(['battingTeam', 'bowlingTeam'])), 'Innings started.');
    }

    /** Change batting/bowling side or target of an innings (scoring.edit). */
    public function updateInnings(Request $request, Innings $innings): JsonResponse
    {
        $match = $innings->match;
        $this->writable($request, $match);

        $teams = [$match->home_team_id, $match->away_team_id];
        $data = $request->validate([
            'batting_team_id' => ['sometimes', 'integer', Rule::in($teams)],
            'bowling_team_id' => ['sometimes', 'integer', Rule::in($teams), 'different:batting_team_id'],
            'target'          => ['sometimes', 'nullable', 'integer', 'min:1', 'max:999'],
        ]);

        $innings->update($data);
        $this->stats->rebuildInnings($innings);

        return ApiResponse::success(new InningsResource($innings->fresh(['battingTeam', 'bowlingTeam'])), 'Innings updated.');
    }

    /** The scorer confirmed the innings is over (all out / overs / target / declared). */
    public function endInnings(Request $request, Innings $innings): JsonResponse
    {
        $this->writable($request, $innings->match);

        $data = $request->validate(['fingerprint' => ['nullable', 'string', 'size:8']]);

        if (! empty($data['fingerprint']) && ! $this->inSync($innings, $data['fingerprint'])) {
            return $this->notInSync([$innings]);
        }

        $innings->update(['is_completed' => true]);

        return ApiResponse::success($this->sync->state($innings->fresh('match')), 'Innings ended.');
    }

    public function reopenInnings(Request $request, Innings $innings): JsonResponse
    {
        $this->writable($request, $innings->match);
        $innings->update(['is_completed' => false]);

        return ApiResponse::success($this->sync->state($innings->fresh('match')), 'Innings reopened.');
    }

    /* ══ Balls ════════════════════════════════════════════════════════ */

    /**
     * The phone's sync: new, changed and deleted balls in one call, each
     * acknowledged by uuid. `replace: true` makes the list the whole truth
     * for the innings (full resend after a fingerprint mismatch).
     */
    public function sync(Request $request, Innings $innings): JsonResponse
    {
        $this->writable($request, $innings->match);

        $data = $request->validate([
            'balls'     => ['present', 'array', 'max:'.BallSync::MAX_BATCH],
            'deleted'   => ['sometimes', 'array', 'max:'.BallSync::MAX_BATCH],
            'deleted.*' => ['string', 'max:64'],
            'replace'   => ['sometimes', 'boolean'],
            'source'    => ['sometimes', Rule::in(['live', 'scorebook'])],
        ]);

        $out = $this->sync->sync(
            $innings, $data['balls'], $data['deleted'] ?? [], $request->user(),
            $data['source'] ?? 'live', (bool) ($data['replace'] ?? false)
        );

        if (! empty($data['replace'])) {
            Audit::log('innings_resent', $innings, "Full resend of innings {$innings->innings_number}", ['balls' => count($data['balls'])]);
        }

        return ApiResponse::success($out);
    }

    /** Legacy single-ball endpoint — same path as sync. */
    public function recordBall(Request $request, Innings $innings): JsonResponse
    {
        $this->writable($request, $innings->match);

        $ball = $request->all();
        $ball['client_uuid'] ??= (string) \Illuminate\Support\Str::uuid();
        $out = $this->sync->sync($innings, [$ball], [], $request->user());

        $result = $out['results'][0] ?? null;
        if (($result['status'] ?? null) === 'rejected') {
            return ApiResponse::error($result['error'], 422, ['ball' => [$result['error']]], 'ball_rejected');
        }

        return ApiResponse::created($out, 'Ball recorded.');
    }

    /** Legacy full replace — now the same as sync with replace. */
    public function syncFull(Request $request, Innings $innings): JsonResponse
    {
        $request->merge(['replace' => true]);

        return $this->sync($request, $innings);
    }

    /** Edit one ball by uuid (fields not sent keep their value). */
    public function updateBall(Request $request, Innings $innings, string $uuid): JsonResponse
    {
        $this->writable($request, $innings->match);

        $ball = BallByBallLog::where('innings_id', $innings->id)->where('client_uuid', $uuid)->first();
        if (! $ball) {
            return ApiResponse::error('Delivery not found.', 404, [], 'ball_not_found');
        }

        $fields = ['sequence', 'over_number', 'ball_number', 'batsman_id', 'non_striker_id', 'bowler_id', 'runs_scored', 'extra_runs',
            'is_wide', 'is_no_ball', 'is_bye', 'is_leg_bye', 'is_penalty', 'is_four', 'is_six', 'is_wicket', 'wicket_type',
            'out_player_id', 'fielder_id', 'commentary'];

        $merged = array_merge($ball->only($fields), $request->only($fields), ['client_uuid' => $uuid]);
        $out = $this->sync->sync($innings, [$merged], [], $request->user(), (string) ($ball->source ?: 'live'));

        $result = $out['results'][0] ?? null;
        if (($result['status'] ?? null) === 'rejected') {
            return ApiResponse::error($result['error'], 422, ['ball' => [$result['error']]], 'ball_rejected');
        }

        return ApiResponse::success($out + ['ball' => new BallResource($ball->fresh())], 'Delivery updated.');
    }

    public function deleteBall(Request $request, Innings $innings, string $uuid): JsonResponse
    {
        $this->writable($request, $innings->match);

        return ApiResponse::success($this->sync->sync($innings, [], [$uuid], $request->user()), 'Delivery deleted.');
    }

    /** Legacy undo: the last ball in bowling order. */
    public function undoBall(Request $request, Innings $innings): JsonResponse
    {
        $this->writable($request, $innings->match);

        $last = BallByBallLog::where('innings_id', $innings->id)->inOrder('desc')->first();
        if (! $last) {
            return ApiResponse::error('There is nothing left to undo in this innings.', 422, [], 'nothing_to_undo');
        }

        if (! $last->client_uuid) {
            $last->update(['client_uuid' => (string) \Illuminate\Support\Str::uuid()]);
        }

        return ApiResponse::success($this->sync->sync($innings, [], [$last->client_uuid], $request->user()), 'Last ball undone.');
    }

    /* ══ Health, rebuild, finalize ════════════════════════════════════ */

    /** Gap finder for Scorebook mode: issues plus an over-by-over table. */
    public function health(CricketMatch $match, MatchHealthService $health): JsonResponse
    {
        $match->load(['innings' => fn ($q) => $q->orderBy('innings_number')]);
        $balls = BallByBallLog::where('match_id', $match->id)->with('bowler:id,name')->inOrder()->get()->groupBy('innings_id');

        return ApiResponse::success([
            'issues'  => $health->check($match),
            'innings' => $match->innings->map(function (Innings $inn) use ($balls) {
                $overs = $balls->get($inn->id, collect())->groupBy('over_number')->map(fn ($o, $n) => [
                    'over'   => (int) $n,
                    'legal'  => $o->where('is_wide', false)->where('is_no_ball', false)->where('is_penalty', false)->count(),
                    'balls'  => $o->count(),
                    'runs'   => (int) $o->sum(fn ($b) => $b->runs_scored + $b->extra_runs),
                    'wickets' => $o->where('is_wicket', true)->count(),
                    'bowler' => $o->first()->bowler?->name,
                ])->sortKeys()->values();

                return ['innings_id' => $inn->id, 'innings_number' => (int) $inn->innings_number, 'overs' => $overs];
            }),
        ]);
    }

    public function rebuild(Request $request, CricketMatch $match, MatchHealthService $health): JsonResponse
    {
        $out = $this->scoring->rebuildMatch($match);
        Audit::log('match_rebuilt', $match, "Match #{$match->match_number} rebuilt from its balls");

        return ApiResponse::success([
            'match'  => new MatchResource($out['match']),
            'result' => $out['result'],
            'issues' => $health->check($out['match']),
        ], 'Match rebuilt from its balls.');
    }

    public function reopen(Request $request, CricketMatch $match): JsonResponse
    {
        if (! in_array($match->status, ['completed', 'abandoned', 'postponed'], true)) {
            return ApiResponse::error('This match is already open.', 409, [], 'already_open');
        }

        $reason = $request->validate(['reason' => ['required', 'string', 'min:5', 'max:500']])['reason'];
        $before = MatchCorrection::snapshot($match);

        $match = $this->scoring->reopenMatch($match);

        MatchCorrection::create([
            'match_id'    => $match->id,
            'user_id'     => $request->user()->id,
            'reason'      => $reason,
            'before'      => $before,
            'reopened_at' => now(),
        ]);
        Audit::log('match_reopened', $match, "Match #{$match->match_number} reopened for corrections", ['reason' => $reason]);

        return ApiResponse::success(new MatchResource($match), 'Match reopened. Finalize it again when you are done.');
    }

    public function finalizePreview(CricketMatch $match): JsonResponse
    {
        $this->stats->rebuildMatch($match);
        $match->refresh()->load([
            'homeTeam', 'awayTeam', 'innings.battingTeam', 'innings.bowlingTeam',
            'innings.battingScorecards.player', 'innings.bowlingScorecards.player',
        ]);

        $result = $this->stats->resolveResult($match);
        $impact = $this->stats->matchImpactPoints($match);
        $motmId = $this->stats->pickManOfTheMatch($match);
        $names  = Player::whereIn('id', array_merge(array_keys($impact), array_filter([$motmId])))->pluck('name', 'id');

        return ApiResponse::success([
            'match'   => new MatchDetailResource($match),
            'result'  => $result,
            'innings' => $match->innings->sortBy('innings_number')->values()->map(fn ($inn) => [
                'innings_id'     => $inn->id,
                'innings_number' => (int) $inn->innings_number,
                'team'           => $inn->battingTeam?->name,
                'score'          => "{$inn->total_runs}/{$inn->total_wickets}",
                'overs'          => Overs::display((int) $inn->total_balls),
                'run_rate'       => round((float) $inn->run_rate, 2),
                'extras'         => (int) $inn->total_extras,
                'fingerprint'    => Fingerprint::of(BallByBallLog::where('innings_id', $inn->id)->get()),
                'top_scorer'     => optional($inn->battingScorecards->sortByDesc('runs_scored')->first(), fn ($b) => [
                    'name' => $b->player?->name, 'runs' => (int) $b->runs_scored, 'balls' => (int) $b->balls_faced,
                ]),
                'best_bowler'    => optional($inn->bowlingScorecards->sortBy([['wickets', 'desc'], ['runs_conceded', 'asc']])->first(), fn ($b) => [
                    'name' => $b->player?->name, 'wickets' => (int) $b->wickets, 'runs' => (int) $b->runs_conceded,
                    'overs' => Overs::display((int) $b->overs_bowled_balls),
                ]),
            ]),
            'milestones'    => $this->milestones($match),
            'impact_points' => collect($impact)->take(5)->map(fn ($pts, $id) => [
                'player_id' => (int) $id, 'name' => $names[$id] ?? null, 'points' => round($pts, 2),
            ])->values(),
            'suggested_man_of_match' => $motmId ? ['player_id' => $motmId, 'name' => $names[$motmId] ?? null] : null,
            'health' => app(MatchHealthService::class)->check($match),
        ]);
    }

    /**
     * Seal the match. The phone sends the fingerprint of each innings from
     * its journal; if any differs from the server the match is NOT sealed
     * (409 not_in_sync) — the phone resends and tries again.
     */
    public function finalize(FinalizeMatchRequest $request, CricketMatch $match): JsonResponse
    {
        if ($match->status === 'completed') {
            return ApiResponse::error('This match has already been finalised.', 409, [], 'already_finalized');
        }

        $this->writable($request, $match);

        if ($match->innings()->count() === 0) {
            return ApiResponse::error('Cannot finalise a match with no innings.', 422, [], 'no_innings');
        }

        $prints = (array) $request->input('fingerprints', []);
        $stale = $match->innings()->get()->filter(fn ($inn) => isset($prints[$inn->id]) && ! $this->inSync($inn, (string) $prints[$inn->id]));

        if ($stale->isNotEmpty()) {
            return $this->notInSync($stale->all());
        }

        $outcome = $this->scoring->finalizeMatch($match, array_filter([
            'man_of_match_player_id' => $request->input('man_of_match_player_id'),
            'result_description'     => $request->input('result_description'),
            'notes'                  => $request->input('notes'),
            'finalized_by'           => $request->user()->name,
        ], fn ($v) => $v !== null));

        Audit::log('match_finalized', $match, "Match #{$match->match_number} finalized", ['result' => $outcome['result']['result_description'] ?? null]);

        // Closing a correction: record what the scorecard says now.
        MatchCorrection::where('match_id', $match->id)->whereNull('refinalized_at')
            ->update(['refinalized_at' => now(), 'after' => json_encode(MatchCorrection::snapshot($match->fresh()))]);

        return ApiResponse::success([
            'match'           => new MatchResource($outcome['match']),
            'result'          => $outcome['result'],
            'man_of_match_id' => $outcome['man_of_match_id'],
            'players_updated' => $outcome['players_updated'],
        ], 'Match finalised — player and tournament statistics updated.');
    }

    /** No result (rain, no-show) or postponed. */
    public function abandon(Request $request, CricketMatch $match): JsonResponse
    {
        $validated = $request->validate([
            'reason' => ['required', 'string', 'max:255'],
            'status' => ['nullable', 'in:abandoned,postponed'],
        ]);

        $match->update([
            'status' => $validated['status'] ?? 'abandoned', 'result_type' => 'no_result',
            'result_description' => strip_tags($validated['reason']), 'winner_id' => null, 'result_margin' => 0,
        ]);

        CricketMatch::whereKey($match->id)->update(['scoring_user_id' => null, 'scoring_heartbeat_at' => null]);
        $this->stats->syncEditionStatsForMatch($match->fresh());
        Audit::log('match_abandoned', $match, "Match #{$match->match_number} marked {$match->status}", ['reason' => $validated['reason']]);

        return ApiResponse::success(new MatchResource($match->fresh(['homeTeam', 'awayTeam'])), 'Match marked as no result.');
    }

    /* ══ Helpers ══════════════════════════════════════════════════════ */

    /** Permission for this match's state, then the single-scorer lock. */
    private function writable(Request $request, CricketMatch $match): void
    {
        $this->guard->ensureCanWrite($request->user(), $match);
        $this->guard->ensureLock($request->user(), $match);
    }

    private function inSync(Innings $innings, string $hash): bool
    {
        return Fingerprint::of(BallByBallLog::where('innings_id', $innings->id)->get())['hash'] === strtolower($hash);
    }

    /** @param Innings[] $innings */
    private function notInSync(array $innings): JsonResponse
    {
        $response = ApiResponse::error(
            'The server does not have every ball from this phone yet. Syncing again — try once more in a moment.',
            409, [], 'not_in_sync'
        );

        return $response->setData(array_merge($response->getData(true), ['data' => collect($innings)->map(fn ($inn) => [
            'innings_id'  => $inn->id,
            'fingerprint' => Fingerprint::of(BallByBallLog::where('innings_id', $inn->id)->get()),
        ])->values()]));
    }

    private function lockInfo(CricketMatch $match): ?array
    {
        if (! $match->scoring_user_id || ! $match->scoring_heartbeat_at
            || now()->diffInSeconds($match->scoring_heartbeat_at, true) >= ScoringGuard::LOCK_SECONDS) {
            return null;
        }

        return ['user_id' => (int) $match->scoring_user_id, 'name' => \App\Models\User::whereKey($match->scoring_user_id)->value('name')];
    }

    private function currentInnings(CricketMatch $match): ?Innings
    {
        return $match->innings()->where('is_completed', false)->orderByDesc('innings_number')->first()
            ?? $match->innings()->orderByDesc('innings_number')->first();
    }

    /**
     * The full edition roster for a side, each flagged with why (if at all)
     * they may not be picked — greyed out in the console, not hidden.
     */
    private function availablePlayers(CricketMatch $match, int $teamId): array
    {
        $players = Player::whereHas('rosterEntries', fn ($q) => $q->where('team_id', $teamId)->where('edition_id', $match->edition_id))
            ->with(['fines', 'suspensions'])->orderBy('name')->get();

        if ($players->isEmpty()) {
            $players = Player::whereHas('rosterEntries', fn ($q) => $q->where('team_id', $teamId))
                ->with(['fines', 'suspensions'])->orderBy('name')->get();
        }

        // Anyone already in this match's squad for the side (e.g. added mid-match).
        $squadIds = MatchSquad::where('match_id', $match->id)->where('team_id', $teamId)->pluck('player_id');
        $missing = $squadIds->diff($players->pluck('id'));
        if ($missing->isNotEmpty()) {
            $players = $players->merge(Player::whereIn('id', $missing)->with(['fines', 'suspensions'])->get())->sortBy('name')->values();
        }

        $roster = PlayerEditionTeam::where('team_id', $teamId)->where('edition_id', $match->edition_id)->get()->keyBy('player_id');

        return $players->map(function (Player $p) use ($roster) {
            $reason = $p->ineligibilityReason();

            return array_merge((new PlayerResource($p))->resolve(request()), [
                'is_eligible'          => $reason === null,
                'ineligibility_reason' => $reason,
                'roster_jersey'        => $roster[$p->id]->jersey_number ?? $p->jersey_number,
            ]);
        })->all();
    }

    /** @return array<string, array<int, array<string, mixed>>> keyed by team id */
    private function namedXI(CricketMatch $match): array
    {
        return MatchSquad::where('match_id', $match->id)->with('player')->orderBy('batting_order')->get()
            ->groupBy('team_id')
            ->map(fn ($rows) => $rows->map(fn ($r) => [
                'player_id'        => $r->player_id,
                'name'             => $r->player?->name,
                'batting_order'    => (int) $r->batting_order,
                'is_captain'       => (bool) $r->is_captain,
                'is_wicket_keeper' => (bool) $r->is_wicket_keeper,
                'role'             => $r->player?->role,
            ])->values()->all())
            ->all();
    }

    /** Fifties, tons, five-fors, hat-tricks and the six-hitting oddities. */
    private function milestones(CricketMatch $match): array
    {
        $out = [];

        foreach ($match->innings as $inn) {
            foreach ($inn->battingScorecards as $bat) {
                $name = $bat->player?->name ?? 'Unknown';
                if ($bat->is_century) {
                    $out[] = ['type' => 'century', 'player_id' => $bat->player_id, 'label' => "{$name} — {$bat->runs_scored} ({$bat->balls_faced})"];
                } elseif ($bat->is_fifty) {
                    $out[] = ['type' => 'fifty', 'player_id' => $bat->player_id, 'label' => "{$name} — {$bat->runs_scored} ({$bat->balls_faced})"];
                }
                if ($bat->hat_trick_sixes) {
                    $out[] = ['type' => 'hat_trick_sixes', 'player_id' => $bat->player_id, 'label' => "{$name} hit three sixes in a row"];
                }
                if ($bat->five_sixes_in_over) {
                    $out[] = ['type' => 'five_sixes_in_over', 'player_id' => $bat->player_id, 'label' => "{$name} hit five sixes in one over"];
                }
            }

            foreach ($inn->bowlingScorecards as $bowl) {
                $name = $bowl->player?->name ?? 'Unknown';
                if ($bowl->five_wicket_haul) {
                    $out[] = ['type' => 'five_wicket_haul', 'player_id' => $bowl->player_id, 'label' => "{$name} — {$bowl->wickets}/{$bowl->runs_conceded}"];
                } elseif ((int) $bowl->wickets >= 3) {
                    $out[] = ['type' => 'three_wicket_haul', 'player_id' => $bowl->player_id, 'label' => "{$name} — {$bowl->wickets}/{$bowl->runs_conceded}"];
                }
                if ($bowl->hat_trick_wickets) {
                    $out[] = ['type' => 'hat_trick_wickets', 'player_id' => $bowl->player_id, 'label' => "{$name} took a hat-trick"];
                }
                if ($bowl->maidens > 0) {
                    $out[] = ['type' => 'maidens', 'player_id' => $bowl->player_id, 'label' => "{$name} bowled {$bowl->maidens} maiden over(s)"];
                }
            }
        }

        return $out;
    }
}
