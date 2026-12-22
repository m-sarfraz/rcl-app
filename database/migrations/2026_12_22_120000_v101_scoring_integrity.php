<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Scoring integrity (v1.1):
 *  - balls get the phone's `sequence` (true bowling order: ids follow
 *    *arrival* order, which a slow network scrambles), who scored them and
 *    how (live console or scorebook);
 *  - matches get players-per-side (wickets available = players − 1) and a
 *    single active-scorer lock.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ball_by_ball_logs', function (Blueprint $t) {
            $t->unsignedInteger('sequence')->nullable()->after('ball_number');
            $t->foreignId('scored_by')->nullable()->after('commentary')->constrained('users')->nullOnDelete();
            $t->string('source', 12)->nullable()->after('scored_by');
            $t->index(['innings_id', 'sequence']);
        });

        // Existing balls: keep the order they have always been read in (by id).
        DB::statement('
            UPDATE ball_by_ball_logs b
            JOIN (SELECT id, ROW_NUMBER() OVER (PARTITION BY innings_id ORDER BY id) AS seq FROM ball_by_ball_logs) r ON r.id = b.id
            SET b.sequence = r.seq
        ');

        Schema::table('cricket_matches', function (Blueprint $t) {
            $t->unsignedTinyInteger('players_per_side')->default(11)->after('overs_per_side');
            $t->foreignId('scoring_user_id')->nullable()->after('scorer_id')->constrained('users')->nullOnDelete();
            $t->dateTime('scoring_heartbeat_at')->nullable()->after('scoring_user_id');
        });
    }

    public function down(): void
    {
        Schema::table('cricket_matches', function (Blueprint $t) {
            $t->dropConstrainedForeignId('scoring_user_id');
            $t->dropColumn(['players_per_side', 'scoring_heartbeat_at']);
        });

        Schema::table('ball_by_ball_logs', function (Blueprint $t) {
            $t->dropIndex(['innings_id', 'sequence']);
            $t->dropConstrainedForeignId('scored_by');
            $t->dropColumn(['sequence', 'source']);
        });
    }
};
