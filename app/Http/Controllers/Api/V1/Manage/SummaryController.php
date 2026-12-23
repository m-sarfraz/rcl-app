<?php

namespace App\Http\Controllers\Api\V1\Manage;

use App\Http\Controllers\Controller;
use App\Models\BannedBowler;
use App\Models\CricketMatch;
use App\Models\DemeritPoint;
use App\Models\Edition;
use App\Models\FinanceTransaction;
use App\Models\Fine;
use App\Models\Player;
use App\Models\PlayerEditionStat;
use App\Models\TournamentSummary;
use App\Support\ApiResponse;
use App\Support\Audit;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * The end-of-edition summary: an eight-step form saved after every step.
 *
 * The app opens at the first step not yet completed; completed steps stay
 * editable. Each step comes with a `prefill` built from live data (bans,
 * demerits, fines, the ledger, leaderboards) that the user confirms or
 * edits. Submitting needs every step completed and locks the summary;
 * reopening unlocks it again (both logged).
 */
class SummaryController extends Controller
{
    public const STEPS = ['banned_bowlers', 'warnings', 'demerits', 'fines', 'finance', 'awards', 'teams_next', 'notes'];

    private const MAX_STEP_BYTES = 200_000;

    public function show(Edition $edition): JsonResponse
    {
        $summary = TournamentSummary::firstOrNew(['edition_id' => $edition->id]);
        $done = $summary->completed_steps ?? [];

        return ApiResponse::success([
            'edition'         => $edition->only(['id', 'name', 'edition_number', 'status']),
            'status'          => $summary->status ?? 'draft',
            'steps'           => self::STEPS,
            'saved'           => (object) ($summary->steps ?? []),
            'completed_steps' => $done,
            'next_step'       => collect(self::STEPS)->first(fn ($s) => ! in_array($s, $done, true)),
            'submitted_at'    => $summary->submitted_at?->toIso8601String(),
            'updated_at'      => $summary->updated_at?->toIso8601String(),
            'prefill'         => $this->prefill($edition),
        ]);
    }

    public function saveStep(Request $request, Edition $edition, string $step): JsonResponse
    {
        abort_unless(in_array($step, self::STEPS, true), 404);

        $data = $request->validate([
            'data'       => ['present', 'array'],
            'complete'   => ['sometimes', 'boolean'],
            'updated_at' => ['nullable', 'string'],
        ]);

        if (strlen(json_encode($data['data'])) > self::MAX_STEP_BYTES) {
            return ApiResponse::error('This step is too large to save.', 422, [], 'too_large');
        }

        $result = DB::transaction(function () use ($edition, $step, $data, $request) {
            $summary = TournamentSummary::lockForUpdate()->firstOrNew(['edition_id' => $edition->id]);

            if ($summary->status === 'submitted') {
                return ApiResponse::error(__('api.summary_locked'), 409, [], 'summary_locked');
            }

            $steps = $summary->steps ?? [];
            $steps[$step] = $data['data'];
            $done = $summary->completed_steps ?? [];
            if ($data['complete'] ?? true) {
                $done = array_values(array_unique([...$done, $step]));
            }

            $summary->fill(['steps' => $steps, 'completed_steps' => $done, 'updated_by' => $request->user()->id]);
            $summary->status ??= 'draft';
            $summary->save();

            return null;
        });

        return $result ?? $this->show($edition);
    }

    public function submit(Request $request, Edition $edition): JsonResponse
    {
        $summary = TournamentSummary::where('edition_id', $edition->id)->first();
        $done = $summary?->completed_steps ?? [];

        if (! $summary || array_diff(self::STEPS, $done)) {
            return ApiResponse::error(__('api.summary_incomplete'), 422, [], 'summary_incomplete');
        }

        DB::transaction(function () use ($summary, $edition, $request) {
            $summary->update(['status' => 'submitted', 'submitted_at' => now(), 'submitted_by' => $request->user()->id]);
            $edition->update(['status' => 'completed']);
        });

        Audit::log('summary_submitted', $edition, "Tournament summary submitted: {$edition->name}");

        return $this->show($edition);
    }

    public function reopen(Request $request, Edition $edition): JsonResponse
    {
        TournamentSummary::where('edition_id', $edition->id)->update(['status' => 'draft', 'updated_by' => $request->user()->id]);
        Audit::log('summary_reopened', $edition, "Tournament summary reopened: {$edition->name}");

        return $this->show($edition);
    }

    /** Public part of a submitted summary: champions, awards and notes. */
    public function public(Edition $edition): JsonResponse
    {
        $summary = TournamentSummary::where('edition_id', $edition->id)->where('status', 'submitted')->first();

        if (! $summary) {
            return ApiResponse::error('No summary yet.', 404, [], 'not_found');
        }

        $steps = $summary->steps ?? [];

        return ApiResponse::success([
            'edition'      => $edition->only(['id', 'name', 'edition_number']),
            'awards'       => $steps['awards'] ?? null,
            'teams_next'   => collect($steps['teams_next']['teams'] ?? [])->map(fn ($t) => array_intersect_key((array) $t, array_flip(['team_id', 'name', 'status', 'reason'])))->values(),
            'notes'        => $steps['notes']['public_notes'] ?? null,
            'submitted_at' => $summary->submitted_at?->toIso8601String(),
        ]);
    }

