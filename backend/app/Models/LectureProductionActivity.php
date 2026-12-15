<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class LectureProductionActivity extends Model
{
    public $timestamps = false;

    protected $table = 'lecture_production_activity';

    public const ACTION_SUBMITTED = 'submitted';
    public const ACTION_STARTED = 'started_production';
    public const ACTION_CONTINUED_NEXT_SHIFT = 'continued_by_next_shift';
    public const ACTION_UPLOADED_VIMEO = 'uploaded_to_vimeo';
    public const ACTION_STATUS_CHANGED = 'status_changed';
    public const ACTION_COMPLETED = 'completed';
    public const ACTION_ADMIN_REASSIGNED = 'admin_reassigned';
    public const ACTION_ROLLBACK = 'rollback';

    protected $fillable = [
        'lecture_production_id',
        'user_id',
        'shift_id',
        'action',
        'from_status',
        'to_status',
        'previous_values',
        'new_values',
        'assigned_from_user_id',
        'assigned_to_user_id',
        'vimeo_url',
        'notes',
        'metadata',
        'reversed_at',
        'reversed_by_user_id',
        'reversal_reason',
        'reversed_activity_id',
        'reported_at',
        'reported_in_shift_report_id',
        'created_at',
    ];

    protected function casts(): array
    {
        return [
            'previous_values' => 'array',
            'new_values' => 'array',
            'metadata' => 'array',
            'reversed_at' => 'datetime',
            'reported_at' => 'datetime',
            'created_at' => 'datetime',
        ];
    }

    public function production(): BelongsTo
    {
        return $this->belongsTo(LectureProduction::class, 'lecture_production_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function shift(): BelongsTo
    {
        return $this->belongsTo(Shift::class);
    }

    public function assignedFrom(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_from_user_id');
    }

    public function assignedTo(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_to_user_id');
    }

    public function reversedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reversed_by_user_id');
    }

    public function reversedActivity(): BelongsTo
    {
        return $this->belongsTo(self::class, 'reversed_activity_id');
    }

    public function reportedInReport(): BelongsTo
    {
        return $this->belongsTo(ShiftReport::class, 'reported_in_shift_report_id');
    }

    public static function arabicActionLabel(string $action): string
    {
        return match ($action) {
            self::ACTION_SUBMITTED => 'تم الرفع لقائمة الإنتاج من MXC',
            self::ACTION_STARTED => 'استلام وبدء الإنتاج',
            self::ACTION_CONTINUED_NEXT_SHIFT => 'استكمال الإنتاج من الشيفت التالي',
            self::ACTION_UPLOADED_VIMEO => 'تسجيل الرفع على Vimeo',
            self::ACTION_STATUS_CHANGED => 'تغيير حالة الإنتاج',
            self::ACTION_COMPLETED => 'تأكيد اكتمال الإنتاج',
            self::ACTION_ADMIN_REASSIGNED => 'إعادة تخصيص من مدير النظام',
            self::ACTION_ROLLBACK => 'تراجع عن إجراء سابق (Rollback)',
            default => $action,
        };
    }
}
