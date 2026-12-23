<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One correction of a completed match: reopened with a reason, then re-finalized. */
class MatchCorrection extends Model
{
    protected $fillable = ['match_id', 'user_id', 'reason', 'before', 'after', 'reopened_at', 'refinalized_at'];

    protected $casts = [
        'before'         => 'array',
        'after'          => 'array',
        'reopened_at'    => 'datetime',
        'refinalized_at' => 'datetime',
    ];

    public function match(): BelongsTo
    {
        return $this->belongsTo(CricketMatch::class, 'match_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** What the scorecard said: result and each innings total. */
    public static function snapshot(CricketMatch $match): array
    {
        $match->loadMissing('innings');

        return [
            'status'  => $match->status,
            'result'  => $match->result_description ?? null,
            'winner'  => $match->winner_id,
            'innings' => $match->innings->map(fn ($i) => [
                'number'  => $i->innings_number,
                'team_id' => $i->batting_team_id,
                'runs'    => $i->total_runs,
                'wickets' => $i->total_wickets,
                'overs'   => $i->overs_faced,
            ])->values()->all(),
        ];
    }
}
