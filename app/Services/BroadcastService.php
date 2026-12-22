<?php

namespace App\Services;

use App\Models\BattingScorecard;
use App\Models\BowlingScorecard;
use App\Models\BroadcastState;
use App\Models\CricketMatch;
use App\Models\MatchSquad;
use App\Models\Player;
use App\Models\PlayerEditionStat;
use App\Models\PlayerEditionTeam;
use App\Models\User;
use App\Support\Overs;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;

/**
 * Stream graphics G1–G9 (spec §4): what is on air for a match, and the data
 * each graphic needs. The director panel in the app sets the state; the
 * transparent browser source /embed/match/{id}/graphics polls payload().
 *
 * Auto mode picks graphics from the match situation: line-ups before the
 * start, a rotation (partnership, batter, bowler, leaders) during play with
 * "need X from Y" in every other slot once 30 balls or fewer are left in a
 * chase, and the summary at the breaks and at the end.
 */
class BroadcastService
{
    public const GRAPHICS = [
        'g1' => 'Line-ups',
        'g2' => 'Need X from Y',
        'g3' => 'Batter profile',
        'g4' => 'Bowler profile',
        'g5' => 'Partnership',
        'g6' => 'Top run scorers',
        'g7' => 'Top wicket takers',
        'g8' => 'Coming up / no data yet',
        'g9' => 'Match summary',
    ];

    /** Auto mode: a graphic is on for SHOW seconds out of every CYCLE. */
    private const CYCLE = 45;
    private const SHOW = 15;

    public function __construct(private readonly ScoreboardService $scoreboard)
    {
    }

    public function state(CricketMatch $match): BroadcastState
    {
        return BroadcastState::firstOrNew(['match_id' => $match->id], ['auto' => false, 'revision' => 0]);
    }

    public function set(CricketMatch $match, ?string $graphic, array $params, bool $auto, User $user): BroadcastState
    {
        $state = $this->state($match);
        $state->fill(['graphic' => $graphic, 'params' => $params ?: null, 'auto' => $auto]);
        $state->revision = (int) $state->revision + 1;
        $state->updated_by = $user->id;
        $state->updated_at = now();
        $state->save();

        return $state;
    }

    /** What the browser source draws right now. Cached for 2 seconds. */
    public function payload(CricketMatch $match): array
    {
        $slot = intdiv(time(), self::CYCLE);
        $inShow = time() % self::CYCLE >= self::CYCLE - self::SHOW;

        // The revision is in the key, so a director change shows on the next poll.
        $state = $this->state($match);

        return Cache::remember("broadcast_payload_{$match->id}:{$state->revision}:{$slot}:".(int) $inShow, 2, function () use ($match, $state, $slot, $inShow) {
            $match->loadMissing(['homeTeam', 'awayTeam', 'edition']);
            $snap = $this->scoreboard->snapshot($match);

            [$graphic, $params] = $state->auto
                ? $this->autoPick($match, $snap, $slot, $inShow)
                : [$state->graphic, (array) ($state->params ?? [])];

            $data = $graphic ? $this->data($match, $graphic, $params, $snap) : null;

            return [
                'revision' => implode('.', [(int) $state->revision, $graphic ?? '-', md5(json_encode($data))]),
                'graphic'  => $data === null ? null : $graphic,
                'auto'     => (bool) $state->auto,
                'data'     => $data,
                'theme'    => $this->theme($match),
            ];
        });
    }

    /** Previews for the director panel: which graphics have data right now. */
    public function available(CricketMatch $match): array
    {
        $snap = $this->scoreboard->snapshot($match);

        return collect(self::GRAPHICS)->map(fn ($label, $key) => [
            'key'       => $key,
            'label'     => $label,
            'available' => $this->data($match, $key, [], $snap) !== null,
        ])->values()->all();
    }

    /** @return array{0: ?string, 1: array} */
    private function autoPick(CricketMatch $match, array $snap, int $slot, bool $inShow): array
    {
        $current = $snap['current'] ?? null;
        $inningsCount = count($snap['innings'] ?? []);

        if ($match->status === 'completed') {
            return ['g9', []];
        }

        if (! $current || $inningsCount === 0) {
            return [$slot % 2 ? 'g8' : 'g1', []];
        }

        if (! empty($current['completed'])) {
            return ['g9', []]; // innings break
        }

        if (! $inShow) {
            return [null, []];
        }

        $chase = ! empty($current['target']) && ($current['balls_left'] ?? 99) <= 30 && ($current['need'] ?? 0) > 0;
        if ($chase && $slot % 2 === 0) {
            return ['g2', []];
        }

        $rotation = ['g5', 'g3', 'g4', 'g6', 'g7'];

        return [$rotation[$slot % count($rotation)], []];
    }

