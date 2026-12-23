<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * VCC decision for the 37th Edition: clubs 305 (Ghazi), 426 (Al Sadiq) and
 * 183 (Sholah) are frozen (banned) for this edition. Their captains become
 * view-only through the edition-status check. Only touches rows still
 * "participating", so a later reinstatement is never undone by re-running.
 */
return new class extends Migration
{
    private const CODES = ['305', '426', '183'];

    public function up(): void
    {
        $edition = DB::table('editions')->where('edition_number', 37)->first();
        if (! $edition) {
            return;
        }

        $teamIds = DB::table('teams')->whereIn('short_code', self::CODES)->pluck('id');

        DB::table('edition_teams')
            ->where('edition_id', $edition->id)
            ->whereIn('team_id', $teamIds)
            ->where('status', 'participating')
            ->update([
                'status'        => 'banned',
                'status_reason' => 'Frozen by VCC for the 37th Edition',
                'status_set_at' => now(),
                'updated_at'    => now(),
            ]);
    }

    public function down(): void
    {
        $edition = DB::table('editions')->where('edition_number', 37)->first();
        if (! $edition) {
            return;
        }

        DB::table('edition_teams')
            ->where('edition_id', $edition->id)
            ->whereIn('team_id', DB::table('teams')->whereIn('short_code', self::CODES)->pluck('id'))
            ->where('status_reason', 'Frozen by VCC for the 37th Edition')
            ->update(['status' => 'participating', 'status_reason' => null, 'status_set_at' => null]);
    }
};
