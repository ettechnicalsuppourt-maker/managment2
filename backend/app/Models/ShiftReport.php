<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ShiftReport extends Model
{
    public const STATUS_SAVED = 'saved';
    public const STATUS_SHARED_WHATSAPP = 'shared_whatsapp';

    protected $fillable = [
        'user_id',
        'shift_id',
        'report_date',
        'completed_tasks',
        'pending_tasks',
        'imported_lectures',
        'shift_activities',
        'involved_employees',
        'completed_count',
        'total_tasks_count',
        'imported_lectures_count',
        'additional_notes',
        'report_content',
        'completion_percentage',
        'include_pending',
        'status',
        'shared_via_whatsapp_at',
        'unlocked_at',
        'unlocked_by_user_id',
    ];

    protected function casts(): array
    {
        return [
            'report_date' => 'date:Y-m-d',
            'completed_tasks' => 'array',
            'pending_tasks' => 'array',
            'imported_lectures' => 'array',
            'shift_activities' => 'array',
            'involved_employees' => 'array',
            'completed_count' => 'integer',
            'total_tasks_count' => 'integer',
            'imported_lectures_count' => 'integer',
            'completion_percentage' => 'float',
            'include_pending' => 'boolean',
            'shared_via_whatsapp_at' => 'datetime',
            'unlocked_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function shift(): BelongsTo
    {
        return $this->belongsTo(Shift::class);
    }

    public function unlockedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'unlocked_by_user_id');
    }
}
