<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Notification extends Model
{
    use Concerns\LogsActivity;

    use HasFactory;

    protected $fillable = [
        'message','type','is_active','is_ticker','expires_at','created_by',
    ];

    protected $casts = [
        'is_active'  => 'boolean',
        'is_ticker'  => 'boolean',
        'expires_at' => 'datetime',
    ];

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
