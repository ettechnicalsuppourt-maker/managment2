<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ShiftHandover extends Model
{
    protected $fillable = [
        'shift_id',
        'user_id',
        'operational_date',
        'summary_snapshot',
        'notes',
        'handed_over_at',
    ];

    protected function casts(): array
    {
        return [
            'operational_date' => 'date:Y-m-d',
            'summary_snapshot' => 'array',
            'handed_over_at' => 'datetime',
        ];
    }

    public function shift(): BelongsTo
    {
        return $this->belongsTo(Shift::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
