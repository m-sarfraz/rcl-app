<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** What the stream graphics show for one match (set from the director panel). */
class BroadcastState extends Model
{
    protected $primaryKey = 'match_id';
    public $incrementing = false;
    public const CREATED_AT = null;

    protected $fillable = ['match_id', 'graphic', 'params', 'auto'];

    protected $casts = ['params' => 'array', 'auto' => 'boolean', 'updated_at' => 'datetime'];
}
