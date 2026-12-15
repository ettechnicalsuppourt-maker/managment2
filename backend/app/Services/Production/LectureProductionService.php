<?php

namespace App\Services\Production;

use App\Models\Lecture;
use App\Models\LectureProduction;
use App\Models\LectureProductionActivity;
use App\Models\Shift;
use App\Models\ShiftHandover;
use App\Models\User;
use Illuminate\Support\Collection;

class LectureProductionService
{
    /**
     * Create a production queue record for a confirmed lecture if one does not already exist.
     *
     * @return array{production: LectureProduction, created: bool}
     */
    public function submitLectureToQueue(Lecture $lecture, User $user, ?Shift $sourceShift = null): array
    {
        $existing = LectureProduction::where('lecture_id', $lecture->id)->first();
        if ($existing) {
            return ['production' => $existing, 'created' => false];
        }

        $now = now();
        $shiftId = $sourceShift?->id ?? $lecture->shift_id;

        $production = LectureProduction::create([
            'lecture_id' => $lecture->id,
            'operational_date' => $lecture->operational_date?->format('Y-m-d') ?? $now->toDateString(),
            'source_shift_id' => $shiftId,
            'status' => LectureProduction::STATUS_PENDING,
            'submitted_by_user_id' => $user->id,
            'submitted_at' => $now,
        ]);

        $this->logActivity(
            production: $production,
            user: $user,
            shiftId: $shiftId,
            action: 'submitted',
            fromStatus: null,
            toStatus: LectureProduction::STATUS_PENDING,
            notes: 'تم رفع المحاضرة إلى قائمة الإنتاج من MXC Server.'
        );

        return ['production' => $production, 'created' => true];
    }

    public function logActivity(
        LectureProduction $production,
        ?User $user,
        ?int $shiftId,
        string $action,
        ?string $fromStatus = null,
        ?string $toStatus = null,
        ?int $assignedFromUserId = null,
        ?int $assignedToUserId = null,
        ?string $vimeoUrl = null,
        ?string $notes = null,
        ?array $metadata = null
    ): LectureProductionActivity {
        return LectureProductionActivity::create([
            'lecture_production_id' => $production->id,
            'user_id' => $user?->id,
            'shift_id' => $shiftId ?? $user?->assigned_shift_id,
            'action' => $action,
            'from_status' => $fromStatus,
            'to_status' => $toStatus,
            'assigned_from_user_id' => $assignedFromUserId,
            'assigned_to_user_id' => $assignedToUserId,
            'vimeo_url' => $vimeoUrl,
            'notes' => $notes,
            'metadata' => $metadata,
            'created_at' => now(),
        ]);
    }

    /**
     * Build live handover summary metrics from the shared persistent production queue.
     */
    public function buildHandoverSummary(?string $operationalDate = null): array
    {
        $query = LectureProduction::with([
            'lecture',
            'assignedTo:id,name,username,assigned_shift_id',
            'assignedTo.assignedShift:id,name,code',
            'submittedBy:id,name,username',
            'uploadedBy:id,name,username',
        ]);

        // Include all unfinished records across calendar days PLUS finished records for the operational date (or all if null)
        if ($operationalDate !== null) {
            $query->where(function ($q) use ($operationalDate) {
                $q->whereIn('status', LectureProduction::UNFINISHED_STATUSES)
                    ->orWhereDate('operational_date', $operationalDate)
                    ->orWhereDate('uploaded_at', $operationalDate)
                    ->orWhereDate('completed_at', $operationalDate);
            });
        }

        $items = $query->orderBy('operational_date')->orderBy('id')->get();

        $pending = $items->where('status', LectureProduction::STATUS_PENDING)->count();
        $inProgress = $items->where('status', LectureProduction::STATUS_IN_PROGRESS)->count();
        $uploadedToVimeo = $items->where('status', LectureProduction::STATUS_UPLOADED_TO_VIMEO)->count();
        $needsAttention = $items->where('status', LectureProduction::STATUS_NEEDS_ATTENTION)->count();
        $completed = $items->where('status', LectureProduction::STATUS_COMPLETED)->count();
        $assigned = $items->whereNotNull('assigned_to_user_id')->count();

        $unfinishedItems = $items
            ->filter(fn (LectureProduction $p) => in_array($p->status, LectureProduction::UNFINISHED_STATUSES, true))
            ->map(fn (LectureProduction $p) => [
                'production_id' => $p->id,
                'lecture_id' => $p->lecture_id,
                'course_title' => $p->lecture?->displayCourseTitle() ?? '—',
                'lecture_number' => $p->lecture?->lecture_number ?? '',
                'instructor_name' => $p->lecture?->instructor_name ?? '',
                'operational_date' => $p->operational_date?->format('Y-m-d') ?? '',
                'status' => $p->status,
                'status_label' => LectureProduction::arabicStatusLabel($p->status),
                'assigned_to_name' => $p->assignedTo?->name ?? 'غير معيّن',
                'assigned_shift_name' => $p->assignedTo?->assignedShift?->name ?? '',
                'production_notes' => $p->production_notes ?? '',
            ])
            ->values()
            ->all();

        return [
            'total_received' => $items->count(),
            'total_assigned' => $assigned,
            'total_completed' => $completed,
            'total_uploaded_to_vimeo' => $uploadedToVimeo,
            'total_pending' => $pending,
            'total_in_progress' => $inProgress,
            'total_needs_attention' => $needsAttention,
            'total_unfinished' => count($unfinishedItems),
            'unfinished_items' => $unfinishedItems,
        ];
    }

