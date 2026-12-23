<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** The end-of-edition summary form: saved step by step, then submitted. */
class TournamentSummary extends Model
{
    protected $fillable = ['edition_id', 'steps', 'completed_steps', 'status', 'submitted_at', 'submitted_by', 'updated_by'];

    protected $casts = [
        'steps'           => 'array',
        'completed_steps' => 'array',
        'submitted_at'    => 'datetime',
    ];

    public function edition(): BelongsTo
    {
        return $this->belongsTo(Edition::class);
    }
}
