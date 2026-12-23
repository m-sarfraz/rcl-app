<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class Team extends Model
{
    use Concerns\LogsActivity;

    use SoftDeletes;

    protected $fillable = [
        'name', 'village_name', 'short_code', 'logo', 'cover_photo',
        'primary_color', 'secondary_color', 'description', 'is_active', 'is_placeholder',
    ];

    protected $casts = ['is_active' => 'boolean', 'is_placeholder' => 'boolean'];

    /** Real, active clubs: never knockout slots (W_QF1…) or demo clubs. */
    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', '=', 1)->where('is_placeholder', false);
    }

    /**
     * Status of each club in an edition: team_id → {status, reason}.
     * Clubs not entered in the edition are absent.
     */
    public static function editionStatuses(?int $editionId): array
    {
        if (! $editionId) {
            return [];
        }

        return \Illuminate\Support\Facades\DB::table('edition_teams')->where('edition_id', $editionId)
            ->get(['team_id', 'status', 'status_reason'])
            ->mapWithKeys(fn ($r) => [$r->team_id => ['status' => $r->status ?? 'participating', 'reason' => $r->status_reason]])
            ->all();
    }

    /** Real clubs, active or not (placeholders excluded). */
    public function scopeReal(Builder $query): Builder
    {
        return $query->where('is_placeholder', false);
    }

    public function editions(): BelongsToMany
    {
        return $this->belongsToMany(Edition::class, 'edition_teams')
            ->withPivot('group_number')
            ->withTimestamps();
    }

    public function players(): BelongsToMany
    {
        return $this->belongsToMany(Player::class, 'player_team_editions')
            ->withPivot('edition_id', 'is_captain', 'is_vice_captain', 'transfer_from_team', 'transfer_reason')
            ->withTimestamps();
    }

    public function homeMatches(): HasMany
    {
        return $this->hasMany(CricketMatch::class, 'home_team_id');
    }

    public function awayMatches(): HasMany
    {
        return $this->hasMany(CricketMatch::class, 'away_team_id');
    }

    public function demeritPoints(): HasMany
    {
        return $this->hasMany(DemeritPoint::class);
    }

    public function activeDemeritPoints(): HasMany
    {
        return $this->demeritPoints()->where('is_active', true);
    }
}