    /**
     * Build production report data for automatic Arabic WhatsApp Shift Reports.
     */
    public function buildShiftReportProductionData(Shift $shift, string $reportDate): array
    {
        $isNightShift = $shift->is_overnight || $shift->code === 'night';
        $isEveningShift = $shift->code === 'evening';

        if (! $isNightShift && ! $isEveningShift) {
            return [];
        }

        $allRelevant = LectureProduction::with([
            'lecture',
            'assignedTo:id,name',
            'uploadedBy:id,name',
            'submittedBy:id,name',
        ])
            ->orderBy('operational_date')
            ->orderBy('id')
            ->get();

        if ($isNightShift) {
            // 1. Submitted to production queue from MXC for this operational date
            $submittedToday = $allRelevant
                ->filter(fn (LectureProduction $p) => $p->operational_date?->format('Y-m-d') === $reportDate)
                ->map(fn (LectureProduction $p) => $this->formatForReport($p))
                ->values()
                ->all();

            // 2. Remaining unfinished lectures from previous shifts / operational dates (or still unfinished)
            $remainingUnfinished = $allRelevant
                ->filter(fn (LectureProduction $p) => in_array($p->status, LectureProduction::UNFINISHED_STATUSES, true))
                ->map(fn (LectureProduction $p) => $this->formatForReport($p))
                ->values()
                ->all();

            // 3. Lectures uploaded to Vimeo or completed during this Night Shift operational date
            $uploadedOrCompletedByNight = $allRelevant
                ->filter(function (LectureProduction $p) use ($shift, $reportDate) {
                    if (! in_array($p->status, [LectureProduction::STATUS_UPLOADED_TO_VIMEO, LectureProduction::STATUS_COMPLETED], true)) {
                        return false;
                    }
                    $uploadedToday = $p->uploaded_at?->format('Y-m-d') === $reportDate
                        || $p->completed_at?->format('Y-m-d') === $reportDate;
                    $byNightShift = $p->assigned_shift_id === $shift->id
                        || $p->uploadedBy?->assigned_shift_id === $shift->id;

                    return $uploadedToday && $byNightShift;
                })
                ->map(fn (LectureProduction $p) => $this->formatForReport($p))
                ->values()
                ->all();

            return [
                'shift_type' => 'night',
                'submitted_to_production' => $submittedToday,
                'remaining_from_previous' => $remainingUnfinished,
                'completed_uploads' => $uploadedOrCompletedByNight,
            ];
        }

        // Evening Shift Report
        $workedOn = $allRelevant
            ->filter(function (LectureProduction $p) use ($shift, $reportDate) {
                $touchedToday = $p->production_started_at?->format('Y-m-d') === $reportDate
                    || $p->uploaded_at?->format('Y-m-d') === $reportDate
                    || $p->updated_at?->format('Y-m-d') === $reportDate;
                $isEveningWork = $p->assigned_shift_id === $shift->id
                    || $p->assignedTo?->assigned_shift_id === $shift->id;

                return $p->assigned_to_user_id !== null && ($isEveningWork || $touchedToday)
                    && $p->status !== LectureProduction::STATUS_PENDING;
            })
            ->map(fn (LectureProduction $p) => $this->formatForReport($p))
            ->values()
            ->all();

        $uploadedToVimeo = $allRelevant
            ->filter(function (LectureProduction $p) use ($shift, $reportDate) {
                if (! in_array($p->status, [LectureProduction::STATUS_UPLOADED_TO_VIMEO, LectureProduction::STATUS_COMPLETED], true)) {
                    return false;
                }
                if (empty($p->vimeo_url)) {
                    return false;
                }
                $uploadedToday = $p->uploaded_at?->format('Y-m-d') === $reportDate
                    || $p->operational_date?->format('Y-m-d') === $reportDate;
                $byEvening = $p->assigned_shift_id === $shift->id
                    || $p->uploadedBy?->assigned_shift_id === $shift->id;

                return $uploadedToday && $byEvening;
            })
            ->map(fn (LectureProduction $p) => $this->formatForReport($p))
            ->values()
            ->all();

        $remainingForNextShift = $allRelevant
            ->filter(fn (LectureProduction $p) => in_array($p->status, LectureProduction::UNFINISHED_STATUSES, true))
            ->map(fn (LectureProduction $p) => $this->formatForReport($p))
            ->values()
            ->all();

        return [
            'shift_type' => 'evening',
            'worked_on' => $workedOn,
            'uploaded_to_vimeo' => $uploadedToVimeo,
            'remaining_for_next_shift' => $remainingForNextShift,
        ];
    }

