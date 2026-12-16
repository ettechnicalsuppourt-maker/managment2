<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class LectureProduction extends Model
{
    protected $table = 'lecture_production';

    public const STATUS_PENDING = 'pending';
    public const STATUS_IN_PROGRESS = 'in_progress';
    public const STATUS_PROCESSING = 'processing';
    public const STATUS_EDITING = 'editing';
    public const STATUS_UPLOADED_TO_VIMEO = 'uploaded_to_vimeo';
    public const STATUS_NEEDS_ATTENTION = 'needs_attention';
    public const STATUS_COMPLETED = 'completed';

    public const ALL_STATUSES = [
        self::STATUS_PENDING,
        self::STATUS_IN_PROGRESS,
        self::STATUS_PROCESSING,
        self::STATUS_EDITING,
        self::STATUS_UPLOADED_TO_VIMEO,
        self::STATUS_NEEDS_ATTENTION,
        self::STATUS_COMPLETED,
    ];

    public const ACTIVE_WORK_STATUSES = [
        self::STATUS_IN_PROGRESS,
        self::STATUS_PROCESSING,
        self::STATUS_EDITING,
    ];

    public const UNFINISHED_STATUSES = [
        self::STATUS_PENDING,
        self::STATUS_IN_PROGRESS,
        self::STATUS_PROCESSING,
        self::STATUS_EDITING,
        self::STATUS_NEEDS_ATTENTION,
    ];

    protected $fillable = [
        'lecture_id',
        'operational_date',
        'source_shift_id',
        'status',
        'submitted_by_user_id',
        'submitted_at',
        'assigned_to_user_id',
        'assigned_shift_id',
        'production_started_at',
        'uploaded_by_user_id',
        'vimeo_url',
        'vimeo_video_id',
        'uploaded_at',
        'completed_by_user_id',
        'completed_at',
        'production_notes',
    ];

    protected function casts(): array
    {
        return [
            'operational_date' => 'date:Y-m-d',
            'submitted_at' => 'datetime',
            'production_started_at' => 'datetime',
            'uploaded_at' => 'datetime',
            'completed_at' => 'datetime',
        ];
    }

    public function lecture(): BelongsTo
    {
        return $this->belongsTo(Lecture::class);
    }

    public function sourceShift(): BelongsTo
    {
        return $this->belongsTo(Shift::class, 'source_shift_id');
    }

    public function assignedShift(): BelongsTo
    {
        return $this->belongsTo(Shift::class, 'assigned_shift_id');
    }

    public function submittedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'submitted_by_user_id');
    }

    public function assignedTo(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_to_user_id');
    }

    public function uploadedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'uploaded_by_user_id');
    }

    public function completedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'completed_by_user_id');
    }

    public function activities(): HasMany
    {
        return $this->hasMany(LectureProductionActivity::class, 'lecture_production_id')
            ->orderByDesc('created_at')
            ->orderByDesc('id');
    }

    /**
     * Validate that a URL belongs to Vimeo and optionally extract the Vimeo video ID.
     *
     * @return array{valid: bool, video_id: ?string}
     */
    public static function validateVimeoUrl(?string $url): array
    {
        if ($url === null) {
            return ['valid' => false, 'video_id' => null];
        }

        $trimmed = trim($url);
        if ($trimmed === '' || ! filter_var($trimmed, FILTER_VALIDATE_URL)) {
            return ['valid' => false, 'video_id' => null];
        }

        $parts = parse_url($trimmed);
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = strtolower((string) ($parts['host'] ?? ''));
        $path = (string) ($parts['path'] ?? '');

        if (! in_array($scheme, ['http', 'https'], true)) {
            return ['valid' => false, 'video_id' => null];
        }

        $allowedHosts = [
            'vimeo.com',
            'www.vimeo.com',
            'player.vimeo.com',
        ];
        if (! in_array($host, $allowedHosts, true)) {
            return ['valid' => false, 'video_id' => null];
        }

        // Match standard Vimeo video paths: /123456789, /video/123456789, /manage/videos/123456789, /channels/.../123456789
        if (preg_match('#/(?:video/|manage/videos/|channels/[^/]+/|groups/[^/]+/videos/)?(\d{5,15})(?:/[a-zA-Z0-9]+)?/?$#', $path, $m)) {
            return ['valid' => true, 'video_id' => $m[1]];
        }

        return ['valid' => false, 'video_id' => null];
    }

    public static function arabicStatusLabel(string $status): string
    {
        return match ($status) {
            self::STATUS_PENDING => 'قيد الانتظار (Pending)',
            self::STATUS_IN_PROGRESS => 'جاري العمل (In Progress)',
            self::STATUS_PROCESSING => 'معالجة (Processing)',
            self::STATUS_EDITING => 'مونتاج (Editing)',
            self::STATUS_UPLOADED_TO_VIMEO => 'تم الرفع على Vimeo',
            self::STATUS_NEEDS_ATTENTION => 'يحتاج متابعة (Needs Attention)',
            self::STATUS_COMPLETED => 'مكتملة (Completed)',
            default => $status,
        };
    }
}
