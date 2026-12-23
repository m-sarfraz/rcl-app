<?php

namespace Tests\Feature;

use App\Models\BallByBallLog;
use App\Models\CricketMatch;
use App\Models\Edition;
use App\Models\Innings;
use App\Models\MatchSquad;
use App\Models\Permission;
use App\Models\Player;
use App\Models\PlayerEditionTeam;
use App\Models\Role;
use App\Models\Team;
use App\Models\User;
use App\Services\Scoring\Fingerprint;
use App\Services\ScoringService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The guarantees behind "no ball is ever lost" (spec §3.1).
 */
class ScoringIntegrityTest extends TestCase
{
    use RefreshDatabase;

    private CricketMatch $match;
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

        $edition = Edition::create(['name' => 'E', 'edition_number' => 1, 'host_village' => 'V', 'status' => 'active', 'is_current' => true]);
        $this->home = Team::create(['name' => 'Home', 'village_name' => 'H', 'short_code' => 'HOM']);
        $this->away = Team::create(['name' => 'Away', 'village_name' => 'A', 'short_code' => 'AWY']);

        foreach ([[$this->home, 'bat'], [$this->away, 'bowl']] as [$team, $list]) {
            for ($i = 0; $i < 12; $i++) {
                $p = Player::create(['name' => "{$team->short_code} {$i}", 'role' => 'batsman', 'is_active' => true]);
                PlayerEditionTeam::create(['player_id' => $p->id, 'team_id' => $team->id, 'edition_id' => $edition->id]);
                $this->{$list}[] = $p;
            }
        }

