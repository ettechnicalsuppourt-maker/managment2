<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;

class Lecture extends Model
{
    public const REVIEW_CONFIRMED = 'confirmed';
    public const REVIEW_MANUALLY_EDITED = 'manually_edited';
    public const REVIEW_MANUALLY_ADDED = 'manually_added';

    protected $fillable = [
        'course_name',
        'course_identifier',
        'badge_number',
        'lecture_number',
        'instructor_name',
        'delivery_mode',
        'start_time',
        'end_time',
        'session_status',
        'lecture_date',
        'operational_date',
        'imported_by_user_id',
        'shift_id',
        'screenshot_upload_id',
        'source_image',
        'imported_at',
        'review_status',
        'confidence_score',
        'uncertain_fields',
        'fingerprint',
    ];

    protected function casts(): array
    {
        return [
            'badge_number' => 'integer',
            'lecture_date' => 'date:Y-m-d',
            'operational_date' => 'date:Y-m-d',
            'imported_at' => 'datetime',
            'confidence_score' => 'float',
            'uncertain_fields' => 'array',
        ];
    }

    public function importedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'imported_by_user_id');
    }

    public function shift(): BelongsTo
    {
        return $this->belongsTo(Shift::class);
    }

    public function screenshotUpload(): BelongsTo
    {
        return $this->belongsTo(MxcScreenshotUpload::class, 'screenshot_upload_id');
    }

    public function production(): HasOne
    {
        return $this->hasOne(LectureProduction::class, 'lecture_id');
    }

    public function zoomAssignment(): HasOne
    {
        return $this->hasOne(LectureZoomAssignment::class, 'lecture_id');
    }

    /**
     * Build a deterministic normalized fingerprint for duplicate detection.
     */
    public static function computeFingerprint(array $record): string
    {
        $normalize = static function (?string $val): string {
            if ($val === null) {
                return '';
            }
            $clean = mb_strtolower(trim($val), 'UTF-8');
            // Normalize Arabic alef/taa marbuta/alef maksura variations for robust duplicate matching
            $clean = str_replace(['أ', 'إ', 'آ'], 'ا', $clean);
            $clean = str_replace(['ة'], 'ه', $clean);
            $clean = str_replace(['ى'], 'ي', $clean);
            $clean = preg_replace('/\s+/u', ' ', $clean) ?? $clean;

            return trim($clean);
        };

        $parts = [
            $normalize($record['course_name'] ?? ''),
            $normalize($record['course_identifier'] ?? ''),
            $normalize($record['lecture_number'] ?? ''),
            $normalize($record['instructor_name'] ?? ''),
            $normalize($record['lecture_date'] ?? ''),
            $normalize($record['start_time'] ?? ''),
            $normalize($record['end_time'] ?? ''),
        ];

        return hash('sha256', implode('|', $parts));
    }

    /**
     * Display title combining course_name and course_identifier without duplicating identifier.
     */
    public function displayCourseTitle(): string
    {
        $name = trim((string) $this->course_name);
        $id = trim((string) ($this->course_identifier ?? ''));

        if ($id === '' || str_ends_with(mb_strtolower($name), mb_strtolower($id))) {
            return $name;
        }

        return "{$name} {$id}";
    }
}
