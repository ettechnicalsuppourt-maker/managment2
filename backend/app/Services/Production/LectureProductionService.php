<?php

namespace App\Services\Production;

use App\Models\Lecture;
use App\Models\LectureProduction;
use App\Models\LectureProductionActivity;
use App\Models\LectureZoomAssignment;
use App\Models\Shift;
use App\Models\ShiftHandover;
use App\Models\User;
use Illuminate\Support\Facades\DB;

class LectureProductionService
{
    /**
     * Capture the reversible production state snapshot for audit & rollback.
     */
    public function captureStateSnapshot(LectureProduction $p): array
    {
        return [
            'status' => $p->status,
            'assigned_to_user_id' => $p->assigned_to_user_id,
            'assigned_shift_id' => $p->assigned_shift_id,
            'production_started_at' => $p->production_started_at?->toDateTimeString(),
            'uploaded_by_user_id' => $p->uploaded_by_user_id,
            'vimeo_url' => $p->vimeo_url,
            'vimeo_video_id' => $p->vimeo_video_id,
            'uploaded_at' => $p->uploaded_at?->toDateTimeString(),
            'completed_by_user_id' => $p->completed_by_user_id,
            'completed_at' => $p->completed_at?->toDateTimeString(),
            'production_notes' => $p->production_notes,
        ];
    }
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
            action: LectureProductionActivity::ACTION_SUBMITTED,
            fromStatus: null,
            toStatus: LectureProduction::STATUS_PENDING,
            previousValues: null,
            newValues: $this->captureStateSnapshot($production),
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
        ?array $metadata = null,
        ?array $previousValues = null,
        ?array $newValues = null,
        ?int $reversedActivityId = null
    ): LectureProductionActivity {
        return LectureProductionActivity::create([
            'lecture_production_id' => $production->id,
            'user_id' => $user?->id,
            'shift_id' => $shiftId ?? $user?->assigned_shift_id,
            'action' => $action,
            'from_status' => $fromStatus,
            'to_status' => $toStatus,
            'previous_values' => $previousValues,
            'new_values' => $newValues,
            'assigned_from_user_id' => $assignedFromUserId,
            'assigned_to_user_id' => $assignedToUserId,
            'vimeo_url' => $vimeoUrl,
            'notes' => $notes,
            'metadata' => $metadata,
            'reversed_activity_id' => $reversedActivityId,
            'created_at' => now(),
        ]);
    }

    /**
     * Evaluate whether a given activity can safely be rolled back by the requesting user.
     *
     * @return array{can_undo: bool, reason: ?string, http_status: int}
     */
    public function evaluateUndoEligibility(
        LectureProduction $production,
        LectureProductionActivity $activity,
        User $actor
    ): array {
        if ((int) $activity->lecture_production_id !== (int) $production->id) {
            return ['can_undo' => false, 'reason' => 'الإجراء غير مرتبط بهذه المحاضرة.', 'http_status' => 404];
        }

        if ($activity->reversed_at !== null) {
            return ['can_undo' => false, 'reason' => 'تم التراجع عن هذا الإجراء مسبقاً.', 'http_status' => 409];
        }

        if (in_array($activity->action, [LectureProductionActivity::ACTION_SUBMITTED, LectureProductionActivity::ACTION_ROLLBACK], true)) {
            return ['can_undo' => false, 'reason' => 'لا يمكن التراجع عن هذا النوع من السجلات.', 'http_status' => 422];
        }

        if (! is_array($activity->previous_values) || empty($activity->previous_values)) {
            return ['can_undo' => false, 'reason' => 'لا توجد حالة سابقة محفوظة لهذا الإجراء.', 'http_status' => 422];
        }

        // Rule 10: Prevent rollback if later un-reversed dependent actions exist on this lecture
        $hasLaterDependent = LectureProductionActivity::where('lecture_production_id', $production->id)
            ->where('id', '>', $activity->id)
            ->whereNull('reversed_at')
            ->where('action', '!=', LectureProductionActivity::ACTION_ROLLBACK)
            ->exists();

        if ($hasLaterDependent) {
            return [
                'can_undo' => false,
                'reason' => 'لا يمكن التراجع عن هذا الإجراء لوجود إجراءات لاحقة تعتمد عليه. تراجع عن الإجراء الأحدث أولاً.',
                'http_status' => 409,
            ];
        }

        $isAdmin = $actor->isAdmin();

        // Completed Lecture Protection: non-admin cannot reverse earlier non-completion actions on a completed lecture
        if ($production->status === LectureProduction::STATUS_COMPLETED
            && $activity->action !== LectureProductionActivity::ACTION_COMPLETED
            && ! $isAdmin
        ) {
            return [
                'can_undo' => false,
                'reason' => 'هذه المحاضرة مكتملة بالكامل؛ التراجع عن إجراءات سابقة يتطلب صلاحية مدير النظام.',
                'http_status' => 403,
            ];
        }

        // Rule 8 & 9: Non-admin can only undo their own actions; Admin can undo any eligible action
        if (! $isAdmin && (int) $activity->user_id !== (int) $actor->id) {
            return [
                'can_undo' => false,
                'reason' => 'غير مصرح لك بالتراجع عن إجراء قام به موظف آخر.',
                'http_status' => 403,
            ];
        }

        return ['can_undo' => true, 'reason' => null, 'http_status' => 200];
    }

    /**
     * Perform a safe, transactional rollback of an eligible production activity.
     * Preserves the original audit record and appends a new rollback audit event.
     * Never calls Vimeo deletion APIs.
     *
     * @return array{ok: bool, status: int, message: string, production?: LectureProduction, rollback_activity?: LectureProductionActivity}
     */
    public function undoActivity(
        LectureProduction $production,
        LectureProductionActivity $activity,
        User $actor,
        ?string $reason = null
    ): array {
        return DB::transaction(function () use ($production, $activity, $actor, $reason) {
            $lockedProduction = LectureProduction::whereKey($production->id)->lockForUpdate()->firstOrFail();
            $lockedActivity = LectureProductionActivity::whereKey($activity->id)->lockForUpdate()->firstOrFail();

            $check = $this->evaluateUndoEligibility($lockedProduction, $lockedActivity, $actor);
            if (! $check['can_undo']) {
                return [
                    'ok' => false,
                    'status' => $check['http_status'],
                    'message' => (string) $check['reason'],
                ];
            }

            $beforeRollback = $this->captureStateSnapshot($lockedProduction);
            $prev = $lockedActivity->previous_values;

            $lockedProduction->status = (string) ($prev['status'] ?? LectureProduction::STATUS_PENDING);
            $lockedProduction->assigned_to_user_id = $prev['assigned_to_user_id'] ?? null;
            $lockedProduction->assigned_shift_id = $prev['assigned_shift_id'] ?? null;
            $lockedProduction->production_started_at = $prev['production_started_at'] ?? null;
            $lockedProduction->uploaded_by_user_id = $prev['uploaded_by_user_id'] ?? null;
            $lockedProduction->vimeo_url = $prev['vimeo_url'] ?? null;
            $lockedProduction->vimeo_video_id = $prev['vimeo_video_id'] ?? null;
            $lockedProduction->uploaded_at = $prev['uploaded_at'] ?? null;
            $lockedProduction->completed_by_user_id = $prev['completed_by_user_id'] ?? null;
            $lockedProduction->completed_at = $prev['completed_at'] ?? null;
            $lockedProduction->production_notes = $prev['production_notes'] ?? null;
            $lockedProduction->save();

            $trimmedReason = $reason !== null && trim($reason) !== ''
                ? trim($reason)
                : 'تراجع يدوي عن إجراء سابق.';

            // Mark original audit log as reversed (NEVER physically delete!)
            $lockedActivity->reversed_at = now();
            $lockedActivity->reversed_by_user_id = $actor->id;
            $lockedActivity->reversal_reason = $trimmedReason;
            $lockedActivity->save();

            $afterRollback = $this->captureStateSnapshot($lockedProduction);

            $rollbackActivity = $this->logActivity(
                production: $lockedProduction,
                user: $actor,
                shiftId: $actor->assigned_shift_id ?? $lockedProduction->assigned_shift_id,
                action: LectureProductionActivity::ACTION_ROLLBACK,
                fromStatus: $beforeRollback['status'],
                toStatus: $afterRollback['status'],
                assignedFromUserId: $beforeRollback['assigned_to_user_id'],
                assignedToUserId: $afterRollback['assigned_to_user_id'],
                vimeoUrl: $afterRollback['vimeo_url'],
                notes: "تراجع عن: ".LectureProductionActivity::arabicActionLabel($lockedActivity->action)." – {$trimmedReason}",
                previousValues: $beforeRollback,
                newValues: $afterRollback,
                reversedActivityId: $lockedActivity->id
            );

            $lockedProduction->load([
                'lecture', 'sourceShift', 'assignedShift', 'submittedBy', 'assignedTo', 'uploadedBy', 'completedBy',
            ]);

            return [
                'ok' => true,
                'status' => 200,
                'message' => 'تم التراجع عن الإجراء واستعادة الحالة السابقة بنجاح مع حفظ سجل التدقيق.',
                'production' => $lockedProduction,
                'rollback_activity' => $rollbackActivity,
            ];
        });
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

        // Scope handover summary to the selected operational date (matching operational_date OR lecture_date)
        if ($operationalDate !== null) {
            $query->where(function ($q) use ($operationalDate) {
                $q->whereDate('operational_date', $operationalDate)
                    ->orWhereHas('lecture', fn ($lq) => $lq->whereDate('lecture_date', $operationalDate));
            });
        }

        $items = $query->orderBy('operational_date')->orderBy('id')->get();

        $pending = $items->where('status', LectureProduction::STATUS_PENDING)->count();
        $inProgress = $items->where('status', LectureProduction::STATUS_IN_PROGRESS)->count();
        $processing = $items->where('status', LectureProduction::STATUS_PROCESSING)->count();
        $editing = $items->where('status', LectureProduction::STATUS_EDITING)->count();
        $uploadedToVimeo = $items->where('status', LectureProduction::STATUS_UPLOADED_TO_VIMEO)->count();
        $needsAttention = $items->where('status', LectureProduction::STATUS_NEEDS_ATTENTION)->count();
        $completed = $items->where('status', LectureProduction::STATUS_COMPLETED)->count();
        $assigned = $items->whereNotNull('assigned_to_user_id')->count();

        $targetDate = $operationalDate ?? now()->toDateString();
        $newMxcImportsCount = Lecture::where(function ($q) use ($targetDate) {
            $q->whereDate('operational_date', $targetDate)
                ->orWhereDate('lecture_date', $targetDate);
        })->count();
        $zoomAssignments = LectureZoomAssignment::where(function ($q) use ($targetDate) {
            $q->whereDate('operational_date', $targetDate)
                ->orWhereDate('lecture_date', $targetDate);
        })
            ->whereIn('status', LectureZoomAssignment::ACTIVE_OCCUPYING_STATUSES)
            ->get();
        $zoomCreatedCount = $zoomAssignments->count();
        $zoomSentCount = $zoomAssignments->where('link_sent_to_instructor', true)->count();
        $zoomNotSentCount = $zoomCreatedCount - $zoomSentCount;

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
            'total_processing' => $processing,
            'total_editing' => $editing,
            'total_needs_attention' => $needsAttention,
            'total_unfinished' => count($unfinishedItems),
            'new_mxc_imports_count' => $newMxcImportsCount,
            'zoom_created_count' => $zoomCreatedCount,
            'zoom_sent_count' => $zoomSentCount,
            'zoom_not_sent_count' => $zoomNotSentCount,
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
            'assignedTo:id,name,assigned_shift_id',
            'uploadedBy:id,name,assigned_shift_id',
            'submittedBy:id,name',
        ])
            ->orderBy('operational_date')
            ->orderBy('id')
            ->get();

        // Fetch ONLY unreported, un-reversed Vimeo upload activity events (deduplicated by lecture_id + activity_id)
        $unreportedUploadActivities = LectureProductionActivity::with([
            'production.lecture',
            'production.assignedTo:id,name,assigned_shift_id',
            'production.uploadedBy:id,name,assigned_shift_id',
            'user:id,name,assigned_shift_id',
        ])
            ->where(function ($q) {
                $q->where('action', LectureProductionActivity::ACTION_UPLOADED_VIMEO)
                    ->orWhere('to_status', LectureProduction::STATUS_UPLOADED_TO_VIMEO);
            })
            ->whereNull('reversed_at')
            ->whereNull('reported_in_shift_report_id')
            ->orderBy('id')
            ->get();

        if ($isNightShift) {
            // 1. Submitted to production queue from MXC for this operational date
            $submittedToday = $allRelevant
                ->filter(fn (LectureProduction $p) => $p->operational_date?->format('Y-m-d') === $reportDate)
                ->map(fn (LectureProduction $p) => $this->formatForReport($p))
                ->values()
                ->all();

            // 2. Remaining unfinished lectures ONLY (strictly excludes uploaded_to_vimeo and completed!)
            $remainingUnfinished = $allRelevant
                ->filter(fn (LectureProduction $p) => in_array($p->status, LectureProduction::UNFINISHED_STATUSES, true))
                ->map(fn (LectureProduction $p) => $this->formatForReport($p))
                ->values()
                ->all();

            // 3. Actively worked on by Overnight Shift (processing / editing / in_progress / needs_attention — NOT uploaded to Vimeo)
            $nightWorkedOn = $allRelevant
                ->filter(function (LectureProduction $p) use ($shift) {
                    if (! in_array($p->status, array_merge(LectureProduction::ACTIVE_WORK_STATUSES, [LectureProduction::STATUS_NEEDS_ATTENTION]), true)) {
                        return false;
                    }

                    return (int) $p->assigned_shift_id === (int) $shift->id
                        || (int) ($p->assignedTo?->assigned_shift_id ?? 0) === (int) $shift->id;
                })
                ->map(fn (LectureProduction $p) => $this->formatForReport($p))
                ->values()
                ->all();

            // 4. Newly uploaded Vimeo events by Night Shift that have NOT already been reported
            $nightUploadEvents = $unreportedUploadActivities
                ->filter(function (LectureProductionActivity $act) use ($shift) {
                    $p = $act->production;
                    if (! $p || ! in_array($p->status, [LectureProduction::STATUS_UPLOADED_TO_VIMEO, LectureProduction::STATUS_COMPLETED], true)) {
                        return false;
                    }
                    $byNightShift = (int) ($act->shift_id ?? 0) === (int) $shift->id
                        || (int) ($act->user?->assigned_shift_id ?? 0) === (int) $shift->id
                        || (int) ($p->uploadedBy?->assigned_shift_id ?? 0) === (int) $shift->id;

                    return $byNightShift;
                })
                ->values();

            return [
                'shift_type' => 'night',
                'submitted_to_production' => $submittedToday,
                'worked_on' => $nightWorkedOn,
                'remaining_from_previous' => $remainingUnfinished,
                'completed_uploads' => $nightUploadEvents->map(fn (LectureProductionActivity $a) => $this->formatActivityForReport($a))->all(),
                'reportable_activity_ids' => $nightUploadEvents->pluck('id')->all(),
            ];
        }

        // Evening Shift Report (scoped to $reportDate by operational_date OR lecture_date so today's lectures always appear while yesterday's never leak in)
        $eveningDayItems = $allRelevant
            ->filter(fn (LectureProduction $p) => $p->operational_date?->format('Y-m-d') === $reportDate
                || $p->lecture?->lecture_date?->format('Y-m-d') === $reportDate)
            ->values();

        $eveningUploadEvents = $unreportedUploadActivities
            ->filter(function (LectureProductionActivity $act) use ($shift, $reportDate) {
                $p = $act->production;
                if (! $p || ! in_array($p->status, [LectureProduction::STATUS_UPLOADED_TO_VIMEO, LectureProduction::STATUS_COMPLETED], true)) {
                    return false;
                }
                if ($p->operational_date?->format('Y-m-d') !== $reportDate
                    && $p->lecture?->lecture_date?->format('Y-m-d') !== $reportDate
                    && $act->created_at?->format('Y-m-d') !== $reportDate) {
                    return false;
                }
                $byEvening = (int) ($act->shift_id ?? 0) === (int) $shift->id
                    || (int) ($act->user?->assigned_shift_id ?? 0) === (int) $shift->id
                    || (int) ($p->uploadedBy?->assigned_shift_id ?? 0) === (int) $shift->id;

                return $byEvening;
            })
            ->values();

        // STRICT ACTIVITY-BASED RULE:
        // "المحاضرات التي تم العمل عليها" includes ONLY lectures actively in processing/editing/in_progress/needs_attention
        // worked on by Evening Shift on this operational date. It NEVER duplicates lectures already uploaded to Vimeo or completed,
        // and NEVER includes untouched pending lectures or yesterday's lectures.
        $workedOn = $eveningDayItems
            ->filter(function (LectureProduction $p) use ($shift) {
                if (! in_array($p->status, array_merge(LectureProduction::ACTIVE_WORK_STATUSES, [LectureProduction::STATUS_NEEDS_ATTENTION]), true)) {
                    return false;
                }
                if ($p->assigned_to_user_id === null) {
                    return false;
                }

                return (int) $p->assigned_shift_id === (int) $shift->id
                    || (int) ($p->assignedTo?->assigned_shift_id ?? 0) === (int) $shift->id;
            })
            ->map(fn (LectureProduction $p) => $this->formatForReport($p))
            ->values()
            ->all();

        // Remaining for next shift: strictly unfinished for this operational date (excludes uploaded_to_vimeo, completed, and prior days!)
        $remainingForNextShift = $eveningDayItems
            ->filter(fn (LectureProduction $p) => in_array($p->status, LectureProduction::UNFINISHED_STATUSES, true))
            ->map(fn (LectureProduction $p) => $this->formatForReport($p))
            ->values()
            ->all();

        return [
            'shift_type' => 'evening',
            'worked_on' => $workedOn,
            'uploaded_to_vimeo' => $eveningUploadEvents->map(fn (LectureProductionActivity $a) => $this->formatActivityForReport($a))->all(),
            'remaining_for_next_shift' => $remainingForNextShift,
            'reportable_activity_ids' => $eveningUploadEvents->pluck('id')->all(),
        ];
    }

    private function formatActivityForReport(LectureProductionActivity $act): array
    {
        $p = $act->production;

        return [
            'activity_id' => $act->id,
            'production_id' => $p->id,
            'lecture_id' => $p->lecture_id,
            'course_title' => $p->lecture?->displayCourseTitle() ?? '—',
            'lecture_number' => $p->lecture?->lecture_number ?? '',
            'instructor_name' => $p->lecture?->instructor_name ?? '',
            'status' => $p->status,
            'status_label' => LectureProduction::arabicStatusLabel($p->status),
            'employee_name' => $act->user?->name ?? $p->uploadedBy?->name ?? 'غير معيّن',
            'vimeo_url' => $act->vimeo_url ?? $p->vimeo_url ?? '',
            'operational_date' => $p->operational_date?->format('Y-m-d') ?? '',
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
