<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ShiftActivity extends Model
{
    public const CAT_COMPLETED_TASKS = 'completed_tasks';
    public const CAT_ZOOM_LECTURES = 'zoom_lectures';
    public const CAT_VIMEO_UPLOADS = 'vimeo_uploads';
    public const CAT_EDITED_LECTURES = 'edited_lectures';
    public const CAT_COURSE_MANAGEMENT = 'course_management';
    public const CAT_TRAINEE_ACCOUNTS = 'trainee_accounts';
    public const CAT_INTERNATIONAL_EXAMS = 'international_exams';
    public const CAT_INSTRUCTOR_COORDINATION = 'instructor_coordination';
    public const CAT_WEBSITE_UPDATES = 'website_updates';
    public const CAT_NOTES_PENDING = 'notes_pending';

    public const ALL_CATEGORIES = [
        self::CAT_COMPLETED_TASKS,
        self::CAT_ZOOM_LECTURES,
        self::CAT_VIMEO_UPLOADS,
        self::CAT_EDITED_LECTURES,
        self::CAT_COURSE_MANAGEMENT,
        self::CAT_TRAINEE_ACCOUNTS,
        self::CAT_INTERNATIONAL_EXAMS,
        self::CAT_INSTRUCTOR_COORDINATION,
        self::CAT_WEBSITE_UPDATES,
        self::CAT_NOTES_PENDING,
    ];

    public const STATUS_COMPLETED = 'completed';
    public const STATUS_IN_PROGRESS = 'in_progress';
    public const STATUS_PENDING = 'pending';
    public const STATUS_FOLLOW_UP = 'follow_up';

    protected $fillable = [
        'user_id',
        'shift_id',
        'activity_date',
        'description',
        'category',
        'related_course',
        'related_lecture',
        'zoom_room',
        'vimeo_url',
        'status',
        'notes',
    ];

    protected function casts(): array
    {
        return [
            'activity_date' => 'date:Y-m-d',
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

    /**
     * Smart keyword-based classification into one of the 10 operational categories.
     * Employees can always override/correct the classification before generating the report.
     */
    public static function inferCategory(string $description, string $status = self::STATUS_COMPLETED, ?string $zoomRoom = null, ?string $vimeoUrl = null): string
    {
        $text = mb_strtolower($description, 'UTF-8');

        if (in_array($status, [self::STATUS_PENDING, self::STATUS_FOLLOW_UP], true)) {
            return self::CAT_NOTES_PENDING;
        }

        if ($zoomRoom !== null && trim($zoomRoom) !== '') {
            return self::CAT_ZOOM_LECTURES;
        }
        if (preg_match('/\bzoom\b|زووم|زوم|روم\s*\d/iu', $text)) {
            return self::CAT_ZOOM_LECTURES;
        }

        if (($vimeoUrl !== null && trim($vimeoUrl) !== '') || preg_match('/\bvimeo\b|فيميو|فيميوا/iu', $text)) {
            return self::CAT_VIMEO_UPLOADS;
        }

        if (preg_match('/مونتاج|تم منتجة|تعديل الفيديو|editing/iu', $text)) {
            return self::CAT_EDITED_LECTURES;
        }

        if (preg_match('/اختبار|امتحان|الاختبارات الدولية|exam|candidate|ممتحن/iu', $text)) {
            return self::CAT_INTERNATIONAL_EXAMS;
        }

        if (preg_match('/أكونت|اكونت|متدرب|حسابات المتدربين|فتح الصلاحية|تمديد|trainee/iu', $text)) {
            return self::CAT_TRAINEE_ACCOUNTS;
        }

        if (preg_match('/بانر|سلايدر|الموقع|banner|slider|website|ويبسايت/iu', $text)) {
            return self::CAT_WEBSITE_UPDATES;
        }

        if (preg_match('/محاضر|إنستراكتور|دكتور|instructor|التواصل مع|تنسيق/iu', $text)) {
            return self::CAT_INSTRUCTOR_COORDINATION;
        }

        if (preg_match('/إنشاء كورس|انشاء كورس|راوند|round|ماتريال|material|شهادات/iu', $text)) {
            return self::CAT_COURSE_MANAGEMENT;
        }

        if (preg_match('/مشكلة|عطل|معلق|متابعة|دفع|payment|تسجيل ناقص|بانتظار/iu', $text)) {
            return self::CAT_NOTES_PENDING;
        }

        return self::CAT_COMPLETED_TASKS;
    }

    public static function arabicCategoryLabel(string $category): string
    {
        return match ($category) {
            self::CAT_COMPLETED_TASKS => 'المهام المكتملة',
            self::CAT_ZOOM_LECTURES => 'محاضرات Zoom',
            self::CAT_VIMEO_UPLOADS => 'الرفع على Vimeo',
            self::CAT_EDITED_LECTURES => 'المونتاج',
            self::CAT_COURSE_MANAGEMENT => 'إدارة الكورسات والمنصة',
            self::CAT_TRAINEE_ACCOUNTS => 'تحديثات أكونتات المتدربين',
            self::CAT_INTERNATIONAL_EXAMS => 'الاختبارات الدولية',
            self::CAT_INSTRUCTOR_COORDINATION => 'التنسيق مع المحاضرين',
            self::CAT_WEBSITE_UPDATES => 'تحديثات الموقع والبانرات',
            self::CAT_NOTES_PENDING => 'ملاحظات ومتابعات',
            default => $category,
        };
    }
}
