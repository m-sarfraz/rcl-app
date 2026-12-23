<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Resources\BannerResource;
use App\Http\Resources\EditionResource;
use App\Http\Resources\MatchResource;
use App\Http\Resources\PlayerStatResource;
use App\Http\Resources\PollResource;
use App\Http\Resources\TeamResource;
use App\Http\Resources\VccMemberResource;
use App\Models\Banner;
use App\Models\CricketMatch;
use App\Models\Edition;
use App\Models\Notification;
use App\Models\Poll;
use App\Models\SiteSetting;
use App\Models\Team;
use App\Models\VccCabinet;
use Illuminate\Http\JsonResponse;
use App\Services\MatchStatisticsService;
use App\Support\ApiResponse;

class HomeController extends Controller
{
    /** One round-trip that fills the entire home screen. */
    public function index(MatchStatisticsService $stats): JsonResponse
    {
        $currentEdition = Edition::where('is_current', true)
            ->withCount(['matches', 'teams'])
            ->first()
            ?? Edition::where('edition_number', '>', 0)->orderByDesc('edition_number')->withCount(['matches', 'teams'])->first();

        $statuses = Team::editionStatuses($currentEdition?->id);
        $teams = Team::active()->orderBy('name')->get()->each(function (Team $t) use ($statuses) {
            $t->edition_status = $statuses[$t->id]['status'] ?? null;
            $t->edition_status_reason = $statuses[$t->id]['reason'] ?? null;
        });

        $withTeams = ['homeTeam', 'awayTeam', 'edition'];

        $live = CricketMatch::with([...$withTeams, 'innings'])
            ->where('status', 'live')
            ->orderBy('scheduled_at')
            ->limit(5)->get();

        $upcoming = CricketMatch::with($withTeams)
            ->where('status', 'upcoming')
            ->orderBy('scheduled_at')
            ->orderByRaw('CAST(match_number AS UNSIGNED)')
            ->limit(5)->get();

        $recent = CricketMatch::with([...$withTeams, 'winner', 'innings'])
            ->where('status', 'completed')
            ->orderByDesc('scheduled_at')
            ->limit(5)->get();

        $poll = Poll::where('is_active', true)
            ->where(fn ($q) => $q->whereNull('ends_at')->orWhere('ends_at', '>', now()))
            ->with(['options' => fn ($q) => $q->withCount('votes')->orderBy('display_order')])
            ->latest()->first();

        return ApiResponse::success([
            'current_edition'  => $currentEdition ? new EditionResource($currentEdition) : null,
            'live_matches'     => MatchResource::collection($live),
            'upcoming_matches' => MatchResource::collection($upcoming),
            'recent_matches'   => MatchResource::collection($recent),
            'active_poll'      => $poll ? new PollResource($poll) : null,
            'teams'            => TeamResource::collection($teams),
            'counts'           => [
                'teams'     => $teams->where('edition_status', 'participating')->count() ?: $teams->count(),
                'matches'   => (int) ($currentEdition?->matches_count ?? 0),
                'completed' => $currentEdition ? CricketMatch::where('edition_id', $currentEdition->id)->where('status', 'completed')->count() : 0,
                'live'      => $live->count(),
            ],
            'latest_meeting'   => ($m = \App\Models\Meeting::published()->orderByDesc('meeting_at')->first()) ? [
                'id' => $m->id, 'title' => $m->title, 'meeting_at' => $m->meeting_at?->toIso8601String(),
                'status' => $m->status, 'host' => $m->host,
            ] : null,
            'editions'         => EditionResource::collection(
                Edition::where('edition_number', '>', 0)->withCount(['matches', 'teams'])->orderByDesc('edition_number')->limit(6)->get()
            ),
            'vcc_members'      => VccMemberResource::collection(VccCabinet::active()->orderBy('display_order')->limit(30)->get()),
            'banners'          => BannerResource::collection(Banner::active()->get()),
            'ticker'           => $this->tickerItems(),
            // Top 3 of the headline boards for the home screen (cached by the service).
            'leaders'          => $this->leaders($stats, $currentEdition?->id),
        ]);
    }

    public function ticker(): JsonResponse
    {
        return ApiResponse::success($this->tickerItems());
    }

    /** Public app configuration — nothing secret ever goes in here. */
    public function settings(): JsonResponse
    {
        return ApiResponse::success([
            'league_name'         => 'Royal Champions League',
            'governing_body'      => 'Village Cricket Council',
            'ball_fraction'       => 0.17,
            'ball_fraction_note'  => 'VCC house rule: one ball counts as 0.17 of an over.',
            'meeting_notice'      => SiteSetting::get('meeting_content', ''),
            'min_app_version'     => config('rcl.min_app_version'),
            'download_url'        => config('rcl.app_download_url'),
            'current_edition_id'  => Edition::where('is_current', true)->value('id'),
        ]);
    }

    /** @return array<int, array{id:int, message:string, type:string}> */
    private function tickerItems(): array
    {
        return Notification::where('is_active', true)
            ->where('is_ticker', true)
            ->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now()))
            ->latest()->limit(10)
            ->get(['id', 'message', 'type'])
            ->map(fn ($n) => [
                'id'      => $n->id,
                'message' => $n->message,
                'type'    => $n->type,
            ])->all();
    }

    private function leaders(MatchStatisticsService $stats, ?int $editionId): array
    {
        if (! $editionId) {
            return ['top_scorers' => [], 'top_bowlers' => []];
        }

        $boards = $stats->leaderboards($editionId);

        return [
            'top_scorers' => PlayerStatResource::collection(collect($boards['orange_cap'] ?? [])->take(3)),
            'top_bowlers' => PlayerStatResource::collection(collect($boards['purple_cap'] ?? [])->take(3)),
        ];
    }
}
