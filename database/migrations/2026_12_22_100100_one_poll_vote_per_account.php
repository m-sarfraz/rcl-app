<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Voting now needs an account: the database itself enforces one vote each. */
return new class extends Migration
{
    public function up(): void
    {
        // Keep the earliest vote if an account somehow voted twice before.
        $dupes = DB::table('poll_votes')->select('poll_id', 'user_id', DB::raw('MIN(id) keep_id'))
            ->whereNotNull('user_id')->groupBy('poll_id', 'user_id')->havingRaw('COUNT(*) > 1')->get();

        foreach ($dupes as $d) {
            DB::table('poll_votes')->where('poll_id', $d->poll_id)->where('user_id', $d->user_id)
                ->where('id', '!=', $d->keep_id)->delete();
        }

        Schema::table('poll_votes', function (Blueprint $table) {
            $table->unique(['poll_id', 'user_id']);
        });
    }

    public function down(): void
    {
        Schema::table('poll_votes', function (Blueprint $table) {
            $table->dropUnique(['poll_id', 'user_id']);
        });
    }
};
