<?php

namespace App\Http\Controllers\Api\V1\Manage;

use App\Http\Controllers\Controller;
use App\Manage\Roster;
use App\Models\Edition;
use App\Models\FinanceTransaction;
use App\Models\Team;
use App\Models\User;
use App\Support\ApiResponse;
use App\Support\Audit;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * League administration that isn't plain CRUD:
 *  - club status per edition (participating / banned / withdrawn) and
 *    closing a club for good;
 *  - freezing, unfreezing and terminating accounts (super admin only);
 *  - the finance ledger summary.
 *
 * Every change takes effect on the affected user's next request: access is
 * computed per request (User::isFrozen / isTeamFrozen), nothing is cached.
 */
class LeagueController extends Controller
{
    /* ══ Club status per edition ═══════════════════════════════════════ */

    public function teamStatuses(Request $request): JsonResponse
    {
        $editionId = $request->integer('edition_id') ?: Roster::currentEditionId();
        $statuses = DB::table('edition_teams')->where('edition_id', $editionId)->get()->keyBy('team_id');

        $teams = Team::real()->orderBy('name')->get(['id', 'name', 'short_code', 'logo', 'is_active', 'primary_color'])
            ->map(fn (Team $t) => [
                'id'         => $t->id,
                'name'       => $t->name,
                'short_code' => $t->short_code,
                'color'      => $t->primary_color,
                'is_active'  => (bool) $t->is_active,
                'in_edition' => isset($statuses[$t->id]),
                'status'     => $t->is_active ? ($statuses[$t->id]->status ?? null) : 'terminated',
                'reason'     => $statuses[$t->id]->status_reason ?? null,
                'captains'   => User::where('team_id', $t->id)->whereHas('role', fn ($q) => $q->where('team_scoped', true))->count(),
            ]);

        return ApiResponse::success(['edition_id' => $editionId, 'teams' => $teams]);
    }

    /**
     * participating | banned | withdrawn for one edition, or terminated
     * (club closed: inactive everywhere). Captains of a banned, withdrawn or
     * terminated club become view-only immediately.
     */
    public function setTeamStatus(Request $request, Team $team): JsonResponse
    {
        abort_if($team->is_placeholder, 404);

        $data = $request->validate([
            'edition_id' => ['required', 'integer', 'exists:editions,id'],
            'status'     => ['required', Rule::in(['participating', 'banned', 'withdrawn', 'terminated', 'reinstated'])],
            'reason'     => ['nullable', 'required_unless:status,participating,reinstated', 'string', 'max:255'],
        ]);

        DB::transaction(function () use ($team, $data, $request) {
            if ($data['status'] === 'terminated') {
                $team->update(['is_active' => false]);
            } elseif ($data['status'] === 'reinstated') {
                $team->update(['is_active' => true]);
            } else {
                $now = now();
                DB::table('edition_teams')->updateOrInsert(
                    ['edition_id' => $data['edition_id'], 'team_id' => $team->id],
                    ['status' => $data['status'], 'status_reason' => $data['reason'] ?? null,
                     'status_set_by' => $request->user()->id, 'status_set_at' => $now, 'updated_at' => $now]
                );
                DB::table('edition_teams')->where('edition_id', $data['edition_id'])->where('team_id', $team->id)
                    ->whereNull('created_at')->update(['created_at' => $now]);
            }
        });

        Audit::log('team_status', $team, "Club {$team->name}: {$data['status']}", [
            'edition_id' => $data['edition_id'], 'reason' => $data['reason'] ?? null,
        ]);

        return ApiResponse::success(null, __('api.saved'));
    }

    /* ══ Accounts (super admin) ════════════════════════════════════════ */