    /* ══ Prefill from live data ═══════════════════════════════════════ */

    private function prefill(Edition $edition): array
    {

        $banned = BannedBowler::with('player:id,name')->where('is_active', true)->get()
            ->map(fn ($b) => ['player_id' => $b->player_id, 'name' => $b->player?->name, 'reason' => $b->reason,
                'from' => $b->banned_from?->toDateString(), 'until' => $b->banned_until?->toDateString()]);

        $flagged = Player::where('bowling_action_status', 'flagged')->orderBy('name')->get(['id', 'name'])
            ->map(fn ($p) => ['player_id' => $p->id, 'name' => $p->name, 'reason' => 'Bowling action flagged']);

        $demerits = DemeritPoint::where('edition_id', $edition->id)->where('is_active', true)
            ->select('target_type', 'team_id', 'player_id', 'target_name', DB::raw('SUM(points) as points'), DB::raw('COUNT(*) as incidents'))
            ->groupBy('target_type', 'team_id', 'player_id', 'target_name')->orderByDesc('points')->get();
        // Player and club entries keep the name on the related row, not in target_name.
        $playerNames = Player::whereIn('id', $demerits->pluck('player_id')->filter())->pluck('name', 'id');
        $teamNames = DB::table('teams')->whereIn('id', $demerits->pluck('team_id')->filter())->pluck('name', 'id');
        $demerits = $demerits
            ->map(fn ($d) => ['target_type' => $d->target_type, 'team_id' => $d->team_id, 'player_id' => $d->player_id,
                'name' => $d->target_name ?: ($d->player_id ? ($playerNames[$d->player_id] ?? null) : ($teamNames[$d->team_id] ?? null)), 'points' => (int) $d->points, 'incidents' => (int) $d->incidents, 'carry_forward' => (int) $d->points >= 3]);

        $fines = Fine::with(['team:id,name', 'player:id,name'])->where('edition_id', $edition->id)->get();

        $tx = FinanceTransaction::where('edition_id', $edition->id);
        $income = (float) (clone $tx)->where('type', 'income')->sum('amount');
        $expense = (float) (clone $tx)->where('type', 'expense')->sum('amount');

        $final = CricketMatch::with(['homeTeam:id,name', 'awayTeam:id,name'])->where('edition_id', $edition->id)
            ->where('match_type', 'final')->where('status', 'completed')->first();
        $winner = $final?->winner_id;
        $runnerUp = $final ? ($winner === $final->home_team_id ? $final->awayTeam : $final->homeTeam) : null;

        $topBat = PlayerEditionStat::with('player:id,name')->where('edition_id', $edition->id)->orderByDesc('total_runs')->first();
        $topBowl = PlayerEditionStat::with('player:id,name')->where('edition_id', $edition->id)->orderByDesc('total_wickets')->orderBy('bowling_economy')->first();

        $teams = DB::table('edition_teams')->join('teams', 'teams.id', '=', 'edition_teams.team_id')
            ->where('edition_id', $edition->id)->where('teams.is_placeholder', false)
            ->orderBy('teams.name')->get(['teams.id as team_id', 'teams.name', 'edition_teams.status', 'edition_teams.status_reason as reason']);

        return [
            'banned_bowlers' => ['bowlers' => $banned->values()],
            'warnings'       => ['bowlers' => $flagged->values()],
            'demerits'       => ['rows' => $demerits->values()],
            'fines'          => [
                'rows' => $fines->map(fn ($f) => ['fine_id' => $f->id, 'name' => $f->player?->name ?? $f->team?->name, 'amount' => (float) $f->amount,
                    'status' => $f->status, 'description' => $f->description])->values(),
                'total'   => (float) $fines->sum('amount'),
                'paid'    => (float) $fines->where('status', 'paid')->sum('amount'),
                'unpaid'  => (float) $fines->whereNotIn('status', ['paid', 'waived'])->sum('amount'),
                'waived'  => (float) $fines->where('status', 'waived')->sum('amount'),
            ],
            'finance'        => ['opening_balance' => 0, 'income' => $income, 'expense' => $expense, 'closing_balance' => $income - $expense],
            'awards'         => [
                'champion'   => $winner ? ['team_id' => $winner, 'name' => $winner === $final->home_team_id ? $final->homeTeam?->name : $final->awayTeam?->name] : null,
                'runner_up'  => $runnerUp ? ['team_id' => $runnerUp->id, 'name' => $runnerUp->name] : null,
                'top_scorer' => $topBat ? ['player_id' => $topBat->player_id, 'name' => $topBat->player?->name, 'value' => (int) $topBat->total_runs.' runs'] : null,
                'top_bowler' => $topBowl ? ['player_id' => $topBowl->player_id, 'name' => $topBowl->player?->name, 'value' => (int) $topBowl->total_wickets.' wickets'] : null,
                'player_of_tournament' => null,
                'best_fielder'         => null,
                'fair_play_team'       => null,
            ],
            'teams_next'     => ['teams' => $teams->values()],
            'notes'          => ['public_notes' => '', 'private_notes' => ''],
        ];
    }
}