        $this->match = CricketMatch::create([
            'edition_id' => $edition->id, 'home_team_id' => $this->home->id, 'away_team_id' => $this->away->id,
            'match_number' => '1', 'venue' => 'G', 'scheduled_at' => now(), 'status' => 'live', 'overs_per_side' => 2,
        ]);
    }

    private function innings(int $number = 1): Innings
    {
        return app(ScoringService::class)->startInnings(
            $this->match->id,
            $number === 1 ? $this->home->id : $this->away->id,
            $number === 1 ? $this->away->id : $this->home->id,
            $number
        );
    }

    private function ball(int $over, int $no, array $o = []): array
    {
        return array_merge([
            'client_uuid' => (string) Str::uuid(), 'sequence' => ++$this->seq,
            'batsman_id' => $this->bat[0]->id, 'non_striker_id' => $this->bat[1]->id, 'bowler_id' => $this->bowl[0]->id,
            'over_number' => $over, 'ball_number' => $no, 'runs_scored' => 1, 'extra_runs' => 0,
        ], $o);
    }

    private function send(Innings $inn, array $balls, array $deleted = [], ?User $as = null, array $extra = [])
    {
        return $this->asApp($as ?? $this->scorer())->postJson("/api/v1/scoring/innings/{$inn->id}/sync", ['balls' => $balls, 'deleted' => $deleted] + $extra);
    }

    private ?User $scorer = null;

    private function scorer(): User
    {
        return $this->scorer ??= $this->userWithRole('scorer');
    }

    #[Test]
    public function the_fingerprint_matches_the_phone_reference_vector(): void
    {
        // Same vector as lib/scoring/__tests__/fingerprint.test.ts in the app.
        $this->assertSame('8d511429', Fingerprint::of([
            ['client_uuid' => 'b-2', 'sequence' => 2, 'runs_scored' => 0, 'extra_runs' => 1, 'is_wide' => true, 'batsman_id' => 11, 'non_striker_id' => 12, 'bowler_id' => 21],
            ['client_uuid' => 'a-1', 'sequence' => 1, 'runs_scored' => 4, 'extra_runs' => 0, 'is_four' => true, 'batsman_id' => 11, 'non_striker_id' => 12, 'bowler_id' => 21],
            ['client_uuid' => 'c-3', 'sequence' => 3, 'runs_scored' => 0, 'extra_runs' => 0, 'is_wicket' => true, 'wicket_type' => 'caught', 'out_player_id' => 11, 'batsman_id' => 11, 'non_striker_id' => 12, 'bowler_id' => 21, 'fielder_id' => 30],
        ])['hash']);
    }

    #[Test]
    public function one_bad_ball_does_not_block_the_rest(): void
    {
        $inn = $this->innings();
        $good1 = $this->ball(1, 1);
        $bad = $this->ball(1, 2, ['batsman_id' => 999999]);
        $good2 = $this->ball(1, 2);

        $res = $this->send($inn, [$good1, $bad, $good2])->assertOk();

        $this->assertSame(['saved', 'rejected', 'saved'], array_column($res->json('data.results'), 'status'));
        $this->assertSame(2, $inn->fresh()->total_runs);
        $this->assertSame(2, $res->json('data.fingerprint.count'));
    }

    #[Test]
    public function balls_arriving_out_of_order_are_scored_in_bowling_order(): void
    {
        $inn = $this->innings();
        $b1 = $this->ball(1, 1, ['runs_scored' => 4]);
        $b2 = $this->ball(1, 2, ['runs_scored' => 0, 'is_wicket' => true, 'wicket_type' => 'bowled']);
        $b3 = $this->ball(1, 3, ['runs_scored' => 6, 'batsman_id' => $this->bat[2]->id]);

        // A slow network delivers the third ball first.
        $this->send($inn, [$b3])->assertOk();
        $this->send($inn, [$b1, $b2])->assertOk();

        $after = BallByBallLog::where('innings_id', $inn->id)->inOrder()->pluck('batting_team_score_after')->all();
        $this->assertSame([4, 4, 10], array_map('intval', $after));
        $this->assertSame(1, (int) BallByBallLog::where('client_uuid', $b3['client_uuid'])->value('batting_team_wickets_after'));
    }

    #[Test]
    public function an_edit_and_an_undo_travel_by_uuid(): void
    {
        $inn = $this->innings();
        $b1 = $this->ball(1, 1, ['runs_scored' => 1]);
        $b2 = $this->ball(1, 2, ['runs_scored' => 2]);
        $this->send($inn, [$b1, $b2]);

        $b1['runs_scored'] = 4;
        $res = $this->send($inn, [$b1], [$b2['client_uuid']])->assertOk();

        $this->assertSame(['updated', 'deleted'], array_column($res->json('data.results'), 'status'));
        $this->assertSame(4, $inn->fresh()->total_runs);
        $this->assertSame(1, $inn->fresh()->total_balls);

        // Deleting again (a retry) is harmless.
        $this->send($inn, [], [$b2['client_uuid']])->assertOk();
        $this->assertSame(4, $inn->fresh()->total_runs);
    }

    #[Test]
    public function unsent_balls_of_a_closed_innings_still_arrive(): void
    {
        $inn1 = $this->innings(1);
        $this->send($inn1, [$this->ball(1, 1)]);
        $inn2 = $this->innings(2);   // moving on closes innings 1

        $this->assertTrue($inn1->fresh()->is_completed);
        $this->send($inn1, [$this->ball(1, 2, ['runs_scored' => 6])])->assertOk()
            ->assertJsonPath('data.results.0.status', 'saved');
        $this->assertSame(7, $inn1->fresh()->total_runs);
        $this->assertNotNull($inn2);
    }

    #[Test]
    public function the_server_suggests_but_never_closes_an_innings(): void
    {
        $inn = $this->innings();
        $balls = [];
        for ($i = 0; $i < 10; $i++) {
            $balls[] = $this->ball(intdiv($i, 6) + 1, $i % 6 + 1, [
                'batsman_id' => $this->bat[$i]->id, 'non_striker_id' => $this->bat[11]->id,
                'runs_scored' => 0, 'is_wicket' => true, 'wicket_type' => 'bowled',
            ]);
        }

        $this->send($inn, $balls)->assertOk()
            ->assertJsonPath('data.suggest_end', 'all_out')
            ->assertJsonPath('data.is_completed', false);

        // "Continue" (e.g. last man stands): more balls are still taken.
        $this->send($inn, [$this->ball(2, 5, ['batsman_id' => $this->bat[11]->id, 'non_striker_id' => null, 'runs_scored' => 2])])
            ->assertOk()->assertJsonPath('data.results.0.status', 'saved');

        $fp = $this->send($inn, [])->json('data.fingerprint.hash');
        $this->asApp($this->scorer())->postJson("/api/v1/scoring/innings/{$inn->id}/end", ['fingerprint' => $fp])
            ->assertOk()->assertJsonPath('data.is_completed', true);
    }

    #[Test]
    public function players_per_side_sets_when_a_side_is_all_out(): void
    {
        $this->match->update(['players_per_side' => 8]);
        $inn = $this->innings();
        $balls = [];
        for ($i = 0; $i < 7; $i++) {
            $balls[] = $this->ball(intdiv($i, 6) + 1, $i % 6 + 1, [
                'batsman_id' => $this->bat[$i]->id, 'non_striker_id' => $this->bat[11]->id,
                'runs_scored' => 0, 'is_wicket' => true, 'wicket_type' => 'bowled',
            ]);
        }

        $this->send($inn, $balls)->assertJsonPath('data.suggest_end', 'all_out');
    }

    #[Test]
    public function a_full_resend_makes_the_phone_the_whole_truth(): void
    {
        $inn = $this->innings();
        $keep = $this->ball(1, 1, ['runs_scored' => 4]);
        $stray = $this->ball(1, 2, ['runs_scored' => 6]);   // e.g. a ghost duplicate
        $this->send($inn, [$keep, $stray]);

        $res = $this->send($inn, [$keep], [], null, ['replace' => true])->assertOk();

        $this->assertSame(4, $inn->fresh()->total_runs);
        $this->assertSame(Fingerprint::of([$keep])['hash'], $res->json('data.fingerprint.hash'));
    }

    #[Test]
    public function finalize_is_refused_until_every_innings_is_in_sync(): void
    {
        $inn = $this->innings();
        $b1 = $this->ball(1, 1, ['runs_scored' => 4]);
        $b2 = $this->ball(1, 2, ['runs_scored' => 2]);
        $this->send($inn, [$b1]);

        // The phone holds two balls; the server has one.
        $phone = Fingerprint::of([$b1, $b2])['hash'];
        $this->asApp($this->scorer())->postJson("/api/v1/scoring/matches/{$this->match->id}/finalize", ['fingerprints' => [$inn->id => $phone]])
            ->assertStatus(409)->assertJsonPath('code', 'not_in_sync');
        $this->assertSame('live', $this->match->fresh()->status);

        $this->send($inn, [$b2]);
        $this->asApp($this->scorer())->postJson("/api/v1/scoring/matches/{$this->match->id}/finalize", ['fingerprints' => [$inn->id => $phone]])
            ->assertOk();
        $this->assertSame('completed', $this->match->fresh()->status);
    }

    #[Test]
    public function only_one_phone_scores_a_match_at_a_time(): void
    {
        $inn = $this->innings();
        $first = $this->scorer();
        $second = $this->userWithRole('scorer');

        $this->send($inn, [$this->ball(1, 1)], [], $first)->assertOk();
        $this->send($inn, [$this->ball(1, 2)], [], $second)->assertStatus(423)->assertJsonPath('code', 'scoring_locked');

        // Someone with "Correct scoring" may take over deliberately…
        $this->asApp($second)->postJson("/api/v1/scoring/matches/{$this->match->id}/claim", ['force' => true])
            ->assertOk()->assertJsonPath('data.took_over', true);
        $this->send($inn, [$this->ball(1, 2)], [], $second)->assertOk();

        // …and a phone that went quiet loses the lock on its own.
        $this->travel(ScoringGuardSeconds::LOCK + 5)->seconds();
        $this->send($inn, [$this->ball(1, 3)], [], $first)->assertOk();
    }

    #[Test]
    public function a_closed_match_needs_the_correct_scoring_permission(): void
    {
        $role = Role::create(['name' => 'live_only', 'slug' => 'live-only', 'display_name' => 'Live only', 'is_system' => false]);
        $role->permissions()->attach(Permission::where('name', 'scoring.score')->value('id'));
        $liveOnly = $this->userWithRole('live_only');

        $inn = $this->innings();
        $this->send($inn, [$this->ball(1, 1)]);
        $this->match->forceFill(['status' => 'completed', 'scoring_user_id' => null])->save();

        $this->send($inn, [$this->ball(1, 2)], [], $liveOnly)->assertStatus(403)->assertJsonPath('code', 'needs_edit_permission');
        $this->send($inn, [$this->ball(1, 2)], [], $this->userWithRole('senior_cabinet'))->assertOk();
    }

    #[Test]
    public function rebuild_and_reopen_work_on_a_finalized_match(): void
    {
        $inn1 = $this->innings(1);
        $this->send($inn1, [$this->ball(1, 1, ['runs_scored' => 6])]);
        $inn2 = $this->innings(2);
        $this->send($inn2, [$this->ball(1, 1, ['runs_scored' => 1, 'batsman_id' => $this->bowl[1]->id, 'non_striker_id' => $this->bowl[2]->id, 'bowler_id' => $this->bat[5]->id])]);

        $this->asApp($this->scorer())->postJson("/api/v1/scoring/matches/{$this->match->id}/finalize")->assertOk();
        $this->assertSame($this->home->id, $this->match->fresh()->winner_id);

        // Scorebook correction on the sealed match: the chase actually got 8.
        $cab = $this->userWithRole('senior_cabinet');
        $this->send($inn2, [$this->ball(1, 2, ['runs_scored' => 6, 'batsman_id' => $this->bowl[1]->id, 'non_striker_id' => $this->bowl[2]->id, 'bowler_id' => $this->bat[5]->id])], [], $cab)->assertOk();
        $this->asApp($cab)->postJson("/api/v1/scoring/matches/{$this->match->id}/rebuild")->assertOk();
        $this->assertSame($this->away->id, $this->match->fresh()->winner_id, 'Rebuild re-decides the result from the balls.');

        // Correcting a completed match needs a reason, and is recorded.
        $this->asApp($cab)->postJson("/api/v1/scoring/matches/{$this->match->id}/reopen")->assertStatus(422);
        $this->asApp($cab)->postJson("/api/v1/scoring/matches/{$this->match->id}/reopen", ['reason' => 'Paper scorebook shows a missing six'])->assertOk();
        $this->assertSame('live', $this->match->fresh()->status);
        $this->assertNull($this->match->fresh()->finalized_at);
        $correction = \App\Models\MatchCorrection::where('match_id', $this->match->id)->firstOrFail();
        $this->assertSame('Paper scorebook shows a missing six', $correction->reason);
        $this->assertSame($this->away->id, $correction->before['winner']);
        $this->assertNull($correction->refinalized_at);
    }

    #[Test]
    public function anyone_who_plays_joins_the_match_squad_without_a_line_up(): void
    {
        $inn = $this->innings();
        $this->send($inn, [$this->ball(1, 1)]);

        $this->assertEqualsCanonicalizing(
            [$this->bat[0]->id, $this->bat[1]->id],
            MatchSquad::where('match_id', $this->match->id)->where('team_id', $this->home->id)->pluck('player_id')->all()
        );
        $this->assertTrue(MatchSquad::where('match_id', $this->match->id)->where('team_id', $this->away->id)->where('player_id', $this->bowl[0]->id)->exists());
    }

    #[Test]
    public function the_state_endpoint_returns_every_innings_with_its_fingerprint(): void
    {
        $inn1 = $this->innings(1);
        $b = $this->ball(1, 1);
        $this->send($inn1, [$b]);

        $this->asApp($this->scorer())->getJson("/api/v1/scoring/matches/{$this->match->id}/state")->assertOk()
            ->assertJsonPath('data.innings.0.fingerprint.hash', Fingerprint::of([$b])['hash'])
            ->assertJsonPath('data.innings.0.balls.0.client_uuid', $b['client_uuid'])
            ->assertJsonPath('data.players_per_side', 11);
    }
}

/** Mirrors ScoringGuard::LOCK_SECONDS for readability in the test above. */
final class ScoringGuardSeconds
{
    public const LOCK = \App\Services\Scoring\ScoringGuard::LOCK_SECONDS;
}
