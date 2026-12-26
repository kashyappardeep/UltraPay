<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class RechargeLimitCycle extends Model
{
    protected $fillable = [
        'user_id',
        'cycle_started_at',
        'cycle_ends_at',
        'limit_paise',
        'used_paise',
    ];

    protected $casts = [
        'cycle_started_at' => 'datetime',
        'cycle_ends_at' => 'datetime',
        'limit_paise' => 'integer',
        'used_paise' => 'integer',
    ];
}
