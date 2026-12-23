<?php

namespace App\Console\Commands;

use App\Models\CricketMatch;
use App\Models\Edition;
use App\Models\Player;
use App\Models\Team;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Practice matches for trying the scoring console, the live page, the
 * summary scorecard and the broadcast graphics end to end.
 *
 * Everything lives apart from the real league, so nothing here can touch
 * real stats:
 *  - a "Practice (demo)" edition (number 0), never current, hidden publicly;
 *  - two demo clubs (inactive placeholders: not in Teams, filters or pickers);
 *  - demo players (inactive: not in player lists or search);
 *  - the match is flagged is_demo: only staff with scoring rights see it.
 *
 *   php artisan match:demo                      new practice match, 5 overs
 *   php artisan match:demo --overs=3
 *   php artisan match:demo --assign=03001234567 check that this user can score it
 *   php artisan match:demo --delete             remove every practice match and demo record
 */
class DemoMatchCommand extends Command
{
    protected $signature = 'match:demo
                            {--overs=5 : Overs per side (1–20)}
                            {--assign= : Phone or email of the user who will score it}
                            {--delete : Remove all practice matches, demo clubs and demo players}';

    protected $description = 'Create (or delete) a practice match that never counts in league stats';

    private const TEAMS = [
        'DML' => ['Demo Lions',  '#F59E0B', '#7C2D12', ['Aamir', 'Bilal', 'Danish', 'Ehsan', 'Faraz', 'Ghulam', 'Haris', 'Imran', 'Junaid', 'Kashif', 'Luqman', 'Moin']],
        'DMT' => ['Demo Tigers', '#0EA5E9', '#0C4A6E', ['Nabeel', 'Owais', 'Pervaiz', 'Qasim', 'Rizwan', 'Saad', 'Tahir', 'Usman', 'Waqar', 'Yasir', 'Zafar', 'Adeel']],
    ];

    public function handle(): int
    {
        if ($this->option('delete')) {
            return $this->deleteAll();
        }

        $overs = max(1, min(20, (int) $this->option('overs')));

        $match = DB::transaction(function () use ($overs) {
            $edition = Edition::firstOrCreate(
                ['edition_number' => 0],
                ['name' => 'Practice (demo)', 'host_village' => 'Practice', 'status' => 'completed', 'is_current' => false,
                 'description' => 'Practice matches. Never counted in league stats.']
            );

            $teams = [];
            foreach (self::TEAMS as $code => [$name, $primary, $secondary, $players]) {
                $team = Team::withoutGlobalScopes()->firstOrNew(['short_code' => $code]);
                $team->fill([
                    'name' => $name, 'village_name' => 'Practice', 'primary_color' => $primary,
                    'secondary_color' => $secondary, 'is_active' => false, 'is_placeholder' => true,
                    'description' => 'Demo club for practice matches.',
                ])->save();
                DB::table('edition_teams')->updateOrInsert(
                    ['edition_id' => $edition->id, 'team_id' => $team->id],
                    ['status' => 'participating', 'updated_at' => now(), 'created_at' => now()]
                );

                foreach ($players as $i => $first) {
                    $player = Player::firstOrCreate(
                        ['name' => "{$first} ({$name})", 'father_name' => 'Demo'],
                        ['role' => $i < 5 ? 'batsman' : ($i < 8 ? 'all_rounder' : 'bowler'), 'batting_style' => 'right_hand',
                         'bowling_style' => 'right_arm_medium', 'bowling_action_status' => 'legal', 'is_active' => false]
                    );
                    // The roster table the app reads (PlayerEditionTeam) is player_team_editions.
                    DB::table('player_team_editions')->updateOrInsert(
                        ['player_id' => $player->id, 'edition_id' => $edition->id],
                        ['team_id' => $team->id,
                         'created_at' => now(), 'updated_at' => now()]
                    );
                }
                $teams[] = $team;
            }

            $n = CricketMatch::withoutGlobalScopes()->where('is_demo', true)->count() + 1;

            return CricketMatch::create([
                'edition_id'       => $edition->id,
                'home_team_id'     => $teams[0]->id,
                'away_team_id'     => $teams[1]->id,
                'match_number'     => 'DEMO-'.$n,
                'match_type'       => 'group',
                'venue'            => 'Practice ground',
                'scheduled_at'     => now(),
                'status'           => 'upcoming',
                'overs_per_side'   => $overs,
                'players_per_side' => 11,
                'is_demo'          => true,
                'notes'            => 'Practice match — not counted in stats.',
            ]);
        });

        $this->info("Practice match #{$match->id} ({$match->match_number}): Demo Lions v Demo Tigers, {$overs} overs.");
        $this->line('Open the app → Tools → Score → it is listed under Upcoming (tag DEMO).');
        $this->line('Graphics: Tools → Graphics on the same match. OBS URL: '.url("/embed/match/{$match->id}"));
        $this->line('Only staff with scoring rights see it; it never counts in stats. Remove with --delete.');

        if ($who = $this->option('assign')) {
            $this->reportScorer((string) $who);
        }

        return self::SUCCESS;
    }

    private function reportScorer(string $who): void
    {
        $user = User::where('email', $who)->orWhere('phone', \App\Support\Phone::normalize($who) ?? $who)->first();

        if (! $user) {
            $this->warn("No account found for {$who}.");
        } elseif ($user->hasAnyPermission(['scoring.score', 'scoring.edit'])) {
            $this->info("{$user->name} can score this match.");
        } else {
            $this->warn("{$user->name} has no scoring permission. Give their role \"Score matches\" in the web admin first.");
        }
    }

    private function deleteAll(): int
    {
        $ids = CricketMatch::withoutGlobalScopes()->where('is_demo', true)->pluck('id');

        DB::transaction(function () use ($ids) {
            // Ball logs, innings, scorecards and squads cascade with the match.
            CricketMatch::withoutGlobalScopes()->whereIn('id', $ids)->get()->each(fn ($m) => $m->forceDelete());

            $edition = Edition::where('edition_number', 0)->first();
            if ($edition) {
                DB::table('player_edition_stats')->where('edition_id', $edition->id)->delete();
                DB::table('player_team_editions')->where('edition_id', $edition->id)->delete();
                DB::table('player_edition_teams')->where('edition_id', $edition->id)->delete();
            }

            Player::withTrashed()->where('father_name', 'Demo')->where('is_active', false)
                ->where(fn ($q) => $q->where('name', 'like', '%(Demo Lions)')->orWhere('name', 'like', '%(Demo Tigers)'))
                ->get()->each(fn ($p) => $p->forceDelete());
            Team::withoutGlobalScopes()->whereIn('short_code', array_keys(self::TEAMS))->get()->each(fn ($t) => $t->forceDelete());
            $edition?->forceDelete();
        });

        $this->info("Removed {$ids->count()} practice match(es) and all demo clubs and players.");

        return self::SUCCESS;
    }
}
