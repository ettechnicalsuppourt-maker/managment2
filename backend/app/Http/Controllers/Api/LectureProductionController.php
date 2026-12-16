<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Lecture;
use App\Models\LectureProduction;
use App\Models\LectureProductionActivity;
use App\Models\Shift;
use App\Models\ShiftHandover;
use App\Services\OperationalDateService;
use App\Services\Production\LectureProductionService;
use App\Services\ShiftLockService;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class LectureProductionController extends Controller
{
    public function __construct(
        private readonly LectureProductionService $productionService,
        private readonly OperationalDateService $operationalDateService,
        private readonly ShiftLockService $shiftLockService
    ) {}

    /**
     * Shared Lecture Production Queue (accessible to Admin, Night Shift, and Evening Shift).
     */
    public function index(Request $request): JsonResponse
    {
        [$shift, $error] = $this->resolveAuthorizedProductionShift($request);
        if ($error !== null) {
            return $error;
        }

        $filterDate = null;
        if ($date = $request->query('operational_date')) {
            if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
                $filterDate = $date;
            }
        }

        // Auto-sync any confirmed imported lectures matching this date (or all dates if unfiltered)
        // that were saved without explicitly clicking "Submit to Production Queue" so Evening Shift
        // can always see and produce them.
        $missingLecturesQuery = Lecture::with(['importedBy', 'shift'])->doesntHave('production');
        if ($filterDate !== null) {
            $missingLecturesQuery->where(function ($q) use ($filterDate) {
                $q->whereDate('operational_date', $filterDate)
                    ->orWhereDate('lecture_date', $filterDate);
            });
        }
        $missingLectures = $missingLecturesQuery->orderBy('id')->get();
        if ($missingLectures->isNotEmpty()) {
            $actor = $request->user();
            DB::transaction(function () use ($missingLectures, $actor) {
                foreach ($missingLectures as $lecture) {
                    $this->productionService->submitLectureToQueue(
                        $lecture,
                        $lecture->importedBy ?? $actor,
                        $lecture->shift
                    );
                }
            });
        }

        $query = LectureProduction::with([
            'lecture',
            'sourceShift:id,name,code',
            'assignedShift:id,name,code',
            'submittedBy:id,name,username',
            'assignedTo:id,name,username',
            'uploadedBy:id,name,username',
            'completedBy:id,name,username',
        ]);

        if ($status = $request->query('status')) {
            if ($status === 'unfinished') {
                $query->whereIn('status', LectureProduction::UNFINISHED_STATUSES);
            } elseif (in_array($status, LectureProduction::ALL_STATUSES, true)) {
                $query->where('status', $status);
            }
        }

        if ($filterDate !== null) {
            $query->where(function ($q) use ($filterDate) {
                $q->whereDate('operational_date', $filterDate)
                    ->orWhereHas('lecture', fn ($lq) => $lq->whereDate('lecture_date', $filterDate));
            });
        }

        if ($assignedTo = $request->query('assigned_to_user_id')) {
            $query->where('assigned_to_user_id', (int) $assignedTo);
        }

        if ($search = trim((string) $request->query('search', ''))) {
            $query->whereHas('lecture', function ($q) use ($search) {
                $q->where('course_name', 'like', "%{$search}%")
                    ->orWhere('course_identifier', 'like', "%{$search}%")
                    ->orWhere('instructor_name', 'like', "%{$search}%")
                    ->orWhere('lecture_number', 'like', "%{$search}%");
            });
        }

        $items = $query
            ->orderByRaw("CASE status WHEN 'needs_attention' THEN 1 WHEN 'editing' THEN 2 WHEN 'processing' THEN 3 WHEN 'in_progress' THEN 4 WHEN 'pending' THEN 5 WHEN 'uploaded_to_vimeo' THEN 6 WHEN 'completed' THEN 7 ELSE 8 END")
            ->orderByDesc('operational_date')
            ->orderBy('id')
            ->get();

        // Compute queue counters scoped to the selected date (matching operational_date OR lecture_date)
        $countsQuery = LectureProduction::select(['id', 'status', 'assigned_to_user_id', 'submitted_at']);
        if ($filterDate !== null) {
            $countsQuery->where(function ($q) use ($filterDate) {
                $q->whereDate('operational_date', $filterDate)
                    ->orWhereHas('lecture', fn ($lq) => $lq->whereDate('lecture_date', $filterDate));
            });
        }
        $allItems = $countsQuery->get();
        $counts = [
            'total' => $allItems->count(),
            'pending' => $allItems->where('status', LectureProduction::STATUS_PENDING)->count(),
            'in_progress' => $allItems->where('status', LectureProduction::STATUS_IN_PROGRESS)->count(),
            'processing' => $allItems->where('status', LectureProduction::STATUS_PROCESSING)->count(),
            'editing' => $allItems->where('status', LectureProduction::STATUS_EDITING)->count(),
            'uploaded_to_vimeo' => $allItems->where('status', LectureProduction::STATUS_UPLOADED_TO_VIMEO)->count(),
            'needs_attention' => $allItems->where('status', LectureProduction::STATUS_NEEDS_ATTENTION)->count(),
            'completed' => $allItems->where('status', LectureProduction::STATUS_COMPLETED)->count(),
            'unfinished' => $allItems->whereIn('status', LectureProduction::UNFINISHED_STATUSES)->count(),
            'delayed' => $allItems->filter(fn ($p) => in_array($p->status, LectureProduction::UNFINISHED_STATUSES, true) && $p->submitted_at && $p->submitted_at->lt(now()->subHours(12)))->count(),
        ];

        // Report unfinished lectures sitting on OTHER dates so Evening/Night shifts can view them in 1 click
        $otherDatesUnfinishedCount = 0;
        $otherUnfinishedDates = [];
        if ($filterDate !== null) {
            $otherUnfinishedProds = LectureProduction::with('lecture:id,lecture_date')
                ->whereIn('status', LectureProduction::UNFINISHED_STATUSES)
                ->whereDate('operational_date', '!=', $filterDate)
                ->whereDoesntHave('lecture', fn ($lq) => $lq->whereDate('lecture_date', $filterDate))
                ->get(['id', 'lecture_id', 'operational_date']);

            $otherUnsubmittedLectures = Lecture::doesntHave('production')
                ->whereDate('operational_date', '!=', $filterDate)
                ->where(function ($q) use ($filterDate) {
                    $q->whereNull('lecture_date')
                        ->orWhereDate('lecture_date', '!=', $filterDate);
                })
                ->get(['id', 'operational_date', 'lecture_date']);

            $otherDatesUnfinishedCount = $otherUnfinishedProds->count() + $otherUnsubmittedLectures->count();
            $otherUnfinishedDates = $otherUnfinishedProds->toBase()
                ->map(fn ($p) => $p->lecture?->lecture_date?->format('Y-m-d') ?: $p->operational_date?->format('Y-m-d'))
                ->merge($otherUnsubmittedLectures->toBase()->map(fn ($l) => $l->lecture_date?->format('Y-m-d') ?: $l->operational_date?->format('Y-m-d')))
                ->filter()
                ->unique()
                ->sortDesc()
                ->values()
                ->all();
        }

        $previousHandoverQuery = ShiftHandover::with(['shift:id,name,code', 'user:id,name']);
        if ($filterDate !== null) {
            $earliestHandoverDate = ($shift && $shift->code === 'evening')
                ? $filterDate
                : Carbon::parse($filterDate)->subDay()->toDateString();
            $previousHandoverQuery
                ->whereDate('operational_date', '>=', $earliestHandoverDate)
                ->whereDate('operational_date', '<=', $filterDate);
        }
        $previousHandover = $previousHandoverQuery
            ->orderByDesc('operational_date')
            ->orderByDesc('handed_over_at')
            ->orderByDesc('id')
            ->first();

        return response()->json([
            'shift' => $shift ? [
                'id' => $shift->id,
                'name' => $shift->name,
                'code' => $shift->code,
                'is_overnight' => $shift->is_overnight,
            ] : null,
            'counts' => $counts,
            'items' => $items->map(fn (LectureProduction $p) => $this->productionService->serializeProduction($p))->values(),
            'previous_handover' => $this->productionService->serializeHandover($previousHandover),
            'other_dates_unfinished_count' => $otherDatesUnfinishedCount,
            'other_unfinished_dates' => $otherUnfinishedDates,
        ]);
    }

    /**
     * Night Shift (or Admin): Submit already-imported confirmed lectures to the shared production queue.
     */
    public function submit(Request $request): JsonResponse
    {
        [$shift, $error] = $this->resolveAuthorizedProductionShift($request, nightOnly: true);
        if ($error !== null) {
            return $error;
        }

        $validated = $request->validate([
            'lecture_ids' => ['required', 'array', 'min:1'],
            'lecture_ids.*' => ['integer', 'exists:lectures,id'],
        ]);

        $user = $request->user();
        $lectures = Lecture::whereIn('id', $validated['lecture_ids'])->orderBy('id')->get();

        $requestedLockDate = $this->resolveProductionLockDate($request, $shift, $lectures->first()?->operational_date?->format('Y-m-d'));
        if ($lockError = $this->shiftLockService->lockErrorResponse($user, $shift, $requestedLockDate)) {
            return $lockError;
        }

        $createdCount = 0;
        $duplicateCount = 0;
        $items = [];

        DB::transaction(function () use ($lectures, $user, $shift, &$createdCount, &$duplicateCount, &$items) {
            foreach ($lectures as $lecture) {
                $res = $this->productionService->submitLectureToQueue($lecture, $user, $shift);
                if ($res['created']) {
                    $createdCount++;
                } else {
                    $duplicateCount++;
                }
                $p = $res['production']->load([
                    'lecture', 'sourceShift', 'assignedShift', 'submittedBy', 'assignedTo', 'uploadedBy', 'completedBy',
                ]);
                $items[] = $this->productionService->serializeProduction($p);
            }
        });

        return response()->json([
            'message' => $createdCount > 0
                ? "تم إرسال {$createdCount} محاضرة إلى قائمة الإنتاج بنجاح."
                : 'جميع المحاضرات المحددة موجودة مسبقاً في قائمة الإنتاج.',
            'submitted_count' => $createdCount,
            'duplicate_count' => $duplicateCount,
            'items' => $items,
        ], 201);
    }

    /**
     * Claim / Assign to Me / Start Production on one or more lectures with conflict protection.
     */
    public function claim(Request $request): JsonResponse
    {
        [$shift, $error] = $this->resolveAuthorizedProductionShift($request);
        if ($error !== null) {
            return $error;
        }

        $validated = $request->validate([
            'production_ids' => ['required', 'array', 'min:1'],
            'production_ids.*' => ['integer', 'exists:lecture_production,id'],
            'force_reassign' => ['sometimes', 'boolean'],
        ]);

        $user = $request->user();
        $isAdmin = $user->isAdmin();
        $forceReassign = $isAdmin && (bool) ($validated['force_reassign'] ?? false);

        if (! $isAdmin) {
            $explicitDate = $this->extractExplicitDate($request);
            if ($explicitDate !== null) {
                if ($lockError = $this->shiftLockService->lockErrorResponse($user, $shift, $explicitDate)) {
                    return $lockError;
                }
            } else {
                $targetDates = LectureProduction::whereIn('id', $validated['production_ids'])
                    ->pluck('operational_date')
                    ->map(fn ($d) => $d?->format('Y-m-d'))
                    ->filter()
                    ->unique();
                foreach ($targetDates as $targetDate) {
                    if ($lockError = $this->shiftLockService->lockErrorResponse($user, $shift, $targetDate)) {
                        return $lockError;
                    }
                }
            }
        }

        $claimed = [];
        $conflicts = [];

        DB::transaction(function () use (
            $validated,
            $user,
            $shift,
            $isAdmin,
            $forceReassign,
            &$claimed,
            &$conflicts
        ) {
            $records = LectureProduction::whereIn('id', $validated['production_ids'])
                ->lockForUpdate()
                ->with(['lecture', 'assignedTo:id,name,assigned_shift_id', 'assignedShift:id,name,code'])
                ->get();

            foreach ($records as $record) {
                if (in_array($record->status, [LectureProduction::STATUS_COMPLETED], true) && ! $isAdmin) {
                    $conflicts[] = [
                        'production_id' => $record->id,
                        'course_title' => $record->lecture?->displayCourseTitle() ?? '',
                        'reason' => 'المحاضرة مكتملة بالفعل.',
                        'assigned_to_name' => $record->assignedTo?->name,
                    ];
                    continue;
                }

                // Prevent two employees from claiming the same lecture concurrently unless Admin override
                // OR an incoming different shift (e.g. Next Night Shift) is continuing unfinished work from a previous shift.
                $isAssignedToOther = $record->assigned_to_user_id !== null
                    && (int) $record->assigned_to_user_id !== (int) $user->id;

                $isNextShiftContinuation = $isAssignedToOther
                    && in_array($record->status, LectureProduction::UNFINISHED_STATUSES, true)
                    && $shift !== null
                    && $record->assigned_shift_id !== null
                    && (int) $record->assigned_shift_id !== (int) $shift->id;

                if ($isAssignedToOther && ! $forceReassign && ! $isNextShiftContinuation) {
                    $conflicts[] = [
                        'production_id' => $record->id,
                        'course_title' => $record->lecture?->displayCourseTitle() ?? '',
                        'reason' => "يعمل عليها حالياً: {$record->assignedTo?->name}",
                        'assigned_to_name' => $record->assignedTo?->name,
                    ];
                    continue;
                }

                $beforeSnapshot = $this->productionService->captureStateSnapshot($record);
                $fromStatus = $record->status;
                $fromUserId = $record->assigned_to_user_id;

                $record->assigned_to_user_id = $user->id;
                $record->assigned_shift_id = $shift?->id ?? $user->assigned_shift_id;
                $record->status = LectureProduction::STATUS_IN_PROGRESS;
                if ($record->production_started_at === null) {
                    $record->production_started_at = now();
                }
                $record->save();
                $afterSnapshot = $this->productionService->captureStateSnapshot($record);

                $action = $isNextShiftContinuation
                    ? 'continued_by_next_shift'
                    : ($forceReassign ? 'admin_reassigned' : 'started_production');

                $this->productionService->logActivity(
                    production: $record,
                    user: $user,
                    shiftId: $shift?->id ?? $user->assigned_shift_id,
                    action: $action,
                    fromStatus: $fromStatus,
                    toStatus: $record->status,
                    assignedFromUserId: $fromUserId,
                    assignedToUserId: $user->id,
                    notes: $isNextShiftContinuation
                        ? "استكمال العمل من الشيفت التالي بواسطة {$user->name}"
                        : "بدء الإنتاج وتخصيص المحاضرة إلى {$user->name}",
                    previousValues: $beforeSnapshot,
                    newValues: $afterSnapshot
                );

                $record->load([
                    'lecture', 'sourceShift', 'assignedShift', 'submittedBy', 'assignedTo', 'uploadedBy', 'completedBy',
                ]);
                $claimed[] = $this->productionService->serializeProduction($record);
            }
        });

        if (count($claimed) === 0 && count($conflicts) > 0) {
            return response()->json([
                'message' => 'تعذر تخصيص المحاضرات المحددة لوجود تعارض مع موظف آخر يعمل عليها حالياً.',
                'claimed' => [],
                'conflicts' => $conflicts,
            ], 409);
        }

        return response()->json([
            'message' => count($conflicts) > 0
                ? 'تم تخصيص جزء من المحاضرات، بينما توجد محاضرات مخصصة لموظف آخر.'
                : 'تم بدء العمل وتخصيص المحاضرات المحددة بنجاح.',
            'claimed' => $claimed,
            'conflicts' => $conflicts,
        ]);
    }

    /**
     * Record a validated Vimeo URL and mark lecture as uploaded_to_vimeo.
     */
    public function markUploadedToVimeo(Request $request, LectureProduction $production): JsonResponse
    {
        [$shift, $error] = $this->resolveAuthorizedProductionShift($request);
        if ($error !== null) {
            return $error;
        }

        $lockDate = $this->resolveProductionLockDate($request, $shift, $production->operational_date?->format('Y-m-d'));
        if ($lockError = $this->shiftLockService->lockErrorResponse($request->user(), $shift, $lockDate)) {
            return $lockError;
        }

        $validated = $request->validate([
            'vimeo_url' => ['nullable', 'string', 'max:500'],
            'vimeo_video_id' => ['nullable', 'string', 'max:64'],
            'production_notes' => ['nullable', 'string', 'max:2000'],
        ]);

        $rawUrl = isset($validated['vimeo_url']) ? trim((string) $validated['vimeo_url']) : '';
        $vimeoCheck = ['valid' => true, 'video_id' => null];
        if ($rawUrl !== '') {
            $vimeoCheck = LectureProduction::validateVimeoUrl($rawUrl);
            if (! $vimeoCheck['valid']) {
                return response()->json([
                    'message' => 'يرجى إدخال رابط Vimeo صحيح (مثل https://vimeo.com/123456789) أو تركه فارغاً.',
                    'errors' => ['vimeo_url' => ['الرابط يجب أن يكون رابط فيديو صالح على منصة Vimeo.']],
                ], 422);
            }
        }

        $user = $request->user();
        $isAdmin = $user->isAdmin();

        $conflictError = null;

        DB::transaction(function () use (
            $production,
            $validated,
            $rawUrl,
            $vimeoCheck,
            $user,
            $shift,
            $isAdmin,
            &$conflictError
        ) {
            $locked = LectureProduction::whereKey($production->id)->lockForUpdate()->firstOrFail();

            $isAssignedToSameShiftPeer = $locked->assigned_to_user_id !== null
                && (int) $locked->assigned_to_user_id !== (int) $user->id
                && ! $isAdmin
                && ($shift === null || (int) $locked->assigned_shift_id === (int) $shift->id);

            if ($isAssignedToSameShiftPeer) {
                $assigneeName = $locked->assignedTo?->name ?? 'موظف آخر';
                $conflictError = "هذه المحاضرة مخصصة حالياً للموظف: {$assigneeName}.";

                return;
            }

            $beforeSnapshot = $this->productionService->captureStateSnapshot($locked);
            $fromStatus = $locked->status;
            $fromUserId = $locked->assigned_to_user_id;

            if ($locked->assigned_to_user_id === null || ($shift !== null && (int) $locked->assigned_shift_id !== (int) $shift->id)) {
                $locked->assigned_to_user_id = $user->id;
                $locked->assigned_shift_id = $shift?->id ?? $user->assigned_shift_id;
            }
            if ($locked->production_started_at === null) {
                $locked->production_started_at = now();
            }

            $locked->vimeo_url = $rawUrl !== '' ? $rawUrl : $locked->vimeo_url;
            $locked->vimeo_video_id = ! empty($validated['vimeo_video_id'])
                ? trim((string) $validated['vimeo_video_id'])
                : ($vimeoCheck['video_id'] ?? $locked->vimeo_video_id);
            $locked->uploaded_by_user_id = $user->id;
            $locked->uploaded_at = now();
            $locked->status = LectureProduction::STATUS_UPLOADED_TO_VIMEO;
            if (array_key_exists('production_notes', $validated)) {
                $locked->production_notes = $validated['production_notes'] !== null
                    ? trim((string) $validated['production_notes'])
                    : null;
            }
            $locked->save();
            $afterSnapshot = $this->productionService->captureStateSnapshot($locked);

            $this->productionService->logActivity(
                production: $locked,
                user: $user,
                shiftId: $shift?->id ?? $user->assigned_shift_id,
                action: 'uploaded_to_vimeo',
                fromStatus: $fromStatus,
                toStatus: LectureProduction::STATUS_UPLOADED_TO_VIMEO,
                assignedFromUserId: $fromUserId,
                assignedToUserId: $locked->assigned_to_user_id,
                vimeoUrl: $locked->vimeo_url,
                notes: $locked->production_notes,
                previousValues: $beforeSnapshot,
                newValues: $afterSnapshot
            );
        });

        if ($conflictError !== null) {
            return response()->json(['message' => $conflictError], 409);
        }

        $production->refresh()->load([
            'lecture', 'sourceShift', 'assignedShift', 'submittedBy', 'assignedTo', 'uploadedBy', 'completedBy',
        ]);

        return response()->json([
            'message' => 'تم تحديث حالة المحاضرة إلى «تم الرفع على Vimeo» بنجاح.',
            'item' => $this->productionService->serializeProduction($production),
        ]);
    }

    /**
     * Update production status (pending, in_progress, needs_attention, completed) and/or notes.
     */
    public function updateStatus(Request $request, LectureProduction $production): JsonResponse
    {
        [$shift, $error] = $this->resolveAuthorizedProductionShift($request);
        if ($error !== null) {
            return $error;
        }

        $lockDate = $this->resolveProductionLockDate($request, $shift, $production->operational_date?->format('Y-m-d'));
        if ($lockError = $this->shiftLockService->lockErrorResponse($request->user(), $shift, $lockDate)) {
            return $lockError;
        }

        $validated = $request->validate([
            'status' => ['required', 'in:pending,in_progress,processing,editing,uploaded_to_vimeo,needs_attention,completed'],
            'vimeo_url' => ['nullable', 'string', 'max:500'],
            'production_notes' => ['nullable', 'string', 'max:2000'],
        ]);

        if (! empty($validated['vimeo_url'])) {
            $vimeoCheck = LectureProduction::validateVimeoUrl($validated['vimeo_url']);
            if (! $vimeoCheck['valid']) {
                return response()->json([
                    'message' => 'يرجى إدخال رابط Vimeo صحيح.',
                ], 422);
            }
        }

        $user = $request->user();
        $isAdmin = $user->isAdmin();
        $conflictError = null;

        DB::transaction(function () use ($production, $validated, $user, $shift, $isAdmin, &$conflictError) {
            $locked = LectureProduction::whereKey($production->id)->lockForUpdate()->firstOrFail();

            $isAssignedToSameShiftPeer = $locked->assigned_to_user_id !== null
                && (int) $locked->assigned_to_user_id !== (int) $user->id
                && ! $isAdmin
                && ($shift === null || (int) $locked->assigned_shift_id === (int) $shift->id);

            if ($isAssignedToSameShiftPeer) {
                $conflictError = 'لا يمكنك تعديل حالة محاضرة مخصصة لموظف آخر في نفس الشيفت.';

                return;
            }

            $beforeSnapshot = $this->productionService->captureStateSnapshot($locked);
            $fromStatus = $locked->status;
            $newStatus = $validated['status'];

            if (! empty($validated['vimeo_url'])) {
                $vimeoCheck = LectureProduction::validateVimeoUrl($validated['vimeo_url']);
                $locked->vimeo_url = trim($validated['vimeo_url']);
                $locked->vimeo_video_id = $vimeoCheck['video_id'];
                if ($locked->uploaded_by_user_id === null) {
                    $locked->uploaded_by_user_id = $user->id;
                    $locked->uploaded_at = now();
                }
            }

            if (array_key_exists('production_notes', $validated)) {
                $locked->production_notes = $validated['production_notes'] !== null
                    ? trim((string) $validated['production_notes'])
                    : null;
            }

            $locked->status = $newStatus;

            if (in_array($newStatus, LectureProduction::ACTIVE_WORK_STATUSES, true)) {
                $locked->assigned_to_user_id = $user->id;
                $locked->assigned_shift_id = $shift?->id ?? $user->assigned_shift_id;
                if ($locked->production_started_at === null) {
                    $locked->production_started_at = now();
                }
            } elseif ($newStatus === LectureProduction::STATUS_UPLOADED_TO_VIMEO) {
                $locked->uploaded_by_user_id = $user->id;
                $locked->uploaded_at = now();
                if ($locked->assigned_to_user_id === null) {
                    $locked->assigned_to_user_id = $user->id;
                    $locked->assigned_shift_id = $shift?->id ?? $user->assigned_shift_id;
                }
            } elseif ($newStatus === LectureProduction::STATUS_COMPLETED) {
                $locked->completed_by_user_id = $user->id;
                $locked->completed_at = now();
                if ($locked->assigned_to_user_id === null) {
                    $locked->assigned_to_user_id = $user->id;
                    $locked->assigned_shift_id = $shift?->id ?? $user->assigned_shift_id;
                }
            } elseif ($newStatus === LectureProduction::STATUS_PENDING && $isAdmin) {
                $locked->assigned_to_user_id = null;
                $locked->assigned_shift_id = null;
            }

            if ($newStatus !== LectureProduction::STATUS_COMPLETED) {
                $locked->completed_by_user_id = null;
                $locked->completed_at = null;
            }

            $locked->save();
            $afterSnapshot = $this->productionService->captureStateSnapshot($locked);

            $action = match ($newStatus) {
                LectureProduction::STATUS_COMPLETED => LectureProductionActivity::ACTION_COMPLETED,
                LectureProduction::STATUS_UPLOADED_TO_VIMEO => LectureProductionActivity::ACTION_UPLOADED_VIMEO,
                default => LectureProductionActivity::ACTION_STATUS_CHANGED,
            };

            $this->productionService->logActivity(
                production: $locked,
                user: $user,
                shiftId: $shift?->id ?? $user->assigned_shift_id,
                action: $action,
                fromStatus: $fromStatus,
                toStatus: $newStatus,
                assignedToUserId: $locked->assigned_to_user_id,
                vimeoUrl: $locked->vimeo_url,
                notes: $locked->production_notes,
                previousValues: $beforeSnapshot,
                newValues: $afterSnapshot
            );
        });

        if ($conflictError !== null) {
            return response()->json(['message' => $conflictError], 409);
        }

        $production->refresh()->load([
            'lecture', 'sourceShift', 'assignedShift', 'submittedBy', 'assignedTo', 'uploadedBy', 'completedBy',
        ]);

        return response()->json([
            'message' => 'تم تحديث حالة المحاضرة بنجاح.',
            'item' => $this->productionService->serializeProduction($production),
        ]);
    }

    /**
     * Audit log / activity history for a specific production record.
     */
    public function activity(Request $request, LectureProduction $production): JsonResponse
    {
        [$shift, $error] = $this->resolveAuthorizedProductionShift($request);
        if ($error !== null) {
            return $error;
        }

        $actor = $request->user();
        $lockDate = $this->resolveProductionLockDate($request, $shift, $production->operational_date?->format('Y-m-d'));
        $isShiftLocked = ! $actor->isAdmin() && $this->shiftLockService->getActiveLock($shift, $lockDate) !== null;

        $activities = $production->activities()
            ->with([
                'user:id,name,username',
                'shift:id,name,code',
                'assignedFrom:id,name',
                'assignedTo:id,name',
                'reversedBy:id,name',
            ])
            ->get()
            ->map(function (LectureProductionActivity $a) use ($production, $actor, $isShiftLocked) {
                $undoCheck = $isShiftLocked
                    ? ['can_undo' => false, 'reason' => 'تم حفظ تقرير الشيفت وإغلاقه لهذا اليوم ولا يمكن التراجع.']
                    : $this->productionService->evaluateUndoEligibility($production, $a, $actor);

                return [
                    'id' => $a->id,
                    'action' => $a->action,
                    'action_label' => LectureProductionActivity::arabicActionLabel($a->action),
                    'from_status' => $a->from_status,
                    'to_status' => $a->to_status,
                    'previous_values' => $a->previous_values,
                    'new_values' => $a->new_values,
                    'user_id' => $a->user_id,
                    'user_name' => $a->user?->name ?? 'النظام',
                    'shift_name' => $a->shift?->name ?? '',
                    'assigned_from_name' => $a->assignedFrom?->name,
                    'assigned_to_name' => $a->assignedTo?->name,
                    'vimeo_url' => $a->vimeo_url,
                    'notes' => $a->notes,
                    'is_reversed' => $a->reversed_at !== null,
                    'reversed_at' => $a->reversed_at?->toIso8601String(),
                    'reversed_by_name' => $a->reversedBy?->name,
                    'reversal_reason' => $a->reversal_reason,
                    'reversed_activity_id' => $a->reversed_activity_id,
                    'is_reported' => $a->reported_in_shift_report_id !== null,
                    'reported_in_shift_report_id' => $a->reported_in_shift_report_id,
                    'can_undo' => $undoCheck['can_undo'],
                    'undo_blocked_reason' => $undoCheck['reason'],
                    'created_at' => $a->created_at?->toIso8601String(),
                ];
            })
            ->values();

        return response()->json([
            'production_id' => $production->id,
            'activities' => $activities,
        ]);
    }

    /**
     * Undo / Rollback an eligible production activity while preserving the complete audit log.
     */
    public function undoActivity(
        Request $request,
        LectureProduction $production,
        LectureProductionActivity $activity
    ): JsonResponse {
        [$shift, $error] = $this->resolveAuthorizedProductionShift($request);
        if ($error !== null) {
            return $error;
        }

        $lockDate = $this->resolveProductionLockDate($request, $shift, $production->operational_date?->format('Y-m-d'));
        if ($lockError = $this->shiftLockService->lockErrorResponse($request->user(), $shift, $lockDate)) {
            return $lockError;
        }

        $validated = $request->validate([
            'reason' => ['nullable', 'string', 'max:1000'],
        ]);

        $result = $this->productionService->undoActivity(
            production: $production,
            activity: $activity,
            actor: $request->user(),
            reason: $validated['reason'] ?? null
        );

        if (! $result['ok']) {
            return response()->json(['message' => $result['message']], $result['status']);
        }

        return response()->json([
            'message' => $result['message'],
            'item' => $this->productionService->serializeProduction($result['production']),
            'rollback_activity_id' => $result['rollback_activity']->id,
        ]);
    }

    /**
     * Get live Shift Handover summary + latest saved handover from previous shift.
     * Accessible read-only to Morning Shift as well so Morning Shift receives Overnight handover!
     */
    public function handoverShow(Request $request): JsonResponse
    {
        [$shift, $error] = $this->resolveAuthorizedProductionShift($request, allowMorningRead: true);
        if ($error !== null) {
            return $error;
        }

        $dateParam = $request->query('operational_date');
        $operationalDate = ($dateParam && preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateParam))
            ? $dateParam
            : ($shift ? $this->operationalDateService->resolveForShift($shift) : now()->toDateString());

        $liveSummary = $this->productionService->buildHandoverSummary($operationalDate);

        $earliestHandoverDate = ($shift && $shift->code === 'evening')
            ? $operationalDate
            : Carbon::parse($operationalDate)->subDay()->toDateString();

        $latestHandover = ShiftHandover::with(['shift:id,name,code', 'user:id,name'])
            ->whereDate('operational_date', '>=', $earliestHandoverDate)
            ->whereDate('operational_date', '<=', $operationalDate)
            ->orderByDesc('operational_date')
            ->orderByDesc('handed_over_at')
            ->orderByDesc('id')
            ->first();

        $recentHandovers = ShiftHandover::with(['shift:id,name,code', 'user:id,name'])
            ->whereDate('operational_date', '>=', $earliestHandoverDate)
            ->whereDate('operational_date', '<=', $operationalDate)
            ->orderByDesc('operational_date')
            ->orderByDesc('handed_over_at')
            ->orderByDesc('id')
            ->limit(10)
            ->get()
            ->map(fn (ShiftHandover $h) => $this->productionService->serializeHandover($h))
            ->values();

        return response()->json([
            'operational_date' => $operationalDate,
            'live_summary' => $liveSummary,
            'latest_handover' => $this->productionService->serializeHandover($latestHandover),
            'recent_handovers' => $recentHandovers,
        ]);
    }

    /**
     * Record a Shift Handover snapshot without resetting the production queue.
     */
    public function handoverStore(Request $request): JsonResponse
    {
        [$shift, $error] = $this->resolveAuthorizedProductionShift($request);
        if ($error !== null) {
            return $error;
        }

        $validated = $request->validate([
            'operational_date' => ['nullable', 'date_format:Y-m-d'],
            'shift_id' => ['nullable', 'integer', 'exists:shifts,id'],
            'notes' => ['nullable', 'string', 'max:3000'],
        ]);

        $user = $request->user();
        $targetShift = $shift ?? Shift::where('code', 'evening')->first() ?? Shift::firstOrFail();
        $operationalDate = $validated['operational_date']
            ?? $this->operationalDateService->resolveForShift($targetShift);

        if ($lockError = $this->shiftLockService->lockErrorResponse($user, $targetShift, $operationalDate)) {
            return $lockError;
        }

        $summary = $this->productionService->buildHandoverSummary($operationalDate);

        $handover = ShiftHandover::create([
            'shift_id' => $targetShift->id,
            'user_id' => $user->id,
            'operational_date' => $operationalDate,
            'summary_snapshot' => $summary,
            'notes' => isset($validated['notes']) ? trim((string) $validated['notes']) : null,
            'handed_over_at' => now(),
        ]);

        $handover->load(['shift:id,name,code', 'user:id,name']);

        return response()->json([
            'message' => 'تم حفظ تسليم الشيفت بنجاح، وستظهر الملاحظات والملخص للشيفت التالي.',
            'handover' => $this->productionService->serializeHandover($handover),
        ], 201);
    }

    /**
     * Authorize Admin, Night Shift Team Leaders, and Evening Shift Team Leaders.
     *
     * @return array{0: ?Shift, 1: ?JsonResponse}
     */
    private function resolveAuthorizedProductionShift(Request $request, bool $nightOnly = false, bool $allowMorningRead = false): array
    {
        $user = $request->user();
        $requestedShiftId = $request->input('shift_id') ?? $request->query('shift_id');

        if ($user->isAdmin()) {
            $shift = $requestedShiftId
                ? Shift::find($requestedShiftId)
                : ($nightOnly
                    ? Shift::where('code', 'night')->orWhere('is_overnight', true)->first()
                    : ($user->assignedShift ?? Shift::where('code', 'evening')->first()));

            return [$shift, null];
        }

        $shift = $user->assignedShift;
        if (! $shift) {
            return [null, response()->json([
                'message' => 'لم يتم تعيين شيفت لهذا الحساب.',
            ], 403)];
        }

        $isNight = $shift->is_overnight || $shift->code === 'night';
        $isEvening = $shift->code === 'evening';
        $isMorning = $shift->code === 'morning';

        if ($nightOnly && ! $isNight) {
            return [null, response()->json([
                'message' => 'رفع المحاضرات إلى قائمة الإنتاج مخصص للشيفت الليلي فقط.',
            ], 403)];
        }

        if ($allowMorningRead && $isMorning) {
            return [$shift, null];
        }

        if (! $isNight && ! $isEvening) {
            return [null, response()->json([
                'message' => 'متتبع إنتاج المحاضرات مخصص للشيفت الليلي والشيفت المسائي ومدير النظام فقط.',
            ], 403)];
        }

        return [$shift, null];
    }

    private function extractExplicitDate(Request $request): ?string
    {
        $date = $request->input('operational_date') ?? $request->query('operational_date');

        return (is_string($date) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) ? $date : null;
    }

    private function resolveProductionLockDate(Request $request, ?Shift $shift, ?string $fallbackDate = null): ?string
    {
        return $this->extractExplicitDate($request)
            ?? $fallbackDate
            ?? ($shift ? $this->operationalDateService->resolveForShift($shift) : now()->toDateString());
    }
}
