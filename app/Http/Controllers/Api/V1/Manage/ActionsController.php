<?php

namespace App\Http\Controllers\Api\V1\Manage;

use App\Http\Controllers\Controller;
use App\Manage\ManageConflict;
use App\Manage\ManageService;
use App\Manage\Registry;
use App\Manage\Roster;
use App\Models\CricketMatch;
use App\Models\Edition;
use App\Models\Fine;
use App\Models\Player;
use App\Models\SiteSetting;
use App\Models\Team;
use App\Support\Audit;
use App\Support\ApiResponse;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * Manage actions that are not plain create/update/delete: fine payments,
 * captains, squads, the current edition, manual results, meeting notice,
 * and the pickers the app's forms need.
 */
class ActionsController extends Controller
{
    public function __construct(private readonly ManageService $service)
    {
    }

    /** Picker data and enums for the Manage forms (any signed-in staff). */
    public function options(Request $request): JsonResponse
    {
        return ApiResponse::success([
            'current_edition_id' => Roster::currentEditionId(),
            'editions' => Edition::where('edition_number', '>', 0)->orderByDesc('edition_number')->get(['id', 'name', 'edition_number', 'is_current', 'status']),
            'teams'    => Team::real()->orderBy('name')->get(['id', 'name', 'short_code', 'logo', 'is_active', 'primary_color']),
            'modules'  => collect(Registry::all())->map(fn ($m) => $m->permissions() + ['view' => $m->viewPermission()]),
            'enums'    => [
                'match_type'     => ['group', 'quarter_final', 'semi_final', 'final'],
                'player_role'    => ['batsman', 'bowler', 'all_rounder', 'wicket_keeper'],
                'batting_style'  => ['right_hand', 'left_hand'],
                'bowling_style'  => ['right_arm_fast', 'right_arm_medium', 'right_arm_spin', 'left_arm_fast', 'left_arm_medium', 'left_arm_spin', 'none'],
                'violation_type' => ['code_of_conduct', 'chucking', 'disciplinary_card', 'misconduct', 'other'],
                'finance_category' => \App\Manage\Modules\Finance::CATEGORIES,
                'meeting_status' => ['scheduled', 'held', 'cancelled'],
                'team_status'    => ['participating', 'banned', 'withdrawn'],
                'sponsor_tier'   => ['title', 'gold', 'silver', 'general'],
                'notice_type'    => ['info', 'live_update', 'suspension', 'fine', 'announcement'],
                'result_type'    => ['runs', 'wickets', 'tie', 'no_result', 'super_over'],
            ],
        ]);
    }

    public function fineStatus(Request $request, Fine $fine): JsonResponse
    {
        $data = $request->validate([
            'status'      => ['required', Rule::in(['paid', 'unpaid', 'waived'])],
            'paid_date'   => ['nullable', 'date', 'before_or_equal:today'],
            'admin_notes' => ['nullable', 'string', 'max:2000'],
            'updated_at'  => ['nullable', 'string'],
        ]);

        $module = Registry::get('fines');

        $fine = DB::transaction(function () use ($fine, $data, $module) {
            $locked = Fine::lockForUpdate()->findOrFail($fine->id);
            $this->service->guardStale($module, $locked, $data['updated_at'] ?? null);
            unset($data['updated_at']);

            if ($data['status'] === 'paid') {
                $data['paid_date'] ??= now()->toDateString();
            } else {
                $data['paid_date'] = null;
            }

            $locked->update($data);

            return $locked->fresh($module->with());
        });

        return ApiResponse::success($module->present($fine), __('api.saved'));
    }

    /** Squad of a club for an edition, with captain flags. */
    public function squad(Request $request, Team $team): JsonResponse
    {
        $editionId = $request->integer('edition_id') ?: Roster::currentEditionId();

        return ApiResponse::success([
            'team'       => $team->only(['id', 'name', 'short_code', 'logo']),
            'edition_id' => $editionId,
            'players'    => $this->squadRows($team->id, $editionId),
        ]);
    }