    public function data(CricketMatch $match, string $graphic, array $params, ?array $snap = null): ?array
    {
        $snap ??= $this->scoreboard->snapshot($match);
        $current = $snap['current'] ?? null;

        return match ($graphic) {
            'g1' => $this->lineups($match, $snap),
            'g2' => $this->need($snap),
            'g3' => $this->batter($match, (int) ($params['player_id'] ?? ($current['striker']['id'] ?? 0)), $snap),
            'g4' => $this->bowler($match, (int) ($params['player_id'] ?? ($current['bowler']['id'] ?? 0)), $snap),
            'g5' => $this->partnership($snap),
            'g6' => $this->leaders($match, 'runs'),
            'g7' => $this->leaders($match, 'wickets'),
            'g8' => $this->comingUp($match, $snap),
            'g9' => $this->summary($match, $snap),
            default => null,
        };
    }

    /* ── G1 line-ups / VS ─────────────────────────────────────────── */

    private function lineups(CricketMatch $match, array $snap): array
    {
        $side = function (int $teamId) use ($match) {
            $squad = MatchSquad::where('match_id', $match->id)->where('team_id', $teamId)->with('player:id,name')->orderBy('batting_order')->get();

            $names = $squad->isNotEmpty()
                ? $squad->map(fn ($s) => ['name' => $s->player?->name, 'captain' => (bool) $s->is_captain, 'keeper' => (bool) $s->is_wicket_keeper])
                : PlayerEditionTeam::where('team_id', $teamId)->where('edition_id', $match->edition_id)->with('player:id,name')->get()
                    ->sortByDesc('is_captain')->map(fn ($r) => ['name' => $r->player?->name, 'captain' => (bool) $r->is_captain, 'keeper' => false]);

            return $names->filter(fn ($n) => $n['name'])->take(15)->values()->all();
        };

        return [
            'title' => $this->matchTitle($match),
            'home'  => $snap['teams']['home'] + ['players' => $side((int) $match->home_team_id)],
            'away'  => $snap['teams']['away'] + ['players' => $side((int) $match->away_team_id)],
            'toss'  => $snap['match']['toss'] ?? null,
            'venue' => $match->venue,
        ];
    }

    /* ── G2 need X from Y ─────────────────────────────────────────── */

    private function need(array $snap): ?array
    {
        $c = $snap['current'] ?? null;

        if (! $c || empty($c['target']) || ! empty($c['completed']) || ($c['need'] ?? 0) <= 0) {
            return null;
        }

        return [
            'team'      => $c['team_name'],
            'team_short' => $c['team'],
            'need'      => (int) $c['need'],
            'balls'     => (int) $c['balls_left'],
            'target'    => (int) $c['target'],
            'score'     => $c['score'],
            'overs'     => $c['overs'],
            'required_rate' => $c['required_rate'],
            'headline'  => "{$c['team']} need {$c['need']} run".($c['need'] == 1 ? '' : 's')." from {$c['balls_left']} ball".($c['balls_left'] == 1 ? '' : 's'),
        ];
    }

    /* ── G3 / G4 profiles ─────────────────────────────────────────── */

    public function batter(CricketMatch $match, int $playerId, ?array $snap = null): ?array
    {
        $player = $playerId ? Player::find($playerId) : null;
        if (! $player) {
            return null;
        }

        $card = BattingScorecard::where('match_id', $match->id)->where('player_id', $playerId)->latest('id')->first();
        $edition = PlayerEditionStat::where('player_id', $playerId)->where('edition_id', $match->edition_id)->first();

        return [
            'player' => $this->playerLine($player, $match),
            'match'  => $card && $card->dismissal_type !== 'did_not_bat' ? [
                'runs' => (int) $card->runs_scored, 'balls' => (int) $card->balls_faced,
                'fours' => (int) $card->fours, 'sixes' => (int) $card->sixes, 'dots' => (int) $card->dots,
                'strike_rate' => round((float) $card->strike_rate, 1),
                'not_out' => in_array($card->dismissal_type, ['not_out', 'retired_hurt'], true),
            ] : null,
            'edition' => $edition ? $this->battingStats($edition) : null,
            'career'  => $this->careerBatting($playerId),
        ];
    }

