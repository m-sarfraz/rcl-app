<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class CricketMatch extends Model
{
    use Concerns\LogsActivity;

    use SoftDeletes;

    protected $table = 'cricket_matches';

    protected $fillable = [
        'edition_id', 'home_team_id', 'away_team_id', 'match_number', 'match_type',
        'venue', 'scheduled_at', 'status', 'overs_per_side', 'players_per_side', 'toss_winner_id',
        'toss_decision', 'winner_id', 'result_type', 'result_margin',
        'result_description', 'umpire1_id', 'umpire2_id', 'scorer_id',
        'man_of_match_player_id', 'is_super_over', 'notes',
        'finalized_at', 'finalized_by', 'is_demo',
    ];

    /**
     * Practice matches (is_demo) are invisible except to staff who can score
     * or run graphics. Console commands see everything.
     */
    protected static function booted(): void
    {
        static::addGlobalScope('hide_demo', function (\Illuminate\Database\Eloquent\Builder $query) {
            if (app()->runningInConsole() && ! app()->runningUnitTests()) {
                return;
            }

            // OBS overlays (embed/*) take a match id; a practice match must be testable there.
            if (request()->is('embed/*')) {
                return;
            }

            $user = auth('sanctum')->user() ?? auth()->user();
            if ($user && method_exists($user, 'hasAnyPermission')
                && $user->hasAnyPermission(['scoring.score', 'scoring.edit', 'broadcast.control'])) {
                return;
            }

            $query->where($query->getModel()->getTable().'.is_demo', false);
        });
    }

    protected $casts = [
        'scheduled_at'  => 'datetime',
        'finalized_at'  => 'datetime',
        'is_super_over' => 'boolean',
        'is_demo'       => 'boolean',
        'players_per_side' => 'integer',
        'scoring_heartbeat_at' => 'datetime',
    ];

    public function edition(): BelongsTo
    {
        return $this->belongsTo(Edition::class);
    }

    public function homeTeam(): BelongsTo
    {
        return $this->belongsTo(Team::class, 'home_team_id');
    }

    public function awayTeam(): BelongsTo
    {
        return $this->belongsTo(Team::class, 'away_team_id');
    }

    public function winner(): BelongsTo
    {
        return $this->belongsTo(Team::class, 'winner_id');
    }

    public function tossWinner(): BelongsTo
    {
        return $this->belongsTo(Team::class, 'toss_winner_id');
    }

    public function umpire1(): BelongsTo
    {
        return $this->belongsTo(User::class, 'umpire1_id');
    }

    public function umpire2(): BelongsTo
    {
        return $this->belongsTo(User::class, 'umpire2_id');
    }

    public function scorer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'scorer_id');
    }

    public function innings(): HasMany
    {
        return $this->hasMany(Innings::class, 'match_id');
    }

    public function ballByBallLogs(): HasMany
    {
        return $this->hasMany(BallByBallLog::class, 'match_id');
    }

    public function battingScorecards(): HasMany
    {
        return $this->hasMany(BattingScorecard::class, 'match_id');
    }

    public function bowlingScorecards(): HasMany
    {
        return $this->hasMany(BowlingScorecard::class, 'match_id');
    }

    public function squads(): HasMany
    {
        return $this->hasMany(MatchSquad::class, 'match_id');
    }

    public function fieldingScorecards(): HasMany
    {
        return $this->hasMany(FieldingScorecard::class, 'match_id');
    }

    public function manOfMatch(): BelongsTo
    {
        return $this->belongsTo(Player::class, 'man_of_match_player_id');
    }

    public function scopeLive($query)
    {
        return $query->where('status', 'live');
    }

    public function scopeUpcoming($query)
    {
        return $query->where('status', 'upcoming');
    }

    public function scopeCompleted($query)
    {
        return $query->where('status', 'completed');
    }
}
