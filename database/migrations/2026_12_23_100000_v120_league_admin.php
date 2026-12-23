<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * v1.2.0 — league administration.
 *
 *  - teams.is_placeholder: knockout slots (W_QF1, W_SF2 …) are not clubs.
 *  - edition_teams.status: participating | banned | withdrawn, per edition.
 *  - users.frozen_*: a frozen account stays signed in but every write is refused.
 *  - meetings: VCC meetings with a rich-text agenda.
 *  - tournament_summaries: the step-by-step end-of-edition form (draft + final).
 *  - match_corrections: who corrected a completed match, when and why.
 *  - cricket_matches.is_demo: practice matches, never counted anywhere.
 *  - finance: receipt photo + more expense categories.
 */
return new class extends Migration
{
    private const CATEGORIES = [
        'entry_fee', 'sponsorship', 'umpire_fee', 'scorer_fee', 'groundsman_fee', 'equipment',
        'prize_money', 'fine_collection', 'ground', 'balls', 'refreshments', 'transport',
        'printing', 'donation', 'other',
    ];

    public function up(): void
    {
        Schema::table('teams', function (Blueprint $table) {
            $table->boolean('is_placeholder')->default(false)->after('is_active');
        });

        // Knockout slots created by the schedule seeder: "W_QF1", "L_SF2", "TBD"…
        DB::table('teams')
            ->where(function ($q) {
                $q->where('short_code', 'like', 'W\_%')
                    ->orWhere('short_code', 'like', 'L\_%')
                    ->orWhere('name', 'like', 'Winner %')
                    ->orWhere('name', 'like', 'Loser %')
                    ->orWhere('name', 'like', 'Runner-up %')
                    ->orWhere('name', 'like', 'Runner up %')
                    ->orWhereIn('short_code', ['TBD', 'TBA']);
            })
            ->update(['is_placeholder' => true, 'is_active' => false]);

        Schema::table('edition_teams', function (Blueprint $table) {
            $table->string('status', 20)->default('participating')->after('group_number');
            $table->string('status_reason', 255)->nullable()->after('status');
            $table->foreignId('status_set_by')->nullable()->after('status_reason')->constrained('users')->nullOnDelete();
            $table->timestamp('status_set_at')->nullable()->after('status_set_by');
        });

        Schema::table('users', function (Blueprint $table) {
            $table->timestamp('frozen_at')->nullable()->after('is_active');
            $table->string('frozen_reason', 255)->nullable()->after('frozen_at');
            $table->foreignId('frozen_by')->nullable()->after('frozen_reason')->constrained('users')->nullOnDelete();
        });

        Schema::create('meetings', function (Blueprint $table) {
            $table->id();
            $table->string('title', 191);
            $table->dateTime('meeting_at');
            $table->string('host', 191)->nullable();
            $table->string('venue', 191)->nullable();
            $table->string('chaired_by', 191)->nullable();
            $table->text('attendees')->nullable();
            $table->foreignId('edition_id')->nullable()->constrained()->nullOnDelete();
            $table->string('status', 20)->default('scheduled');   // scheduled | held | cancelled
            $table->longText('agenda_html')->nullable();
            $table->boolean('is_published')->default(true);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['is_published', 'meeting_at']);
        });

        Schema::create('tournament_summaries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('edition_id')->unique()->constrained()->cascadeOnDelete();
            $table->json('steps')->nullable();            // step key → saved payload
            $table->json('completed_steps')->nullable();  // [step key, …]
            $table->string('status', 20)->default('draft'); // draft | submitted
            $table->timestamp('submitted_at')->nullable();
            $table->foreignId('submitted_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('match_corrections', function (Blueprint $table) {
            $table->id();
            $table->foreignId('match_id')->constrained('cricket_matches')->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('reason', 500);
            $table->json('before')->nullable();
            $table->json('after')->nullable();
            $table->timestamp('reopened_at');
            $table->timestamp('refinalized_at')->nullable();
            $table->timestamps();
            $table->index('match_id');
        });

        Schema::table('cricket_matches', function (Blueprint $table) {
            $table->boolean('is_demo')->default(false)->after('status');
            $table->index('is_demo');
        });

        Schema::table('finance_transactions', function (Blueprint $table) {
            $table->string('receipt_path', 255)->nullable()->after('notes');
        });

        if (DB::getDriverName() === 'mysql' || DB::getDriverName() === 'mariadb') {
            $list = "'".implode("','", self::CATEGORIES)."'";
            DB::statement("ALTER TABLE finance_transactions MODIFY category ENUM($list) NOT NULL");
        }

        // The single "meeting notice" setting becomes the first meeting record.
        $notice = DB::table('site_settings')->where('key', 'meeting_content')->value('value');
        if (is_string($notice) && trim(strip_tags($notice)) !== '') {
            DB::table('meetings')->insert([
                'title'       => 'VCC Meeting',
                'meeting_at'  => now(),
                'status'      => 'held',
                'agenda_html' => '<p>'.nl2br(e(strip_tags($notice))).'</p>',
                'created_at'  => now(),
                'updated_at'  => now(),
            ]);
        }
    }

    public function down(): void
    {
        Schema::table('finance_transactions', fn (Blueprint $t) => $t->dropColumn('receipt_path'));
        Schema::table('cricket_matches', function (Blueprint $t) {
            $t->dropIndex(['is_demo']);
            $t->dropColumn('is_demo');
        });
        Schema::dropIfExists('match_corrections');
        Schema::dropIfExists('tournament_summaries');
        Schema::dropIfExists('meetings');
        Schema::table('users', function (Blueprint $t) {
            $t->dropConstrainedForeignId('frozen_by');
            $t->dropColumn(['frozen_at', 'frozen_reason']);
        });
        Schema::table('edition_teams', function (Blueprint $t) {
            $t->dropConstrainedForeignId('status_set_by');
            $t->dropColumn(['status', 'status_reason', 'status_set_at']);
        });
        Schema::table('teams', fn (Blueprint $t) => $t->dropColumn('is_placeholder'));
    }
};
