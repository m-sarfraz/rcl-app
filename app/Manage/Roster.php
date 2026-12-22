<?php

namespace App\Manage;

use App\Models\Edition;
use Illuminate\Support\Facades\DB;

/** Club squads per edition (player_team_editions). */
final class Roster
{
    public static function currentEditionId(): ?int
    {
        return Edition::where('is_current', true)->value('id')
            ?? Edition::orderByDesc('edition_number')->value('id');
    }

    /** @return int[] clubs the player is in for the edition (current by default) */
    public static function teamsOf(int $playerId, ?int $editionId = null): array
    {
        $editionId ??= self::currentEditionId();

        return DB::table('player_team_editions')
            ->where('player_id', $playerId)
            ->when($editionId, fn ($q) => $q->where('edition_id', $editionId))
            ->pluck('team_id')->map(fn ($id) => (int) $id)->unique()->values()->all();
    }

    public static function add(int $playerId, int $teamId, int $editionId): void
    {
        DB::table('player_team_editions')->updateOrInsert(
            ['player_id' => $playerId, 'team_id' => $teamId, 'edition_id' => $editionId],
            ['updated_at' => now(), 'created_at' => now()]
        );
    }
}