    private function formatForReport(LectureProduction $p): array
    {
        return [
            'production_id' => $p->id,
            'course_title' => $p->lecture?->displayCourseTitle() ?? '—',
            'lecture_number' => $p->lecture?->lecture_number ?? '',
            'instructor_name' => $p->lecture?->instructor_name ?? '',
            'status' => $p->status,
            'status_label' => LectureProduction::arabicStatusLabel($p->status),
            'employee_name' => $p->assignedTo?->name ?? $p->uploadedBy?->name ?? 'غير معيّن',
            'vimeo_url' => $p->vimeo_url ?? '',
            'operational_date' => $p->operational_date?->format('Y-m-d') ?? '',
        ];
    }

    public function serializeProduction(LectureProduction $p): array
    {
        $lecture = $p->lecture;
        $isDelayed = in_array($p->status, LectureProduction::UNFINISHED_STATUSES, true)
            && $p->submitted_at !== null
            && $p->submitted_at->lt(now()->subHours(12));

        return [
            'id' => $p->id,
            'lecture_id' => $p->lecture_id,
            'operational_date' => $p->operational_date?->format('Y-m-d') ?? '',
            'status' => $p->status,
            'status_label' => LectureProduction::arabicStatusLabel($p->status),
            'is_delayed' => $isDelayed,
            'course_name' => $lecture?->course_name ?? '',
            'course_identifier' => $lecture?->course_identifier ?? '',
            'display_course_title' => $lecture?->displayCourseTitle() ?? '',
            'badge_number' => $lecture?->badge_number,
            'lecture_number' => $lecture?->lecture_number ?? '',
            'instructor_name' => $lecture?->instructor_name ?? '',
            'delivery_mode' => $lecture?->delivery_mode ?? '',
            'lecture_date' => $lecture?->lecture_date?->format('Y-m-d') ?? '',
            'start_time' => $lecture?->start_time ?? '',
            'end_time' => $lecture?->end_time ?? '',
            'session_status' => $lecture?->session_status ?? '',
            'source_image' => $lecture?->source_image ?? '',
            'screenshot_upload_id' => $lecture?->screenshot_upload_id,
            'source_shift_id' => $p->source_shift_id,
            'source_shift_name' => $p->sourceShift?->name ?? '',
            'submitted_by_user_id' => $p->submitted_by_user_id,
            'submitted_by_name' => $p->submittedBy?->name ?? '',
            'submitted_at' => $p->submitted_at?->toIso8601String(),
            'assigned_to_user_id' => $p->assigned_to_user_id,
            'assigned_to_name' => $p->assignedTo?->name ?? null,
            'assigned_shift_id' => $p->assigned_shift_id,
            'assigned_shift_name' => $p->assignedShift?->name ?? null,
            'production_started_at' => $p->production_started_at?->toIso8601String(),
            'uploaded_by_user_id' => $p->uploaded_by_user_id,
            'uploaded_by_name' => $p->uploadedBy?->name ?? null,
            'vimeo_url' => $p->vimeo_url ?? '',
            'vimeo_video_id' => $p->vimeo_video_id ?? '',
            'uploaded_at' => $p->uploaded_at?->toIso8601String(),
            'completed_by_user_id' => $p->completed_by_user_id,
            'completed_by_name' => $p->completedBy?->name ?? null,
            'completed_at' => $p->completed_at?->toIso8601String(),
            'production_notes' => $p->production_notes ?? '',
            'created_at' => $p->created_at?->toIso8601String(),
            'updated_at' => $p->updated_at?->toIso8601String(),
        ];
    }

    public function serializeHandover(?ShiftHandover $handover): ?array
    {
        if (! $handover) {
            return null;
        }

        return [
            'id' => $handover->id,
            'shift_id' => $handover->shift_id,
            'shift_name' => $handover->shift?->name ?? '',
            'shift_code' => $handover->shift?->code ?? '',
            'user_id' => $handover->user_id,
            'user_name' => $handover->user?->name ?? '',
            'operational_date' => $handover->operational_date?->format('Y-m-d') ?? '',
            'summary_snapshot' => $handover->summary_snapshot ?? [],
            'notes' => $handover->notes ?? '',
            'handed_over_at' => $handover->handed_over_at?->toIso8601String(),
        ];
    }
}
