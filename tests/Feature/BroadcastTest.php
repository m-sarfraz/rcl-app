<?php

namespace Tests\Feature;

use App\Models\BattingScorecard;
use App\Models\BowlingScorecard;
use App\Models\CricketMatch;
use App\Models\Edition;
use App\Models\Innings;
use App\Models\Player;
use App\Models\PlayerEditionStat;
use App\Models\PlayerEditionTeam;
use App\Models\Team;
use App\Models\User;
use App\Services\ScoringService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Stream graphics G1–G9, the director panel and the new stats (spec §4).
 */
class BroadcastTest extends TestCase
{
    use RefreshDatabase;

    private CricketMatch $match;
    private Edition $edition;
    private Team $home;
    private Team $away;
    /** @var Player[] */
    private array $bat = [];
    /** @var Player[] */
    private array $bowl = [];
    private int $seq = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedAccess();
        Cache::flush();

        $this->edition = Edition::create(['name' => 'E', 'edition_number' => 1, 'host_village' => 'V', 'status' => 'active', 'is_current' => true]);
        $this->home = Team::create(['name' => 'Home', 'village_name' => 'H', 'short_code' => 'HOM']);
        $this->away = Team::create(['name' => 'Away', 'village_name' => 'A', 'short_code' => 'AWY']);

        foreach ([[$this->home, 'bat'], [$this->away, 'bowl']] as [$team, $list]) {
            for ($i = 0; $i < 11; $i++) {
                $p = Player::create(['name' => "{$team->short_code} {$i}", 'role' => 'batsman', 'is_active' => true]);
                PlayerEditionTeam::create(['player_id' => $p->id, 'team_id' => $team->id, 'edition_id' => $this->edition->id]);
                $this->{$list}[] = $p;
            }
        }

