<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class LectureZoomActivity extends Model
{
    public $timestamps = false;

    protected $table = 'lecture_zoom_activity';

    public const ACTION_ASSIGNED = 'assigned';
    public const ACTION_URL_ADDED = 'url_added';
    public const ACTION_EDITED = 'edited';
    public const ACTION_ROOM_CHANGED = 'room_changed';
    public const ACTION_CANCELLED = 'cancelled';
    public const ACTION_RESTORED = 'restored';
    public const ACTION_LINK_SENT = 'link_sent_to_instructor';
    public const ACTION_ROLLBACK = 'rollback';

    protected $fillable = [
        'lecture_zoom_assignment_id',
        'lecture_id',
        'user_id',
        'action',
        'from_status',
        'to_status',
        'previous_values',
        'new_values',
        'notes',
        'reversed_at',
        'reversed_by_user_id',
        'reversal_reason',
        'reversed_activity_id',
        'created_at',
    ];

    protected function casts(): array
    {
        return [
            'previous_values' => 'array',
            'new_values' => 'array',
            'reversed_at' => 'datetime',
            'created_at' => 'datetime',
        ];
    }

    public function assignment(): BelongsTo
    {
        return $this->belongsTo(LectureZoomAssignment::class, 'lecture_zoom_assignment_id');
    }

    public function lecture(): BelongsTo
    {
        return $this->belongsTo(Lecture::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function reversedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reversed_by_user_id');
    }

    public static function arabicActionLabel(string $action): string
    {
        return match ($action) {
            self::ACTION_ASSIGNED => 'تعيين روم Zoom وإنشاء الرابط',
            self::ACTION_URL_ADDED => 'إضافة رابط اجتماع Zoom',
            self::ACTION_EDITED => 'تعديل بيانات رابط Zoom',
            self::ACTION_ROOM_CHANGED => 'تغيير رقم روم Zoom',
            self::ACTION_CANCELLED => 'إلغاء اجتماع Zoom',
            self::ACTION_RESTORED => 'استعادة تعيين Zoom',
            self::ACTION_LINK_SENT => 'تأكيد إرسال رابط Zoom للمحاضر',
            self::ACTION_ROLLBACK => 'تراجع عن إجراء Zoom (Rollback)',
            default => $action,
        };
    }
}