    public function bowler(CricketMatch $match, int $playerId, ?array $snap = null): ?array
    {
        $player = $playerId ? Player::find($playerId) : null;
        if (! $player) {
            return null;
        }

        $card = BowlingScorecard::where('match_id', $match->id)->where('player_id', $playerId)->latest('id')->first();
        $edition = PlayerEditionStat::where('player_id', $playerId)->where('edition_id', $match->edition_id)->first();

        return [
            'player' => $this->playerLine($player, $match),
            'match'  => $card ? [
                'overs' => Overs::display((int) $card->overs_bowled_balls), 'maidens' => (int) $card->maidens,
                'runs' => (int) $card->runs_conceded, 'wickets' => (int) $card->wickets, 'dots' => (int) $card->dots,
                'economy' => round((float) $card->economy, 2),
                'figures' => "{$card->wickets}/{$card->runs_conceded}",
            ] : null,
            'edition' => $edition ? $this->bowlingStats($edition) : null,
            'career'  => $this->careerBowling($playerId),
        ];
    }

    public function battingStats(PlayerEditionStat $s): array
    {
        return [
            'matches' => (int) $s->matches_played, 'innings' => (int) $s->innings_batted, 'runs' => (int) $s->total_runs,
            'best' => $s->highest_score.($s->highest_score_not_out ? '*' : ''),
            'average' => round((float) $s->batting_average, 2), 'strike_rate' => round((float) $s->batting_strike_rate, 1),
            'fifties' => (int) $s->fifties, 'hundreds' => (int) $s->centuries,
            'fours' => (int) $s->total_fours, 'sixes' => (int) $s->total_sixes, 'dots' => (int) $s->batting_dots,
        ];
    }

    public function bowlingStats(PlayerEditionStat $s): array
    {
        return [
            'matches' => (int) $s->matches_played, 'innings' => (int) $s->innings_bowled, 'wickets' => (int) $s->total_wickets,
            'best' => $s->total_wickets > 0 ? "{$s->best_bowling_wickets}/{$s->best_bowling_runs}" : '—',
            'economy' => round((float) $s->bowling_economy, 2), 'average' => round((float) $s->bowling_average, 2),
            'overs' => Overs::display((int) $s->balls_bowled), 'maidens' => (int) $s->total_maidens,
            'dots' => (int) $s->dot_balls, 'three_wickets' => (int) $s->three_wicket_hauls, 'five_wickets' => (int) $s->five_wicket_hauls,
        ];
    }

    public function careerBatting(int $playerId): array
    {
        $all = PlayerEditionStat::where('player_id', $playerId)->get();
        $top = $all->sortBy([['highest_score', 'desc'], fn ($a, $b) => (int) $b->highest_score_not_out <=> (int) $a->highest_score_not_out])->first();
        $outs = max(0, (int) $all->sum('innings_batted') - (int) $all->sum('not_outs'));
        $runs = (int) $all->sum('total_runs');
        $balls = (int) $all->sum('balls_faced');

        return [
            'editions' => $all->count(), 'matches' => (int) $all->sum('matches_played'), 'runs' => $runs,
            'best' => $top ? $top->highest_score.($top->highest_score_not_out ? '*' : '') : '—',
            'average' => $outs > 0 ? round($runs / $outs, 2) : $runs,
            'strike_rate' => $balls > 0 ? round($runs * 100 / $balls, 1) : 0,
            'fifties' => (int) $all->sum('fifties'), 'hundreds' => (int) $all->sum('centuries'),
        ];
    }

