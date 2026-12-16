<?php

namespace App\Services\Production;

use App\Models\Lecture;
use App\Models\LectureProduction;
use App\Models\ShiftAdminOverride;
use Carbon\Carbon;

class DailyClosureService
{
    public const STATUS_NOT_IN_PRODUCTION = 'not_in_production';

    /**
     * A lecture is considered genuinely closed ONLY when:
     * - It has a production record
     * - Its status is explicitly `completed`
     * - Both `completed_by_user_id` and `completed_at` are recorded
     */
    public function isLectureClosed(Lecture $lecture): bool
    {
        $production = $lecture->production;

        return $production !== null
            && $production->status === LectureProduction::STATUS_COMPLETED
            && $production->completed_by_user_id !== null
            && $production->completed_at !== null;
    }

    /**
     * Evaluate whether MXC screenshot extraction and lecture import are unlocked
     * for the given target operational date.
     *
     * Strict Business Rule:
     * - 100% of lectures belonging to any other operational date (especially the previous day)
     *   must be explicitly `completed` before importing lectures for a new operational date.
     * - Checking all dates != $targetOperationalDate prevents bypassing the gate by
     *   jumping forward or backward in the date selector.
     */
    public function evaluateForImport(string $targetOperationalDate): array
    {
        $otherLectures = Lecture::with([
            'importedBy:id,name',
            'production.assignedTo:id,name',
            'production.uploadedBy:id,name',
            'production.completedBy:id,name',
        ])
            ->whereDate('operational_date', '!=', $targetOperationalDate)
            ->orderByDesc('operational_date')
            ->orderBy('id')
            ->get();

        $unclosedByDate = [];
        $allBlockingRemaining = [];

        foreach ($otherLectures as $lecture) {
            if (! $this->isLectureClosed($lecture)) {
                $dateKey = $lecture->operational_date?->format('Y-m-d') ?? '';
                if ($dateKey !== '') {
                    $unclosedByDate[$dateKey] = ($unclosedByDate[$dateKey] ?? 0) + 1;
                }
                $allBlockingRemaining[] = $lecture;
            }
        }

        $unclosedDates = array_keys($unclosedByDate);
        rsort($unclosedDates);

        // Determine which previous operational date to summarize on the Daily Closure Dashboard:
        // 1. If any date != target has unclosed lectures, focus on the most recent unclosed date.
        // 2. Otherwise, pick the most recent operational date < target that has lectures,
        //    or fallback to target - 1 day.
        if (count($unclosedDates) > 0) {
            $evaluatedDate = $unclosedDates[0];
        } else {
            $latestPriorDate = Lecture::whereDate('operational_date', '<', $targetOperationalDate)
                ->orderByDesc('operational_date')
                ->value('operational_date');

            if ($latestPriorDate) {
                $evaluatedDate = Carbon::parse($latestPriorDate)->format('Y-m-d');
            } else {
                $evaluatedDate = Carbon::parse($targetOperationalDate)->subDay()->format('Y-m-d');
            }
        }

        // Load EVERY lecture belonging to $evaluatedDate (including those not yet submitted to production)
        $evaluatedLectures = Lecture::with([
            'importedBy:id,name',
            'production.assignedTo:id,name',
            'production.uploadedBy:id,name',
            'production.completedBy:id,name',
        ])
            ->whereDate('operational_date', $evaluatedDate)
            ->orderBy('id')
            ->get();

        $totalCount = $evaluatedLectures->count();
        $completedCount = 0;

        foreach ($evaluatedLectures as $lecture) {
            if ($this->isLectureClosed($lecture)) {
                $completedCount++;
            }
        }

        $uncompletedCount = $totalCount - $completedCount;

        $statusBreakdown = [
            self::STATUS_NOT_IN_PRODUCTION => 0,
            LectureProduction::STATUS_PENDING => 0,
            LectureProduction::STATUS_IN_PROGRESS => 0,
            LectureProduction::STATUS_PROCESSING => 0,
            LectureProduction::STATUS_EDITING => 0,
            LectureProduction::STATUS_UPLOADED_TO_VIMEO => 0,
            LectureProduction::STATUS_NEEDS_ATTENTION => 0,
        ];

        $serializedRemaining = [];
        foreach ($allBlockingRemaining as $lecture) {
            $prod = $lecture->production;
            $status = $prod ? $prod->status : self::STATUS_NOT_IN_PRODUCTION;
            if (! array_key_exists($status, $statusBreakdown)) {
                $statusBreakdown[$status] = 0;
            }
            $statusBreakdown[$status]++;

            $responsibleUser = $prod?->assignedTo
                ?? $prod?->uploadedBy
                ?? $lecture->importedBy;

            $serializedRemaining[] = [
                'lecture_id' => $lecture->id,
                'production_id' => $prod?->id,
                'operational_date' => $lecture->operational_date?->format('Y-m-d') ?? '',
                'course_name' => $lecture->course_name,
                'course_identifier' => $lecture->course_identifier ?? '',
                'display_course_title' => $lecture->displayCourseTitle(),
                'lecture_number' => $lecture->lecture_number ?? '',
                'instructor_name' => $lecture->instructor_name ?? '',
                'status' => $status,
                'status_label' => $status === self::STATUS_NOT_IN_PRODUCTION
                    ? 'لم تُرسل لقائمة الإنتاج بعد'
                    : LectureProduction::arabicStatusLabel($status),
                'responsible_user_id' => $responsibleUser?->id,
                'responsible_user_name' => $responsibleUser?->name ?? 'غير معيّن',
                'vimeo_url' => $prod?->vimeo_url ?? '',
                'production_notes' => $prod?->production_notes ?? '',
            ];
        }

        $totalBlockingUncompleted = count($serializedRemaining);
        $isClosed = $totalBlockingUncompleted === 0 && ($completedCount === $totalCount);

        // If an Admin explicitly opened a new shift for $targetOperationalDate, allow importing
        // new lectures immediately while still surfacing any remaining prior-day items for visibility.
        $hasAdminOverride = ShiftAdminOverride::whereDate('operational_date', $targetOperationalDate)
            ->where('allow_new_day_import', true)
            ->exists();

        $canImport = $isClosed || $hasAdminOverride;

        $blockingReason = null;
        if (! $canImport) {
            $blockingReason = "لا يمكن استيراد محاضرات يوم جديد ({$targetOperationalDate}) قبل إغلاق 100% من محاضرات اليوم التشغيلي السابق ({$evaluatedDate}). المتبقي غير المكتمل: {$totalBlockingUncompleted} محاضرة.";
        }

        return [
            'target_operational_date' => $targetOperationalDate,
            'previous_operational_date' => $evaluatedDate,
            'unclosed_dates' => $unclosedDates,
            'total_lectures_count' => $totalCount,
            'completed_lectures_count' => $completedCount,
            'uncompleted_lectures_count' => $uncompletedCount,
            'total_blocking_uncompleted_count' => $totalBlockingUncompleted,
            'is_closed' => $isClosed,
            'admin_override' => $hasAdminOverride,
            'can_import' => $canImport,
            'blocking_reason' => $blockingReason,
            'status_breakdown' => $statusBreakdown,
            'remaining_lectures' => $serializedRemaining,
        ];
    }
}
