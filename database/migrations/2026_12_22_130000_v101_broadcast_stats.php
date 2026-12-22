<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Stats the broadcast graphics and profile cards show (spec §4): dot balls,
 * 3-wicket hauls, best batting with its not-out star; and the director's
 * on-air state per match.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('batting_scorecards', fn (Blueprint $t) => $t->unsignedSmallInteger('dots')->default(0)->after('sixes'));
        Schema::table('bowling_scorecards', fn (Blueprint $t) => $t->unsignedSmallInteger('dots')->default(0)->after('maidens'));

        Schema::table('player_edition_stats', function (Blueprint $t) {
            $t->boolean('highest_score_not_out')->default(false)->after('highest_score');
            $t->unsignedSmallInteger('highest_score_balls')->default(0)->after('highest_score_not_out');
            $t->unsignedInteger('batting_dots')->default(0)->after('total_sixes');
            $t->unsignedInteger('dot_balls')->default(0)->after('total_maidens');
            $t->unsignedSmallInteger('three_wicket_hauls')->default(0)->after('five_wicket_hauls');
        });

        Schema::create('broadcast_states', function (Blueprint $t) {
            $t->foreignId('match_id')->primary()->constrained('cricket_matches')->cascadeOnDelete();
            $t->string('graphic', 8)->nullable();      // g1..g9, null = clear
            $t->json('params')->nullable();            // e.g. {"player_id": 12}
            $t->boolean('auto')->default(false);
            $t->unsignedInteger('revision')->default(0);
            $t->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $t->dateTime('updated_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('broadcast_states');
        Schema::table('player_edition_stats', fn (Blueprint $t) => $t->dropColumn(['highest_score_not_out', 'highest_score_balls', 'batting_dots', 'dot_balls', 'three_wicket_hauls']));
        Schema::table('bowling_scorecards', fn (Blueprint $t) => $t->dropColumn('dots'));
        Schema::table('batting_scorecards', fn (Blueprint $t) => $t->dropColumn('dots'));
    }
};