    public function careerBowling(int $playerId): array
    {
        $all = PlayerEditionStat::where('player_id', $playerId)->get();
        $best = $all->where('total_wickets', '>', 0)->sortBy([['best_bowling_wickets', 'desc'], ['best_bowling_runs', 'asc']])->first();
        $balls = (int) $all->sum('balls_bowled');
        $runs = (int) $all->sum('runs_conceded');
        $wkts = (int) $all->sum('total_wickets');

        return [
            'editions' => $all->count(), 'matches' => (int) $all->sum('matches_played'), 'wickets' => $wkts,
            'best' => $best ? "{$best->best_bowling_wickets}/{$best->best_bowling_runs}" : '—',
            'economy' => $balls > 0 ? round($runs * 6 / $balls, 2) : 0,
            'three_wickets' => (int) $all->sum('three_wicket_hauls'), 'five_wickets' => (int) $all->sum('five_wicket_hauls'),
        ];
    }

    /* ── G5 partnership ───────────────────────────────────────────── */

    private function partnership(array $snap): ?array
    {
        $c = $snap['current'] ?? null;

        if (! $c || empty($c['partnership']) || ! empty($c['completed'])) {
            return null;
        }

        return [
            'team'        => $c['team_name'],
            'partnership' => $c['partnership'],
            'striker'     => $c['striker'],
            'non_striker' => $c['non_striker'],
            'score'       => $c['score'],
            'overs'       => $c['overs'],
        ];
    }

    /* ── G6 / G7 leaders ──────────────────────────────────────────── */

    private function leaders(CricketMatch $match, string $kind): ?array
    {
        $q = PlayerEditionStat::where('edition_id', $match->edition_id)->with(['player:id,name,photo', 'team:id,short_code,name,primary_color']);

        $rows = $kind === 'runs'
            ? $q->where('total_runs', '>', 0)->orderByDesc('total_runs')->orderByDesc('batting_strike_rate')->limit(5)->get()
                ->map(fn ($s) => [
                    'name' => $s->player?->name, 'photo' => $this->media($s->player?->photo), 'team' => $s->team?->short_code,
                    'value' => (int) $s->total_runs, 'sub' => "Inns {$s->innings_batted} · SR ".round((float) $s->batting_strike_rate, 1).' · Best '.$s->highest_score.($s->highest_score_not_out ? '*' : ''),
                ])
            : $q->where('total_wickets', '>', 0)->orderByDesc('total_wickets')->orderBy('bowling_economy')->limit(5)->get()
                ->map(fn ($s) => [
                    'name' => $s->player?->name, 'photo' => $this->media($s->player?->photo), 'team' => $s->team?->short_code,
                    'value' => (int) $s->total_wickets, 'sub' => "Best {$s->best_bowling_wickets}/{$s->best_bowling_runs} · Econ ".round((float) $s->bowling_economy, 2),
                ]);

        if ($rows->isEmpty()) {
            return null;
        }

        return [
            'title'   => $kind === 'runs' ? 'Top Run Scorers' : 'Top Wicket Takers',
            'unit'    => $kind === 'runs' ? 'Runs' : 'Wkts',
            'edition' => $match->edition?->name,
            'rows'    => $rows->values()->all(),
        ];
    }

    /* ── G8 coming up / no data yet ───────────────────────────────── */

    private function comingUp(CricketMatch $match, array $snap): array
    {
        return [
            'title'     => $this->matchTitle($match),
            'home'      => $snap['teams']['home'],
            'away'      => $snap['teams']['away'],
            'starts_at' => $snap['match']['starts_at'] ?? null,
            'venue'     => $match->venue,
            'message'   => match ($match->status) {
                'upcoming'  => 'Match starts soon',
                'postponed' => 'Match postponed',
                'abandoned' => 'Match abandoned',
                default     => 'Stay tuned',
            },
        ];
    }

    /* ── G9 match summary ─────────────────────────────────────────── */

