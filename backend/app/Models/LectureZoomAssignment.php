<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class LectureZoomAssignment extends Model
{
    public const STATUS_PENDING = 'pending';
    public const STATUS_CREATED = 'created';
    public const STATUS_NEEDS_UPDATE = 'needs_update';
    public const STATUS_CANCELLED = 'cancelled';

    public const ALL_STATUSES = [
        self::STATUS_PENDING,
        self::STATUS_CREATED,
        self::STATUS_NEEDS_UPDATE,
        self::STATUS_CANCELLED,
    ];

    public const ACTIVE_OCCUPYING_STATUSES = [
        self::STATUS_CREATED,
        self::STATUS_NEEDS_UPDATE,
    ];

    protected $fillable = [
        'lecture_id',
        'zoom_room_number',
        'meeting_url',
        'instructor_name',
        'instructor_contact',
        'link_sent_to_instructor',
        'link_sent_at',
        'link_sent_by_user_id',
        'status',
        'operational_date',
        'lecture_date',
        'start_time',
        'end_time',
        'notes',
        'created_by_user_id',
        'updated_by_user_id',
        'cancelled_at',
    ];

    protected function casts(): array
    {
        return [
            'zoom_room_number' => 'integer',
            'link_sent_to_instructor' => 'boolean',
            'link_sent_at' => 'datetime',
            'operational_date' => 'date:Y-m-d',
            'lecture_date' => 'date:Y-m-d',
            'cancelled_at' => 'datetime',
        ];
    }

    public function lecture(): BelongsTo
    {
        return $this->belongsTo(Lecture::class);
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_user_id');
    }

    public function updatedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by_user_id');
    }

    public function linkSentBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'link_sent_by_user_id');
    }

    public function notificationState(): string
    {
        if ($this->status !== self::STATUS_CREATED && $this->status !== self::STATUS_NEEDS_UPDATE) {
            return 'not_created';
        }

        return $this->link_sent_to_instructor ? 'sent_to_instructor' : 'created_not_sent';
    }

    public function activities(): HasMany
    {
        return $this->hasMany(LectureZoomActivity::class, 'lecture_zoom_assignment_id')
            ->orderByDesc('created_at')
            ->orderByDesc('id');
    }

    /**
     * Validate that the pasted URL is a real Zoom meeting link.
     */
    public static function isValidZoomUrl(?string $url): bool
    {
        if ($url === null) {
            return false;
        }
        $trimmed = trim($url);
        if ($trimmed === '' || ! filter_var($trimmed, FILTER_VALIDATE_URL)) {
            return false;
        }
        $parts = parse_url($trimmed);
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = strtolower((string) ($parts['host'] ?? ''));

        if (! in_array($scheme, ['http', 'https'], true)) {
            return false;
        }

        return $host === 'zoom.us'
            || str_ends_with($host, '.zoom.us')
            || $host === 'zoom.gov'
            || str_ends_with($host, '.zoom.gov');
    }

    public static function arabicStatusLabel(string $status): string
    {
        return match ($status) {
            self::STATUS_PENDING => 'بانتظار إنشاء رابط (Pending)',
            self::STATUS_CREATED => 'تم إنشاء الرابط (Created)',
            self::STATUS_NEEDS_UPDATE => 'يحتاج تعديل (Needs Update)',
            self::STATUS_CANCELLED => 'ملغي (Cancelled)',
            default => $status,
        };
    }
}