    /**
     * Add or remove players from a club's squad. A player already in another
     * club that edition is refused unless `move` is set by a non-captain.
     */
    public function updateSquad(Request $request, Team $team): JsonResponse
    {
        $user = $request->user();
        $this->ensureTeam($user, 'teams.edit', $team->id);

        $data = $request->validate([
            'edition_id' => ['nullable', 'integer', 'exists:editions,id'],
            'add'        => ['sometimes', 'array', 'max:60'],
            'add.*'      => ['integer', 'distinct', 'exists:players,id'],
            'remove'     => ['sometimes', 'array', 'max:60'],
            'remove.*'   => ['integer', 'distinct'],
            'move'       => ['sometimes', 'boolean'],
        ]);

        $editionId = (int) ($data['edition_id'] ?? Roster::currentEditionId());
        $move = ! empty($data['move']) && ! $user->role?->team_scoped;

        DB::transaction(function () use ($data, $team, $editionId, $move) {
            foreach ($data['add'] ?? [] as $playerId) {
                $elsewhere = DB::table('player_team_editions')
                    ->where('player_id', $playerId)->where('edition_id', $editionId)->where('team_id', '!=', $team->id)
                    ->lockForUpdate()->pluck('team_id');

                if ($elsewhere->isNotEmpty()) {
                    if (! $move) {
                        $club = Team::find($elsewhere->first())?->name;
                        throw new ManageConflict(Player::find($playerId)?->name." is already in {$club} this edition.", 'in_other_team');
                    }
                    DB::table('player_team_editions')->where('player_id', $playerId)->where('edition_id', $editionId)->delete();
                }

                Roster::add($playerId, $team->id, $editionId);
            }

            if (! empty($data['remove'])) {
                DB::table('player_team_editions')
                    ->where('team_id', $team->id)->where('edition_id', $editionId)->whereIn('player_id', $data['remove'])->delete();
            }
        });

        Audit::log('squad_updated', $team, "Squad of {$team->name} changed", array_filter([
            'edition_id' => $editionId, 'added' => $data['add'] ?? null, 'removed' => $data['remove'] ?? null,
        ]));

        return ApiResponse::success(['players' => $this->squadRows($team->id, $editionId)], __('api.saved'));
    }

    public function captains(Request $request, Team $team): JsonResponse
    {
        $this->ensureTeam($request->user(), 'teams.captains', $team->id);

        $data = $request->validate([
            'edition_id' => ['nullable', 'integer', 'exists:editions,id'],
            'captain_id' => ['required', 'integer'],
            'vc_id'      => ['nullable', 'integer', 'different:captain_id'],
        ]);

        $editionId = (int) ($data['edition_id'] ?? Roster::currentEditionId());
        $squad = DB::table('player_team_editions')->where('team_id', $team->id)->where('edition_id', $editionId);

        foreach (array_filter([$data['captain_id'], $data['vc_id'] ?? null]) as $pid) {
            if (! (clone $squad)->where('player_id', $pid)->exists()) {
                throw \Illuminate\Validation\ValidationException::withMessages(['captain_id' => 'Captain and vice-captain must be in this club’s squad.']);
            }
        }

        DB::transaction(function () use ($squad, $data) {
            (clone $squad)->update(['is_captain' => false, 'is_vice_captain' => false]);
            (clone $squad)->where('player_id', $data['captain_id'])->update(['is_captain' => true]);
            if (! empty($data['vc_id'])) {
                (clone $squad)->where('player_id', $data['vc_id'])->update(['is_vice_captain' => true]);
            }
        });

        Audit::log('captains_updated', $team, "Captains of {$team->name} set", ['edition_id' => $editionId] + $data);

        return ApiResponse::success(['players' => $this->squadRows($team->id, $editionId)], __('api.saved'));
    }

    public function makeCurrent(Edition $edition): JsonResponse
    {
        DB::transaction(function () use ($edition) {
            Edition::whereKeyNot($edition->id)->where('is_current', true)->update(['is_current' => false]);
            $edition->forceFill(['is_current' => true])->save();
        });

        Cache::flush(); // home, schedule and tables all key off the current edition

        return ApiResponse::success(Registry::get('editions')->present($edition->fresh('teams')), __('api.saved'));
    }

