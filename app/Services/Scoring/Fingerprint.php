<?php

namespace App\Services\Scoring;

use Illuminate\Support\Collection;

/**
 * A short checksum of an innings' balls, computed identically by the phone
 * (lib/scoring/fingerprint.ts) and the server. When the two differ the phone
 * resends its whole journal, so a ball can never silently go missing.
 *
 * Canonical line per ball, in bowling order (sequence, then uuid):
 *   uuid|runs|extras|flags|batter|non-striker|bowler|out|wicket-type
 * flags = six 0/1 digits: wide, no-ball, bye, leg-bye, penalty, wicket.
 * Hash = FNV-1a 32-bit over the lines joined with "\n", as 8 hex digits.
 */
final class Fingerprint
{
    /** @param Collection<int, \App\Models\BallByBallLog>|array $balls */
    public static function of(Collection|array $balls): array
    {
        $rows = collect($balls)->map(fn ($b) => is_array($b) ? $b : $b->getAttributes())
            ->sortBy([fn ($a, $b) => ((int) ($a['sequence'] ?? 0)) <=> ((int) ($b['sequence'] ?? 0)), fn ($a, $b) => strcmp((string) $a['client_uuid'], (string) $b['client_uuid'])])
            ->values();

        $lines = $rows->map(fn ($b) => self::line($b))->implode("\n");

        return [
            'count' => $rows->count(),
            'hash'  => self::fnv1a($lines),
        ];
    }

    public static function line(array $b): string
    {
        $flag = fn ($k) => ! empty($b[$k]) ? '1' : '0';

        return implode('|', [
            (string) ($b['client_uuid'] ?? ''),
            (int) ($b['runs_scored'] ?? 0),
            (int) ($b['extra_runs'] ?? 0),
            $flag('is_wide').$flag('is_no_ball').$flag('is_bye').$flag('is_leg_bye').$flag('is_penalty').$flag('is_wicket'),
            (int) ($b['batsman_id'] ?? 0),
            (int) ($b['non_striker_id'] ?? 0),
            (int) ($b['bowler_id'] ?? 0),
            ! empty($b['is_wicket']) ? (int) ($b['out_player_id'] ?? 0) : 0,
            ! empty($b['is_wicket']) ? (string) ($b['wicket_type'] ?? '') : '',
        ]);
    }

    public static function fnv1a(string $data): string
    {
        $hash = 0x811C9DC5;
        $len = strlen($data);

        for ($i = 0; $i < $len; $i++) {
            $hash ^= ord($data[$i]);
            $hash = ($hash * 0x01000193) & 0xFFFFFFFF;
        }

        return str_pad(dechex($hash), 8, '0', STR_PAD_LEFT);
    }
}
