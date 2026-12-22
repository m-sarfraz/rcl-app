<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Manage\Roster;
use App\Models\CricketMatch;
use App\Models\Player;
use App\Models\PlayerEditionStat;
use App\Services\BroadcastService;
use App\Support\ApiResponse;
use App\Support\Audit;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Director panel (broadcast.control) and the public player profile cards.
 */
class BroadcastController extends Controller
{
    public function __construct(private readonly BroadcastService $broadcast)
    {
    }

    public function show(CricketMatch $match): JsonResponse
    {
        $state = $this->broadcast->state($match);

        return ApiResponse::success([
            'match_id'   => $match->id,
            'graphic'    => $state->graphic,
            'params'     => $state->params ?? (object) [],
            'auto'       => (bool) $state->auto,
            'revision'   => (int) $state->revision,
            'graphics'   => $this->broadcast->available($match),
            'on_air'     => $this->broadcast->payload($match),
            'source_url' => route('embed.graphics', $match),
        ]);
    }

    public function update(Request $request, CricketMatch $match): JsonResponse
    {
        $data = $request->validate([
            'graphic'          => ['nullable', Rule::in(array_keys(BroadcastService::GRAPHICS))],
            'auto'             => ['sometimes', 'boolean'],
            'params'           => ['sometimes', 'array'],
            'params.player_id' => ['sometimes', 'nullable', 'integer', 'exists:players,id'],
        ]);

        $state = $this->broadcast->set(
            $match, $data['graphic'] ?? null, array_filter($data['params'] ?? [], fn ($v) => $v !== null),
            (bool) ($data['auto'] ?? false), $request->user()
        );

        Audit::log('broadcast_changed', $match, 'Stream graphic: '.($state->auto ? 'auto' : ($state->graphic ?? 'cleared')));

        return $this->show($match);
    }

    /** Batter and bowler profile for the app's player cards (public). */
    public function profile(Request $request, Player $player): JsonResponse
    {
        $match = $request->integer('match_id') ? CricketMatch::find($request->integer('match_id')) : null;
        $editionId = $match?->edition_id ?? Roster::currentEditionId();
        $match ??= new CricketMatch(['edition_id' => $editionId]);

        $edition = PlayerEditionStat::where('player_id', $player->id)->where('edition_id', $editionId)->first();

        return ApiResponse::success([
            'batting' => array_merge($this->broadcast->batter($match, $player->id) ?? [], [
                'edition' => $edition ? $this->broadcast->battingStats($edition) : null,
            ]),
            'bowling' => array_merge($this->broadcast->bowler($match, $player->id) ?? [], [
                'edition' => $edition ? $this->broadcast->bowlingStats($edition) : null,
            ]),
        ]);
    }
}
