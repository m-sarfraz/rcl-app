<?php

namespace App\Models;

use App\Support\RichText;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A VCC meeting: when, where, who, and a rich-text agenda (English or Urdu). */
class Meeting extends Model
{
    use Concerns\LogsActivity;

    protected $fillable = [
        'title', 'meeting_at', 'host', 'venue', 'chaired_by', 'attendees',
        'edition_id', 'status', 'agenda_html', 'is_published', 'created_by',
    ];

    protected $casts = [
        'meeting_at'   => 'datetime',
        'is_published' => 'boolean',
    ];

    /** The agenda is sanitised every time it is written, whoever writes it. */
    public function setAgendaHtmlAttribute(?string $value): void
    {
        $this->attributes['agenda_html'] = RichText::clean($value);
    }

    public function edition(): BelongsTo
    {
        return $this->belongsTo(Edition::class);
    }

    public function scopePublished(Builder $query): Builder
    {
        return $query->where('is_published', true);
    }
}
