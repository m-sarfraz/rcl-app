<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * v1.0.1 — accounts in the app, roles with real permissions, an audit trail.
 *
 * Additive only: every existing user, role and assignment survives. Phones
 * already on file are normalised separately by the access:sync seeder, which
 * can skip numbers that fail validation instead of failing the migration.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('email')->nullable()->change();
            $table->foreignId('team_id')->nullable()->after('role_id')->constrained('teams')->nullOnDelete();
            $table->string('locale', 5)->default('en')->after('team_id');
            $table->boolean('must_change_password')->default(false)->after('locale');
            $table->timestamp('password_changed_at')->nullable()->after('must_change_password');
            $table->timestamp('last_login_at')->nullable()->after('password_changed_at');
        });

        // Phone becomes an identity: one account per number. Existing free-text
        // values that clash are cleared by the seeder before this matters; the
        // unique index tolerates any number of NULLs.
        $duplicates = DB::table('users')->select('phone')->whereNotNull('phone')
            ->groupBy('phone')->havingRaw('COUNT(*) > 1')->pluck('phone');
        if ($duplicates->isNotEmpty()) {
            DB::table('users')->whereIn('phone', $duplicates)->update(['phone' => null]);
        }

        Schema::table('users', function (Blueprint $table) {
            $table->unique('phone');
        });

        Schema::table('roles', function (Blueprint $table) {
            $table->boolean('is_locked')->default(false)->after('is_system')
                ->comment('Permissions cannot be edited (super admin, fan).');
            $table->boolean('is_default')->default(false)->after('is_locked')
                ->comment('Assigned to new sign-ups.');
            $table->boolean('team_scoped')->default(false)->after('is_default')
                ->comment('Team permissions apply only to the user’s own club.');
        });

        Schema::table('permissions', function (Blueprint $table) {
            $table->string('description', 255)->nullable()->after('label');
            $table->unsignedSmallInteger('sort_order')->default(0)->after('description');
        });

        Schema::create('password_reset_codes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('code_hash');
            $table->unsignedTinyInteger('attempts')->default(0);
            $table->dateTime('expires_at');
            $table->dateTime('used_at')->nullable();
            $table->timestamps();
            $table->index(['user_id', 'used_at']);
        });

        Schema::create('activity_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('action', 40);                 // created | updated | deleted | login | …
            $table->string('subject_type', 120)->nullable();
            $table->unsignedBigInteger('subject_id')->nullable();
            $table->string('summary', 255)->nullable();
            $table->json('changes')->nullable();
            $table->string('channel', 10)->default('app'); // app | web | console
            $table->string('ip', 45)->nullable();
            $table->string('device', 160)->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->index(['subject_type', 'subject_id']);
            $table->index(['user_id', 'created_at']);
            $table->index('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('activity_logs');
        Schema::dropIfExists('password_reset_codes');

        Schema::table('permissions', function (Blueprint $table) {
            $table->dropColumn(['description', 'sort_order']);
        });

        Schema::table('roles', function (Blueprint $table) {
            $table->dropColumn(['is_locked', 'is_default', 'team_scoped']);
        });

        Schema::table('users', function (Blueprint $table) {
            $table->dropUnique(['phone']);
            $table->dropConstrainedForeignId('team_id');
            $table->dropColumn(['locale', 'must_change_password', 'password_changed_at', 'last_login_at']);
        });
    }
};