    public function summary(CricketMatch $match, ?array $snap = null): ?array
    {
        $match->loadMissing(['innings' => fn ($q) => $q->orderBy('innings_number'), 'innings.battingTeam', 'innings.bowlingTeam']);

        if ($match->innings->isEmpty()) {
            return null;
        }

        $motm = $match->man_of_match_player_id ? Player::find((int) $match->man_of_match_player_id) : null;

        return [
            'title'   => $this->matchTitle($match),
            'result'  => $match->status === 'completed' ? $match->result_description : null,
            'status'  => $match->status,
            'innings' => $match->innings->map(function ($inn) {
                $bat = BattingScorecard::where('innings_id', $inn->id)->where('dismissal_type', '!=', 'did_not_bat')->with('player:id,name')
                    ->orderByDesc('runs_scored')->orderBy('balls_faced')->limit(2)->get();
                $bowl = BowlingScorecard::where('innings_id', $inn->id)->with('player:id,name')
                    ->orderByDesc('wickets')->orderBy('runs_conceded')->limit(2)->get();

                return [
                    'number' => (int) $inn->innings_number,
                    'team' => $inn->battingTeam?->name, 'team_short' => $inn->battingTeam?->short_code,
                    'colour' => $inn->battingTeam?->primary_color,
                    'score' => "{$inn->total_runs}/{$inn->total_wickets}", 'overs' => Overs::display((int) $inn->total_balls),
                    'batters' => $bat->map(fn ($b) => [
                        'name' => $b->player?->name, 'runs' => (int) $b->runs_scored, 'balls' => (int) $b->balls_faced,
                        'not_out' => in_array($b->dismissal_type, ['not_out', 'retired_hurt'], true),
                    ])->all(),
                    'bowlers' => $bowl->map(fn ($b) => [
                        'name' => $b->player?->name, 'figures' => "{$b->wickets}/{$b->runs_conceded}", 'overs' => Overs::display((int) $b->overs_bowled_balls),
                    ])->all(),
                ];
            })->all(),
            'man_of_match' => $motm ? ['name' => $motm->name, 'photo' => $this->media($motm->photo)] : null,
            'next'    => $this->nextFixture($match),
        ];
    }

    public function nextFixture(CricketMatch $match): ?array
    {
        $next = CricketMatch::with(['homeTeam:id,name,short_code,logo', 'awayTeam:id,name,short_code,logo'])
            ->where('edition_id', $match->edition_id)->whereKeyNot($match->id)
            ->whereIn('status', ['upcoming', 'live'])
            ->where('scheduled_at', '>=', now()->subHours(6))
            ->orderBy('scheduled_at')->first();

        return $next ? [
            'id' => $next->id, 'number' => $next->match_number,
            'home' => $next->homeTeam?->short_code, 'home_name' => $next->homeTeam?->name, 'home_logo' => $this->media($next->homeTeam?->logo),
            'away' => $next->awayTeam?->short_code, 'away_name' => $next->awayTeam?->name, 'away_logo' => $this->media($next->awayTeam?->logo),
            'starts_at' => $next->scheduled_at?->timezone('Asia/Karachi')->toIso8601String(),
            'venue' => $next->venue,
        ] : null;
    }

    /* ── helpers ──────────────────────────────────────────────────── */

    private function playerLine(Player $player, CricketMatch $match): array
    {
        $teamId = PlayerEditionTeam::where('player_id', $player->id)->where('edition_id', $match->edition_id)->value('team_id');
        $team = $teamId ? ($teamId == $match->home_team_id ? $match->homeTeam : ($teamId == $match->away_team_id ? $match->awayTeam : \App\Models\Team::find($teamId))) : null;

        return [
            'id' => $player->id, 'name' => $player->name, 'photo' => $this->media($player->photo),
            'role' => $player->role ? ucwords(str_replace('_', ' ', $player->role)) : null,
            'batting_style' => $player->batting_style ? ucwords(str_replace('_', ' ', $player->batting_style)) : null,
            'bowling_style' => $player->bowling_style && $player->bowling_style !== 'none' ? ucwords(str_replace('_', ' ', $player->bowling_style)) : null,
            'team' => $team?->name, 'team_short' => $team?->short_code, 'team_logo' => $this->media($team?->logo),
        ];
    }

    private function matchTitle(CricketMatch $match): string
    {
        $type = ucwords(str_replace('_', ' ', (string) $match->match_type));

        return trim(($match->edition?->name ? $match->edition->name.' · ' : '').($match->match_type === 'group' ? "Match {$match->match_number}" : $type));
    }

    /** Fixed broadcast palette: green batting, red bowling, navy text, gold numbers. */
    private function theme(CricketMatch $match): array
    {
        return ['batting' => '#0E9F6E', 'bowling' => '#E02424', 'navy' => '#0B1F44', 'gold' => '#F5B301', 'ribbon' => '#FFFFFF'];
    }

    private function media(?string $path): ?string
    {
        if (! $path) {
            return null;
        }

        return str_starts_with($path, 'http') ? $path : Storage::disk('public')->url($path);
    }
}
