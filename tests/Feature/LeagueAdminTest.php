<?php

namespace Tests\Feature;

use App\Models\CricketMatch;
use App\Models\Edition;
use App\Models\FinanceTransaction;
use App\Models\Meeting;
use App\Models\Team;
use App\Support\RichText;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/** v1.2.0: freezing, club status, meetings, tournament summary, expenses, demo matches. */
class LeagueAdminTest extends TestCase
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

    #[Test]
    public function a_frozen_account_keeps_reading_but_every_write_is_refused_at_once(): void
    {
        $cab = $this->userWithRole('senior_cabinet');
        $super = $this->userWithRole('super_admin');

        $this->asApp($super)->postJson("/api/v1/manage/users/{$cab->id}/access", ['action' => 'freeze'])->assertStatus(422); // reason required
        $this->asApp($super)->postJson("/api/v1/manage/users/{$cab->id}/access", ['action' => 'freeze', 'reason' => 'Under review'])->assertOk();

        $this->asApp($cab)->getJson('/api/v1/home')->assertOk();
        $this->asApp($cab)->getJson('/api/v1/auth/me')->assertOk()->assertJsonPath('data.read_only', 'account_frozen')->assertJsonPath('data.permissions', []);
        $this->asApp($cab)->postJson('/api/v1/manage/teams', ['name' => 'New CC', 'village_name' => 'X', 'short_code' => 'NEW'])
            ->assertForbidden()->assertJsonPath('code', 'account_frozen');

        $this->asApp($super)->postJson("/api/v1/manage/users/{$cab->id}/access", ['action' => 'unfreeze'])->assertOk();
        $this->asApp($cab)->postJson('/api/v1/manage/teams', ['name' => 'New CC', 'village_name' => 'X', 'short_code' => 'NEW'])->assertCreated();
    }

    #[Test]
    public function terminating_an_account_revokes_its_tokens(): void
    {
        $cab = $this->userWithRole('senior_cabinet');
        $cab->createToken('phone');

        $this->asApp($this->userWithRole('super_admin'))->postJson("/api/v1/manage/users/{$cab->id}/access", ['action' => 'terminate', 'reason' => 'Left the cabinet'])->assertOk();

        $this->assertFalse($cab->fresh()->is_active);
        $this->assertSame(0, $cab->tokens()->count());
    }

    #[Test]
    public function only_the_super_admin_manages_accounts_and_cannot_freeze_another_super_admin(): void
    {
        $cab = $this->userWithRole('senior_cabinet');
        $other = $this->userWithRole('super_admin');

        $this->asApp($cab)->getJson('/api/v1/manage/users')->assertForbidden();
        $this->asApp($cab)->postJson("/api/v1/manage/users/{$other->id}/access", ['action' => 'freeze', 'reason' => 'x'])->assertForbidden();
        $this->asApp($this->userWithRole('super_admin'))->postJson("/api/v1/manage/users/{$other->id}/access", ['action' => 'freeze', 'reason' => 'x'])
            ->assertStatus(422)->assertJsonPath('code', 'protected_account');
    }

    #[Test]
    public function a_captain_becomes_view_only_the_moment_their_club_is_banned_for_the_edition(): void
    {
        $captain = $this->userWithRole('captain', ['team_id' => $this->home->id]);
        $cab = $this->userWithRole('senior_cabinet');

        $this->asApp($captain)->patchJson("/api/v1/manage/teams/{$this->home->id}", ['description' => 'Before'])->assertOk();

        $this->asApp($cab)->putJson("/api/v1/manage/teams/{$this->home->id}/status", ['edition_id' => $this->edition->id, 'status' => 'banned'])
            ->assertStatus(422); // reason required
        $this->asApp($cab)->putJson("/api/v1/manage/teams/{$this->home->id}/status", ['edition_id' => $this->edition->id, 'status' => 'banned', 'reason' => 'Misconduct'])
            ->assertOk();

        $this->asApp($captain)->patchJson("/api/v1/manage/teams/{$this->home->id}", ['description' => 'After'])
            ->assertForbidden()->assertJsonPath('code', 'team_frozen');
        $this->asApp($captain)->getJson('/api/v1/auth/me')->assertJsonPath('data.read_only', 'team_frozen');

        // Public list tags the club.
        $teams = collect($this->asApp()->getJson('/api/v1/teams')->json('data'));
        $this->assertSame('banned', $teams->firstWhere('id', $this->home->id)['edition_status']);
        $this->assertSame('Misconduct', $teams->firstWhere('id', $this->home->id)['edition_status_reason']);

        // Reinstated: access is back on the next request.
        $this->asApp($cab)->putJson("/api/v1/manage/teams/{$this->home->id}/status", ['edition_id' => $this->edition->id, 'status' => 'participating'])->assertOk();
        $this->asApp($captain)->patchJson("/api/v1/manage/teams/{$this->home->id}", ['description' => 'Again'])->assertOk();

        // Club closed for good.
        $this->asApp($cab)->putJson("/api/v1/manage/teams/{$this->home->id}/status", ['edition_id' => $this->edition->id, 'status' => 'terminated', 'reason' => 'Dissolved'])->assertOk();
        $this->asApp($captain)->patchJson("/api/v1/manage/teams/{$this->home->id}", ['description' => 'Closed'])->assertForbidden();
    }

    #[Test]
    public function knockout_placeholders_never_show_up_as_clubs(): void
    {
        $slot = Team::create(['name' => 'Winner QF 1', 'village_name' => '-', 'short_code' => 'W_QF1', 'is_active' => true]);
        $slot->forceFill(['is_placeholder' => true])->save();

        $ids = collect($this->asApp()->getJson('/api/v1/teams')->json('data'))->pluck('id');
        $this->assertNotContains($slot->id, $ids);
        $this->assertContains($this->home->id, $ids);

        $opts = collect($this->asApp($this->userWithRole('senior_cabinet'))->getJson('/api/v1/manage/options')->json('data.teams'))->pluck('id');
        $this->assertNotContains($slot->id, $opts);
    }

    #[Test]
    public function meeting_agendas_are_sanitised_and_keep_urdu(): void
    {
        $cab = $this->userWithRole('senior_cabinet');

        $id = $this->asApp($cab)->postJson('/api/v1/manage/meetings', [
            'title' => 'Pre-season meeting', 'meeting_at' => now()->addDays(2)->toDateTimeString(), 'host' => 'Chak 183',
            'status' => 'scheduled',
            'agenda_html' => '<h2 dir="rtl" onclick="x()">ایجنڈا</h2><p style="color:red">Item <b>one</b><script>alert(1)</script></p>'
                .'<a href="javascript:alert(1)">bad</a><a href="https://rcl.example">good</a><img src=x onerror=alert(1)>',
        ])->assertCreated()->json('data.id');

        $html = Meeting::find($id)->agenda_html;
        $this->assertStringContainsString('<h2 dir="rtl">ایجنڈا</h2>', $html);
        $this->assertStringContainsString('<b>one</b>', $html);
        foreach (['script', 'onclick', 'style=', 'javascript:', '<img', 'onerror'] as $bad) {
            $this->assertStringNotContainsString($bad, $html);
        }
        $this->assertStringContainsString('href="https://rcl.example"', $html);

        $this->asApp()->getJson('/api/v1/meetings')->assertOk()->assertJsonPath('data.0.title', 'Pre-season meeting')->assertJsonPath('data.0.is_upcoming', true);
        $this->asApp()->getJson("/api/v1/meetings/{$id}")->assertOk()->assertJsonPath('data.host', 'Chak 183');

        // Fans can't write meetings.
        $this->asApp($this->userWithRole('fan'))->postJson('/api/v1/manage/meetings', ['title' => 'x'])->assertForbidden();
        $this->assertSame('ایجنڈا Item one badgood', RichText::text($html));
    }

    #[Test]
    public function the_tournament_summary_saves_each_step_resumes_and_locks_on_submit(): void
    {
        $super = $this->userWithRole('super_admin');
        $url = "/api/v1/manage/summary/{$this->edition->id}";

        $this->asApp($this->userWithRole('senior_cabinet'))->getJson($url)->assertForbidden();

        $this->asApp($super)->getJson($url)->assertOk()->assertJsonPath('data.next_step', 'banned_bowlers')->assertJsonPath('data.status', 'draft');

        $this->asApp($super)->putJson("$url/steps/banned_bowlers", ['data' => ['bowlers' => [['name' => 'A']]]])->assertOk();
        $this->asApp($super)->putJson("$url/steps/warnings", ['data' => ['bowlers' => []]])
            ->assertOk()->assertJsonPath('data.next_step', 'demerits');

        // Editing an earlier step keeps the place.
        $this->asApp($super)->putJson("$url/steps/banned_bowlers", ['data' => ['bowlers' => [['name' => 'B']]]])
            ->assertOk()->assertJsonPath('data.next_step', 'demerits')->assertJsonPath('data.saved.banned_bowlers.bowlers.0.name', 'B');

        $this->asApp($super)->postJson("$url/submit")->assertStatus(422)->assertJsonPath('code', 'summary_incomplete');
        $this->asApp($super)->putJson("$url/steps/nope", ['data' => []])->assertNotFound();

        foreach (['demerits', 'fines', 'finance', 'awards', 'teams_next'] as $step) {
            $this->asApp($super)->putJson("$url/steps/$step", ['data' => ['ok' => true]])->assertOk();
        }
        $this->asApp($super)->putJson("$url/steps/notes", ['data' => ['public_notes' => 'Great season']])->assertOk()->assertJsonPath('data.next_step', null);

        $this->asApp($super)->postJson("$url/submit")->assertOk()->assertJsonPath('data.status', 'submitted');
        $this->assertSame('completed', $this->edition->fresh()->status);
        $this->asApp($super)->putJson("$url/steps/notes", ['data' => []])->assertStatus(409)->assertJsonPath('code', 'summary_locked');
        $this->asApp()->getJson("/api/v1/editions/{$this->edition->id}/summary")->assertOk()->assertJsonPath('data.notes', 'Great season');

        $this->asApp($super)->postJson("$url/reopen")->assertOk()->assertJsonPath('data.status', 'draft');
        $this->asApp()->getJson("/api/v1/editions/{$this->edition->id}/summary")->assertNotFound();
    }

    #[Test]
    public function expense_recorders_add_and_fix_their_own_entries_but_cannot_delete(): void
    {
        $treasurerOnlyExpense = $this->userWithRole('umpire');
        $role = $treasurerOnlyExpense->role;
        $role->permissions()->sync(\App\Models\Permission::whereIn('name', ['finance.expense'])->pluck('id'));

        $entry = fn ($over = []) => $over + ['edition_id' => $this->edition->id, 'type' => 'expense', 'category' => 'balls',
            'amount' => 2500, 'description' => '2 dozen balls', 'transaction_date' => now()->toDateString()];

        $id = $this->asApp($treasurerOnlyExpense)->postJson('/api/v1/manage/finance', $entry())->assertCreated()->json('data.id');
        $this->asApp($treasurerOnlyExpense)->patchJson("/api/v1/manage/finance/{$id}", ['amount' => 2600])->assertOk();
        $this->asApp($treasurerOnlyExpense)->deleteJson("/api/v1/manage/finance/{$id}")->assertForbidden();

        $other = FinanceTransaction::create($entry(['description' => 'Someone else', 'recorded_by' => $this->userWithRole('treasurer')->id]));
        $this->asApp($treasurerOnlyExpense)->patchJson("/api/v1/manage/finance/{$other->id}", ['amount' => 1])->assertForbidden();

        FinanceTransaction::create($entry(['type' => 'income', 'category' => 'entry_fee', 'amount' => 10000, 'description' => 'Fees', 'recorded_by' => $other->recorded_by]));
        $this->asApp($treasurerOnlyExpense)->getJson('/api/v1/manage/finance-ledger?edition_id='.$this->edition->id)
            ->assertOk()->assertJsonPath('data.income', 10000)->assertJsonPath('data.expense', 5100)->assertJsonPath('data.balance', 4900);
    }

    #[Test]
    public function practice_matches_are_hidden_from_the_public_but_visible_to_scorers(): void
    {
        $demo = CricketMatch::create([
            'edition_id' => $this->edition->id, 'home_team_id' => $this->home->id, 'away_team_id' => $this->away->id,
            'match_number' => 'DEMO-1', 'match_type' => 'group', 'venue' => 'Practice', 'scheduled_at' => now(),
            'status' => 'upcoming', 'overs_per_side' => 3, 'is_demo' => true,
        ]);

        $this->asApp()->getJson("/api/v1/matches/{$demo->id}")->assertNotFound();
        $this->assertNotContains($demo->id, collect($this->asApp()->getJson('/api/v1/home')->json('data.upcoming_matches'))->pluck('id'));

        $scorer = $this->userWithRole('scorer');
        $this->asApp($scorer)->getJson("/api/v1/matches/{$demo->id}")->assertOk();
        $this->assertContains($demo->id, collect($this->asApp($scorer)->getJson('/api/v1/scoring/matches')->json('data'))->pluck('id'));
    }

    #[Test]
    public function new_permissions_are_granted_once_without_undoing_the_super_admins_choices(): void
    {
        $cabinet = \App\Models\Role::firstWhere('name', 'senior_cabinet');
        $this->assertTrue($cabinet->permissions()->where('name', 'meetings.manage')->exists());

        // The super admin removes it; a later deploy must not put it back.
        $cabinet->permissions()->detach(\App\Models\Permission::where('name', 'meetings.manage')->value('id'));
        $this->seed(\Database\Seeders\AccessControlSeeder::class);
        $this->assertFalse($cabinet->permissions()->where('name', 'meetings.manage')->exists());
        $this->assertSame(1, DB::table('site_settings')->where('key', 'access_control_grants')->count());
    }
}