    public function users(Request $request): JsonResponse
    {
        $q = mb_substr(trim($request->string('q')->toString()), 0, 60);

        $users = User::with(['role:id,name,display_name,team_scoped', 'team:id,name,short_code'])
            ->when($q !== '', fn ($w) => $w->where(fn ($x) => $x->where('name', 'like', '%'.addcslashes($q, '%_\\').'%')
                ->orWhere('email', 'like', '%'.addcslashes($q, '%_\\').'%')
                ->orWhere('phone', 'like', '%'.addcslashes($q, '%_\\').'%')))
            ->when($request->boolean('staff'), fn ($w) => $w->whereHas('role', fn ($r) => $r->where('name', '!=', 'fan')))
            ->orderByRaw('frozen_at IS NULL')->orderByDesc('is_active')->orderBy('name')
            ->paginate(40);

        return ApiResponse::success(
            collect($users->items())->map(fn (User $u) => [
                'id'            => $u->id,
                'name'          => $u->name,
                'phone'         => $u->phone,
                'email'         => $u->email,
                'role'          => $u->role?->display_name,
                'team'          => $u->team?->name,
                'is_active'     => (bool) $u->is_active,
                'frozen'        => $u->frozen_at !== null,
                'frozen_reason' => $u->frozen_reason,
                'read_only'     => $u->freezeReason(),
                'is_super'      => $u->isSuperAdmin(),
                'last_login_at' => $u->last_login_at?->toIso8601String(),
            ])->all(),
            null, 200,
            ['current_page' => $users->currentPage(), 'last_page' => $users->lastPage(), 'total' => $users->total()]
        );
    }

    /** freeze | unfreeze | terminate | reactivate */
    public function userAccess(Request $request, User $user): JsonResponse
    {
        $data = $request->validate([
            'action' => ['required', Rule::in(['freeze', 'unfreeze', 'terminate', 'reactivate'])],
            'reason' => ['nullable', 'required_if:action,freeze,terminate', 'string', 'max:255'],
        ]);

        if ($user->is($request->user()) || $user->isSuperAdmin()) {
            return ApiResponse::error(__('api.cannot_freeze_super'), 422, [], 'protected_account');
        }

        match ($data['action']) {
            'freeze'     => $user->forceFill(['frozen_at' => now(), 'frozen_reason' => $data['reason'], 'frozen_by' => $request->user()->id])->save(),
            'unfreeze'   => $user->forceFill(['frozen_at' => null, 'frozen_reason' => null, 'frozen_by' => null])->save(),
            'terminate'  => $user->forceFill(['is_active' => false, 'frozen_reason' => $data['reason']])->save(),
            'reactivate' => $user->forceFill(['is_active' => true, 'frozen_at' => null, 'frozen_reason' => null])->save(),
        };

        if ($data['action'] === 'terminate') {
            $user->revokeAllTokens();
        }

        Audit::log('user_'.$data['action'], $user, "{$user->name}: {$data['action']}", ['reason' => $data['reason'] ?? null]);

        return ApiResponse::success(null, __('api.saved'));
    }

    /* ══ Finance ledger ═══════════════════════════════════════════════ */

    public function ledger(Request $request): JsonResponse
    {
        $editionId = $request->integer('edition_id') ?: Roster::currentEditionId();
        $base = FinanceTransaction::where('edition_id', $editionId);

        $income = (float) (clone $base)->where('type', 'income')->sum('amount');
        $expense = (float) (clone $base)->where('type', 'expense')->sum('amount');

        $byCategory = (clone $base)->select('type', 'category', DB::raw('SUM(amount) as total'), DB::raw('COUNT(*) as entries'))
            ->groupBy('type', 'category')->orderByDesc('total')->get()
            ->map(fn ($r) => ['type' => $r->type, 'category' => $r->category, 'total' => (float) $r->total, 'entries' => (int) $r->entries]);

        $byMonth = (clone $base)->select(DB::raw("DATE_FORMAT(transaction_date, '%Y-%m') as month"), 'type', DB::raw('SUM(amount) as total'))
            ->groupBy('month', 'type')->orderBy('month')->get()
            ->groupBy('month')->map(fn ($rows, $month) => [
                'month'   => $month,
                'income'  => (float) $rows->where('type', 'income')->sum('total'),
                'expense' => (float) $rows->where('type', 'expense')->sum('total'),
            ])->values();

        return ApiResponse::success([
            'edition'     => Edition::find($editionId, ['id', 'name']),
            'income'      => $income,
            'expense'     => $expense,
            'balance'     => $income - $expense,
            'by_category' => $byCategory,
            'by_month'    => $byMonth,
        ]);
    }
}