        $this->match = CricketMatch::create([
            'edition_id' => $this->edition->id, 'home_team_id' => $this->home->id, 'away_team_id' => $this->away->id,
            'match_number' => '1', 'venue' => 'G', 'scheduled_at' => now(), 'status' => 'live', 'overs_per_side' => 2,
        ]);
    }

    private function innings(int $number): Innings
    {
        return app(ScoringService::class)->startInnings(
            $this->match->id,
            $number === 1 ? $this->home->id : $this->away->id,
            $number === 1 ? $this->away->id : $this->home->id,
            $number
        );
    }

    private function ball(array $o = []): array
    {
        return array_merge([
            'client_uuid' => (string) Str::uuid(), 'sequence' => ++$this->seq,
            'batsman_id' => $this->bat[0]->id, 'non_striker_id' => $this->bat[1]->id, 'bowler_id' => $this->bowl[0]->id,
            'over_number' => 1, 'ball_number' => 1, 'runs_scored' => 0, 'extra_runs' => 0,
        ], $o);
    }

    private ?User $scorer = null;

    private function scorer(): User
    {
        return $this->scorer ??= $this->userWithRole('scorer');
    }

    /** Edition stats only count completed matches. */
    private function complete(): void
    {
        $this->match->update(['status' => 'completed']);
        app(\App\Services\MatchStatisticsService::class)->syncEditionStatsForMatch($this->match->fresh());
    }

    private function sync(Innings $inn, array $balls): void
    {
        $this->asApp($this->scorer())
            ->postJson("/api/v1/scoring/innings/{$inn->id}/sync", ['balls' => $balls])
            ->assertOk();
    }

    /** 1st over: dot, 4, wide, bye 1 (dot for bowler), 0, wicket (bowled). */
    private function playOver(Innings $inn): void
    {
        $this->sync($inn, [
            $this->ball(['ball_number' => 1]),
            $this->ball(['ball_number' => 2, 'runs_scored' => 4, 'is_four' => true]),
            $this->ball(['ball_number' => 2, 'is_wide' => true, 'extra_runs' => 1]),
            $this->ball(['ball_number' => 3, 'is_bye' => true, 'extra_runs' => 1]),
            $this->ball(['ball_number' => 4, 'batsman_id' => $this->bat[1]->id, 'non_striker_id' => $this->bat[0]->id]),
            $this->ball(['ball_number' => 5, 'batsman_id' => $this->bat[1]->id, 'non_striker_id' => $this->bat[0]->id, 'is_wicket' => true, 'wicket_type' => 'bowled', 'out_player_id' => $this->bat[1]->id]),
        ]);
    }

    #[Test]
    public function dots_are_counted_for_batter_and_bowler(): void
    {
        $inn = $this->innings(1);
        $this->playOver($inn);

        $b0 = BattingScorecard::where('innings_id', $inn->id)->where('player_id', $this->bat[0]->id)->first();
        $b1 = BattingScorecard::where('innings_id', $inn->id)->where('player_id', $this->bat[1]->id)->first();
        // bat0 faced: dot, four, bye  → 2 dots (bye = nothing off the bat). The wide is not faced.
        $this->assertSame(2, (int) $b0->dots);
        // bat1 faced: dot, wicket → 2 dots
        $this->assertSame(2, (int) $b1->dots);

        // Bowler: dot, bye, dot, wicket = 4 dots (four and wide aren't).
        $this->assertSame(4, (int) BowlingScorecard::where('innings_id', $inn->id)->value('dots'));
    }

    #[Test]
    public function best_batting_carries_the_not_out_star_and_three_wicket_hauls_count(): void
    {
        $inn = $this->innings(1);

        // bat0 scores 12 not out; bowl0 takes 3 wickets.
        $balls = [];
        for ($i = 1; $i <= 3; $i++) {
            $balls[] = $this->ball(['ball_number' => $i, 'runs_scored' => 4, 'is_four' => true]);
        }
        foreach ([1, 2, 3] as $k => $n) {
            $balls[] = $this->ball(['ball_number' => 4 + $k, 'batsman_id' => $this->bat[$n]->id, 'non_striker_id' => $this->bat[0]->id,
                'is_wicket' => true, 'wicket_type' => 'bowled', 'out_player_id' => $this->bat[$n]->id]);
        }
        $this->sync($inn, $balls);
        $this->complete();

        $bat = PlayerEditionStat::where('player_id', $this->bat[0]->id)->where('edition_id', $this->edition->id)->first();
        $this->assertSame(12, (int) $bat->highest_score);
        $this->assertTrue($bat->highest_score_not_out);
        $this->assertSame(3, (int) $bat->highest_score_balls);

        $bowler = PlayerEditionStat::where('player_id', $this->bowl[0]->id)->where('edition_id', $this->edition->id)->first();
        $this->assertSame(1, (int) $bowler->three_wicket_hauls);
        $this->assertSame(3, (int) $bowler->dot_balls);
    }

    #[Test]
    public function the_director_needs_broadcast_control(): void
    {
        $this->getJson("/api/v1/broadcast/matches/{$this->match->id}")->assertStatus(401);
        $this->asApp($this->userWithRole('fan'))->getJson("/api/v1/broadcast/matches/{$this->match->id}")->assertForbidden();
        $this->asApp($this->userWithRole('captain', ['team_id' => $this->home->id]))
            ->putJson("/api/v1/broadcast/matches/{$this->match->id}", ['graphic' => 'g6'])->assertForbidden();
    }

    #[Test]
    public function the_director_puts_a_graphic_on_air_and_the_browser_source_follows(): void
    {
        $inn = $this->innings(1);
        $this->playOver($inn);
        $scorer = $this->scorer();

        $this->asApp($scorer)->putJson("/api/v1/broadcast/matches/{$this->match->id}", [
            'graphic' => 'g4', 'params' => ['player_id' => $this->bowl[0]->id],
        ])->assertOk()
            ->assertJsonPath('data.graphic', 'g4')
            ->assertJsonPath('data.revision', 1)
            ->assertJsonPath('data.on_air.graphic', 'g4')
            ->assertJsonPath('data.on_air.data.player.id', $this->bowl[0]->id)
            ->assertJsonPath('data.on_air.data.match.dots', 4);

        $this->assertDatabaseHas('activity_logs', ['action' => 'broadcast_changed']);

        $this->getJson("/embed/match/{$this->match->id}/graphics.json")
            ->assertOk()
            ->assertHeader('Access-Control-Allow-Origin', '*')
            ->assertJsonPath('graphic', 'g4')
            ->assertJsonPath('data.match.figures', '1/5'); // 4 + the wide; the bye is not the bowler's

        $this->get("/embed/match/{$this->match->id}/graphics")->assertOk()->assertSee('graphics.json', false);

        // Clearing takes it off air.
        $this->asApp($scorer)->putJson("/api/v1/broadcast/matches/{$this->match->id}", ['graphic' => null])->assertOk();
        $this->getJson("/embed/match/{$this->match->id}/graphics.json")->assertJsonPath('graphic', null);
    }

    #[Test]
    public function unknown_graphics_and_players_are_refused(): void
    {
        $scorer = $this->userWithRole('scorer');

        $this->asApp($scorer)->putJson("/api/v1/broadcast/matches/{$this->match->id}", ['graphic' => 'g99'])->assertStatus(422);
        $this->asApp($scorer)->putJson("/api/v1/broadcast/matches/{$this->match->id}", ['graphic' => 'g3', 'params' => ['player_id' => 999999]])->assertStatus(422);
    }

    #[Test]
    public function graphics_without_data_stay_off_air(): void
    {
        // No innings yet: profiles, partnership, chase and summary have nothing to show.
        $this->asApp($this->userWithRole('scorer'))->getJson("/api/v1/broadcast/matches/{$this->match->id}")
            ->assertOk()
            ->assertJsonPath('data.graphics.0.available', true)  // g1 line-ups
            ->assertJsonPath('data.graphics.1.available', false) // g2
            ->assertJsonPath('data.graphics.4.available', false) // g5
            ->assertJsonPath('data.graphics.7.available', true)  // g8
            ->assertJsonPath('data.graphics.8.available', false); // g9
    }

    #[Test]
    public function need_x_from_y_appears_in_a_chase(): void
    {
        $first = $this->innings(1);
        $this->playOver($first);
        // First innings: 6 runs (4 + wide + bye).
        $this->asApp($this->scorer())->postJson("/api/v1/scoring/innings/{$first->id}/end")->assertOk();
        $second = $this->innings(2);

        $this->assertNotNull($second->fresh()->target);

        $data = app(\App\Services\BroadcastService::class)->data($this->match->fresh(), 'g2', []);
        $this->assertSame((int) $second->fresh()->target, $data['need']);
        $this->assertSame(12, $data['balls']);
        $this->assertStringContainsString('from 12 balls', $data['headline']);
    }

    #[Test]
    public function auto_mode_shows_the_summary_when_the_match_is_over(): void
    {
        $inn = $this->innings(1);
        $this->playOver($inn);

        $this->asApp($this->userWithRole('scorer'))->putJson("/api/v1/broadcast/matches/{$this->match->id}", ['auto' => true])
            ->assertOk()->assertJsonPath('data.auto', true);

        $this->match->update(['status' => 'completed']);
        Cache::flush();

        $this->getJson("/embed/match/{$this->match->id}/graphics.json")
            ->assertJsonPath('auto', true)
            ->assertJsonPath('graphic', 'g9')
            ->assertJsonPath('data.innings.0.score', '6/1');
    }

    #[Test]
    public function the_public_profile_card_has_batting_and_bowling(): void
    {
        $inn = $this->innings(1);
        $this->playOver($inn);
        $this->complete();

        $this->getJson("/api/v1/players/{$this->bat[0]->id}/profile?match_id={$this->match->id}")
            ->assertOk()
            ->assertJsonPath('data.batting.player.name', $this->bat[0]->name)
            ->assertJsonPath('data.batting.match.runs', 4)
            ->assertJsonPath('data.batting.edition.runs', 4)
            ->assertJsonPath('data.batting.career.runs', 4);

        $this->getJson("/api/v1/players/{$this->bowl[0]->id}/profile")
            ->assertOk()
            ->assertJsonPath('data.bowling.edition.wickets', 1)
            ->assertJsonPath('data.bowling.edition.dots', 4);
    }
}