    /**
     * Manual result — for walkovers, washed-out games and fixing a result
     * the scoring console can't (scored results come from Finalize).
     */
    public function result(Request $request, CricketMatch $match): JsonResponse
    {
        $data = $request->validate([
            'status'                 => ['required', Rule::in(['completed', 'abandoned', 'postponed', 'upcoming'])],
            'winner_id'              => ['nullable', 'integer', Rule::in([$match->home_team_id, $match->away_team_id])],
            'result_type'            => ['nullable', Rule::in(['runs', 'wickets', 'tie', 'no_result', 'super_over'])],
            'result_margin'          => ['nullable', 'integer', 'min:0', 'max:999'],
            'result_description'     => ['nullable', 'string', 'max:500'],
            'man_of_match_player_id' => ['nullable', 'integer', 'exists:players,id'],
            'updated_at'             => ['nullable', 'string'],
        ]);

        if ($data['status'] === 'completed' && empty($data['winner_id']) && ! in_array($data['result_type'] ?? null, ['tie', 'no_result'], true)) {
            throw \Illuminate\Validation\ValidationException::withMessages(['winner_id' => 'Pick the winner, or mark it a tie / no result.']);
        }

        $module = Registry::get('matches');

        $match = DB::transaction(function () use ($match, $data, $module) {
            $locked = CricketMatch::lockForUpdate()->findOrFail($match->id);
            $this->service->guardStale($module, $locked, $data['updated_at'] ?? null);
            unset($data['updated_at']);

            if (in_array($data['status'], ['upcoming', 'postponed'], true)) {
                $data = array_merge($data, ['winner_id' => null, 'result_type' => null, 'result_margin' => null, 'result_description' => null]);
            }

            $locked->update($data);

            return $locked->fresh($module->with());
        });

        Cache::forget("points_table_{$match->edition_id}");
        Cache::forget("live_match_{$match->id}");

        return ApiResponse::success($module->present($match), __('api.saved'));
    }

    public function meeting(): JsonResponse
    {
        return ApiResponse::success(['content' => SiteSetting::get('meeting_content', '')]);
    }

    public function saveMeeting(Request $request): JsonResponse
    {
        $data = $request->validate(['content' => ['nullable', 'string', 'max:5000']]);
        $clean = strip_tags((string) ($data['content'] ?? ''), '<b><i><br><p><ul><ol><li><strong><em>');
        $old = SiteSetting::get('meeting_content', '');

        SiteSetting::set('meeting_content', $clean);
        Audit::log('setting_changed', null, 'Meeting notice updated', ['meeting_content' => ['from' => mb_strimwidth((string) $old, 0, 120, '…'), 'to' => mb_strimwidth($clean, 0, 120, '…')]]);

        return ApiResponse::success(['content' => $clean], __('api.saved'));
    }

    private function ensureTeam($user, string $permission, int $teamId): void
    {
        if (! $user->canForTeam($permission, $teamId)) {
            throw new AuthorizationException(__('api.forbidden_team'));
        }
    }

    private function squadRows(int $teamId, ?int $editionId): array
    {
        return DB::table('player_team_editions as pte')
            ->join('players as p', 'p.id', '=', 'pte.player_id')
            ->whereNull('p.deleted_at')
            ->where('pte.team_id', $teamId)
            ->where('pte.edition_id', $editionId)
            ->orderByDesc('pte.is_captain')->orderByDesc('pte.is_vice_captain')->orderBy('p.name')
            ->get(['p.id', 'p.name', 'p.photo', 'p.role', 'p.jersey_number', 'p.is_active', 'p.bowling_action_status', 'pte.is_captain', 'pte.is_vice_captain'])
            ->map(function ($r) {
                $r->photo_url = $r->photo ? \Illuminate\Support\Facades\Storage::disk('public')->url($r->photo) : null;
                $r->is_captain = (bool) $r->is_captain;
                $r->is_vice_captain = (bool) $r->is_vice_captain;
                $r->is_active = (bool) $r->is_active;

                return $r;
            })->all();
    }
}
