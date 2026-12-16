<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ShiftAdminOverride extends Model
{
    protected $fillable = [
        'shift_id',
        'user_id',
        'operational_date',
        'opened_by_user_id',
        'allow_new_day_import',
        'reason',
        'opened_at',
    ];

    protected function casts(): array
    {
        return [
            'operational_date' => 'date:Y-m-d',
            'allow_new_day_import' => 'boolean',
            'opened_at' => 'datetime',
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

    public function openedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'opened_by_user_id');
    }
}
