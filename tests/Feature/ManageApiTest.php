<?php

namespace Tests\Feature;

use App\Models\ActivityLog;
use App\Models\CricketMatch;
use App\Models\Edition;
use App\Models\Innings;
use App\Models\Player;
use App\Models\Team;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class ManageApiTest extends TestCase
{
    use RefreshDatabase;

    private Edition $edition;
    private Team $home;
    private Team $away;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedAccess();

        $this->edition = Edition::create(['name' => 'RCL 99', 'edition_number' => 99, 'host_village' => 'Testville', 'status' => 'active', 'is_current' => true]);
        $this->home = Team::create(['name' => 'Home CC', 'village_name' => 'Home', 'short_code' => 'HOM']);
        $this->away = Team::create(['name' => 'Away CC', 'village_name' => 'Away', 'short_code' => 'AWY']);
        $this->edition->teams()->attach([$this->home->id, $this->away->id]);
    }

    private function fixture(array $over = []): array
    {
        return $over + [
            'edition_id' => $this->edition->id, 'home_team_id' => $this->home->id, 'away_team_id' => $this->away->id,
            'match_number' => '7', 'match_type' => 'group', 'venue' => 'Main Ground',
            'scheduled_at' => now()->addDays(3)->toDateTimeString(), 'overs_per_side' => 10,
        ];
    }

    private function fresh(): void
    {
        $this->app['auth']->forgetGuards();
    }

    #[Test]
    public function senior_cabinet_schedules_edits_and_deletes_a_fixture(): void
    {
        $cab = $this->userWithRole('senior_cabinet');

        $id = $this->asApp($cab)->postJson('/api/v1/manage/matches', $this->fixture())
            ->assertCreated()->assertJsonPath('data.status', 'upcoming')->json('data.id');

        $this->asApp()->patchJson("/api/v1/manage/matches/{$id}", ['venue' => 'Second Ground'])
            ->assertOk()->assertJsonPath('data.venue', 'Second Ground')->assertJsonPath('data.overs_per_side', 10);

        $this->asApp()->getJson('/api/v1/manage/matches?team_id='.$this->home->id)->assertOk()->assertJsonPath('meta.total', 1);

        $this->assertTrue(ActivityLog::where('subject_type', 'CricketMatch')->where('subject_id', $id)->where('action', 'updated')->exists());

        $this->asApp()->deleteJson("/api/v1/manage/matches/{$id}")->assertForbidden(); // cabinet can't delete by default
        $this->asApp($this->userWithRole('super_admin'))->deleteJson("/api/v1/manage/matches/{$id}")->assertOk();
        $this->assertSoftDeleted('cricket_matches', ['id' => $id]);
    }

    #[Test]
    public function a_fan_and_a_guest_cannot_manage_anything(): void
    {
        $this->withHeaders(['X-App-Version' => '9.9.9'])->postJson('/api/v1/manage/matches', $this->fixture())->assertUnauthorized();
        $this->asApp($this->userWithRole('fan'))->postJson('/api/v1/manage/matches', $this->fixture())->assertForbidden();
        $this->fresh();
        $this->asApp()->getJson('/api/v1/manage/fines')->assertForbidden();
    }

    #[Test]
    public function a_stale_edit_is_refused_with_the_current_record(): void
    {
        $cab = $this->userWithRole('senior_cabinet');
        $match = CricketMatch::create($this->fixture());
        $loaded = $match->updated_at->toISOString();

        $this->travel(5)->seconds();
        $match->update(['venue' => 'Changed by someone else']);

        $this->asApp($cab)->patchJson("/api/v1/manage/matches/{$match->id}", ['venue' => 'Mine', 'updated_at' => $loaded])
            ->assertStatus(409)->assertJsonPath('code', 'stale')->assertJsonPath('data.venue', 'Changed by someone else');

        $this->assertSame('Changed by someone else', $match->fresh()->venue);
    }

    #[Test]
    public function teams_and_overs_lock_once_scoring_has_started(): void
    {
        $match = CricketMatch::create($this->fixture());
        Innings::create(['match_id' => $match->id, 'batting_team_id' => $this->home->id, 'bowling_team_id' => $this->away->id, 'innings_number' => 1]);

        $cab = $this->userWithRole('senior_cabinet');
        $this->asApp($cab)->patchJson("/api/v1/manage/matches/{$match->id}", ['overs_per_side' => 8])
            ->assertStatus(409)->assertJsonPath('code', 'has_scoring');
        $this->asApp()->patchJson("/api/v1/manage/matches/{$match->id}", ['venue' => 'Fine to change'])->assertOk();
        $this->fresh();
        $this->asApp($this->userWithRole('super_admin'))->deleteJson("/api/v1/manage/matches/{$match->id}")->assertStatus(409);
    }

    #[Test]
    public function a_captain_edits_only_their_own_club(): void
    {
        $captain = $this->userWithRole('captain', ['team_id' => $this->home->id]);

        $this->asApp($captain)->patchJson("/api/v1/manage/teams/{$this->home->id}", ['description' => 'Founded 1990', 'short_code' => 'HAX'])
            ->assertOk()->assertJsonPath('data.description', 'Founded 1990')->assertJsonPath('data.short_code', 'HOM');

        $this->fresh();
        $this->asApp($captain)->patchJson("/api/v1/manage/teams/{$this->away->id}", ['description' => 'Hacked'])->assertForbidden();
        $this->assertNull($this->away->fresh()->description);
    }

    #[Test]
    public function a_captain_adds_players_to_their_own_squad_only(): void
    {
        $captain = $this->userWithRole('captain', ['team_id' => $this->home->id]);
        $base = ['role' => 'batsman', 'batting_style' => 'right_hand', 'bowling_style' => 'none'];

        $pid = $this->asApp($captain)->postJson('/api/v1/manage/players', $base + ['name' => 'New Lad', 'team_id' => $this->home->id])
            ->assertCreated()->json('data.id');
        $this->assertDatabaseHas('player_team_editions', ['player_id' => $pid, 'team_id' => $this->home->id, 'edition_id' => $this->edition->id]);

        $this->fresh();
        $this->asApp($captain)->postJson('/api/v1/manage/players', $base + ['name' => 'Spy', 'team_id' => $this->away->id])->assertForbidden();

        // A captain can't change a bowling action status.
        $this->fresh();
        $this->asApp($captain)->patchJson("/api/v1/manage/players/{$pid}", ['bowling_action_status' => 'banned', 'name' => 'New Lad Jr'])
            ->assertOk()->assertJsonPath('data.bowling_action_status', 'legal');
    }

    #[Test]
    public function squads_refuse_a_player_already_in_another_club(): void
    {
        $p = Player::create(['name' => 'Taken', 'role' => 'batsman', 'is_active' => true]);
        DB::table('player_team_editions')->insert(['player_id' => $p->id, 'team_id' => $this->away->id, 'edition_id' => $this->edition->id]);

        $captain = $this->userWithRole('captain', ['team_id' => $this->home->id]);
        $this->asApp($captain)->putJson("/api/v1/manage/teams/{$this->home->id}/squad", ['add' => [$p->id], 'move' => true])
            ->assertStatus(409)->assertJsonPath('code', 'in_other_team');

        $this->fresh();
        $this->asApp($this->userWithRole('senior_cabinet'))->putJson("/api/v1/manage/teams/{$this->home->id}/squad", ['add' => [$p->id], 'move' => true])
            ->assertOk()->assertJsonPath('data.players.0.id', $p->id);
        $this->assertSame(1, DB::table('player_team_editions')->where('player_id', $p->id)->count());
    }

    #[Test]
    public function captains_must_come_from_the_squad(): void
    {
        $a = Player::create(['name' => 'A', 'role' => 'batsman', 'is_active' => true]);
        $b = Player::create(['name' => 'B', 'role' => 'batsman', 'is_active' => true]);
        DB::table('player_team_editions')->insert(['player_id' => $a->id, 'team_id' => $this->home->id, 'edition_id' => $this->edition->id]);

        $cab = $this->userWithRole('senior_cabinet');
        $this->asApp($cab)->putJson("/api/v1/manage/teams/{$this->home->id}/captains", ['captain_id' => $b->id])->assertStatus(422);
        $this->asApp()->putJson("/api/v1/manage/teams/{$this->home->id}/captains", ['captain_id' => $a->id])
            ->assertOk()->assertJsonPath('data.players.0.is_captain', true);
    }

    #[Test]
    public function fine_payments_need_their_own_permission(): void
    {
        $treasurer = $this->userWithRole('treasurer');
        $fine = \App\Models\Fine::create(['team_id' => $this->home->id, 'edition_id' => $this->edition->id, 'amount' => 500,
            'description' => 'Late', 'violation_type' => 'other', 'status' => 'unpaid', 'card_type' => 'none', 'issued_by' => $treasurer->id]);

        $res = $this->asApp($treasurer)->patchJson("/api/v1/manage/fines/{$fine->id}/status", ['status' => 'paid']);

        if ($treasurer->hasPermission('fines.status')) {
            $res->assertOk()->assertJsonPath('data.status', 'paid');
            $this->assertNotNull($fine->fresh()->paid_date);
        } else {
            $res->assertForbidden();
        }

        $this->fresh();
        $this->asApp($this->userWithRole('captain', ['team_id' => $this->home->id]))
            ->patchJson("/api/v1/manage/fines/{$fine->id}/status", ['status' => 'waived'])->assertForbidden();
    }

    #[Test]
    public function uploaded_pictures_are_reencoded_and_bad_files_refused(): void
    {
        Storage::fake('public');
        $admin = $this->userWithRole('super_admin');

        $res = $this->asApp($admin)->post("/api/v1/manage/teams/{$this->home->id}", [
            '_method' => 'PATCH', 'logo' => UploadedFile::fake()->image('logo.png', 2000, 1000),
        ], ['Accept' => 'application/json'])->assertOk();

        $path = $res->json('data.logo');
        $this->assertStringEndsWith('.webp', $path);
        Storage::disk('public')->assertExists($path);
        [$w] = getimagesizefromstring(Storage::disk('public')->get($path));
        $this->assertSame(512, $w);

        $this->fresh();
        $this->asApp($admin)->post("/api/v1/manage/teams/{$this->home->id}", [
            '_method' => 'PATCH', 'logo' => UploadedFile::fake()->createWithContent('evil.png', '<?php system($_GET["c"]); ?>'),
        ], ['Accept' => 'application/json'])->assertStatus(422);

        // Replacing the logo removes the old file.
        $this->fresh();
        $this->asApp($admin)->post("/api/v1/manage/teams/{$this->home->id}", [
            '_method' => 'PATCH', 'logo' => UploadedFile::fake()->image('new.jpg', 300, 300),
        ], ['Accept' => 'application/json'])->assertOk();
        Storage::disk('public')->assertMissing($path);
    }

    #[Test]
    public function the_same_create_sent_twice_with_one_idempotency_key_runs_once(): void
    {
        $cab = $this->userWithRole('senior_cabinet');
        $headers = ['Idempotency-Key' => 'abc-123-def-456'];

        $first = $this->asApp($cab)->withHeaders($headers)->postJson('/api/v1/manage/matches', $this->fixture())->assertCreated();
        $this->asApp()->withHeaders($headers)->postJson('/api/v1/manage/matches', $this->fixture())
            ->assertCreated()->assertJsonPath('data.id', $first->json('data.id'));

        $this->assertSame(1, CricketMatch::count());
    }

    #[Test]
    public function polls_keep_their_choices_once_voted(): void
    {
        $cab = $this->userWithRole('super_admin');
        $id = $this->asApp($cab)->postJson('/api/v1/manage/polls', [
            'question' => 'Who wins?', 'edition_id' => $this->edition->id, 'options' => ['Home', 'Away'],
        ])->assertCreated()->assertJsonCount(2, 'data.options')->json('data.id');

        $fan = $this->userWithRole('fan');
        $option = \App\Models\PollOption::where('poll_id', $id)->first();
        $this->fresh();
        $this->asApp($fan)->postJson("/api/v1/polls/{$id}/vote", ['option_id' => $option->id])->assertSuccessful();

        $this->fresh();
        $this->asApp($cab)->patchJson("/api/v1/manage/polls/{$id}", ['options' => ['X', 'Y']])->assertStatus(409);
        $this->asApp()->patchJson("/api/v1/manage/polls/{$id}", ['is_active' => false])->assertOk();
    }

    #[Test]
    public function a_manual_result_needs_a_winner_from_the_two_teams(): void
    {
        $match = CricketMatch::create($this->fixture());
        $cab = $this->userWithRole('senior_cabinet');
        $other = Team::create(['name' => 'Other', 'village_name' => 'O', 'short_code' => 'OTH']);

        $this->asApp($cab)->putJson("/api/v1/manage/matches/{$match->id}/result", ['status' => 'completed', 'winner_id' => $other->id])->assertStatus(422);
        $this->asApp()->putJson("/api/v1/manage/matches/{$match->id}/result", ['status' => 'completed', 'winner_id' => $this->home->id, 'result_description' => 'Walkover'])
            ->assertOk()->assertJsonPath('data.winner_id', $this->home->id);
    }

    #[Test]
    public function editions_with_fixtures_cannot_be_deleted(): void
    {
        CricketMatch::create($this->fixture());

        $this->asApp($this->userWithRole('super_admin'))->deleteJson("/api/v1/manage/editions/{$this->edition->id}")
            ->assertStatus(409)->assertJsonPath('code', 'in_use');
    }
}
