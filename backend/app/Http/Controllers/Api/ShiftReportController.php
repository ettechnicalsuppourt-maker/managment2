<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\DailyTaskCompletion;
use App\Models\Lecture;
use App\Models\LectureProductionActivity;
use App\Models\Shift;
use App\Models\ShiftActivity;
use App\Models\ShiftHandover;
use App\Models\ShiftReport;
use App\Services\OperationalDateService;
use App\Services\Production\LectureProductionService;
use App\Services\ShiftLockService;
use App\Services\ShiftReportGeneratorService;
use App\Services\Zoom\ZoomAssignmentService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class ShiftReportController extends Controller
{
    public function __construct(
        private readonly OperationalDateService $operationalDateService,
        private readonly ShiftReportGeneratorService $reportGenerator,
        private readonly LectureProductionService $productionService,
        private readonly ZoomAssignmentService $zoomService,
        private readonly ShiftLockService $shiftLockService
    ) {}

    public function index(Request $request): JsonResponse
    {
        $user = $request->user();

        $query = ShiftReport::with(['shift', 'user'])
            ->where('user_id', $user->id)
            ->orderByDesc('report_date')
            ->orderByDesc('created_at');

        if ($date = $request->query('date')) {
            $query->whereDate('report_date', $date);
        }

        $reports = $query->limit(100)->get()->map(fn (ShiftReport $r) => $this->serializeReport($r));

        return response()->json([
            'reports' => $reports,
        ]);
    }

    public function show(Request $request, ShiftReport $report): JsonResponse
    {
        $user = $request->user();

        if (! $user->isAdmin() && (int) $report->user_id !== (int) $user->id) {
            return response()->json([
                'message' => 'غير مصرح لك بعرض هذا التقرير.',
            ], 403);
        }

        $report->load(['shift', 'user']);

        return response()->json([
            'report' => $this->serializeReport($report),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $user = $request->user();

        $validated = $request->validate([
            'shift_id' => ['nullable', 'integer', 'exists:shifts,id'],
            'report_date' => ['nullable', 'date_format:Y-m-d'],
            'include_pending' => ['sometimes', 'boolean'],
            'additional_notes' => ['nullable', 'string', 'max:2000'],
            'custom_report_content' => ['nullable', 'string', 'max:20000'],
            'involved_employees' => ['nullable', 'array', 'max:20'],
            'involved_employees.*' => ['string', 'max:120'],
            'channel' => ['nullable', 'in:saved,whatsapp'],
        ]);

        if ($user->isAdmin() && ! empty($validated['shift_id'])) {
            $shift = Shift::findOrFail($validated['shift_id']);
        } else {
            if (! empty($validated['shift_id']) && (int) $validated['shift_id'] !== (int) $user->assigned_shift_id) {
                return response()->json([
                    'message' => 'غير مصرح لك بإنشاء تقرير لشيفت غير مخصص لك.',
                ], 403);
            }
            $shift = $user->assignedShift;
        }

        if (! $shift) {
            return response()->json([
                'message' => 'لا يوجد شيفت مخصص لإنشاء التقرير.',
            ], 422);
        }

        $reportDate = $validated['report_date']
            ?? $this->operationalDateService->resolveForShift($shift);

        if ($lockError = $this->shiftLockService->lockErrorResponse($user, $shift, $reportDate)) {
            return $lockError;
        }

        $includePending = (bool) ($validated['include_pending'] ?? false);
        $additionalNotes = isset($validated['additional_notes'])
            ? trim($validated['additional_notes'])
            : null;
        $channel = $validated['channel'] ?? 'saved';

        // Snapshot actual task completions from DB at the exact moment of generation
        $activeTasks = $shift->activeTasks()->get();

        $completions = DailyTaskCompletion::where('user_id', $user->id)
            ->where('shift_id', $shift->id)
            ->whereDate('completion_date', $reportDate)
            ->get()
            ->keyBy('task_id');

        $completedTasks = [];
        $pendingTasks = [];

        foreach ($activeTasks as $task) {
            $completion = $completions->get($task->id);
            $isCompleted = $completion && $completion->is_completed;

            if ($isCompleted) {
                $completedTasks[] = [
                    'id' => $task->id,
                    'title' => $task->title,
                    'completed_at' => $completion->completed_at?->toIso8601String(),
                    'notes' => $completion->notes,
                ];
            } else {
                $pendingTasks[] = [
                    'id' => $task->id,
                    'title' => $task->title,
                    'notes' => $completion?->notes,
                ];
            }
        }

        $totalCount = count($completedTasks) + count($pendingTasks);
        $completedCount = count($completedTasks);
        $percentage = $totalCount > 0 ? round(($completedCount / $totalCount) * 100, 1) : 0.0;

        // Automatically include confirmed MXC lectures for Night Shift reports
        $importedLectures = [];
        if ($shift->is_overnight || $shift->code === 'night') {
            $importedLectures = Lecture::where('shift_id', $shift->id)
                ->whereDate('operational_date', $reportDate)
                ->orderBy('id')
                ->get()
                ->map(fn (Lecture $lecture) => [
                    'id' => $lecture->id,
                    'course_name' => $lecture->course_name,
                    'course_identifier' => $lecture->course_identifier ?? '',
                    'display_course_title' => $lecture->displayCourseTitle(),
                    'badge_number' => $lecture->badge_number,
                    'lecture_number' => $lecture->lecture_number ?? '',
                    'instructor_name' => $lecture->instructor_name ?? '',
                    'lecture_date' => $lecture->lecture_date?->format('Y-m-d') ?? '',
                    'start_time' => $lecture->start_time ?? '',
                    'end_time' => $lecture->end_time ?? '',
                ])
                ->values()
                ->all();
        }

        $productionReportData = $this->productionService->buildShiftReportProductionData($shift, $reportDate);
        $zoomReportData = ($shift->is_overnight || $shift->code === 'night')
            ? $this->zoomService->buildNightShiftReportZoomData($reportDate)
            : [];

        $shiftActivities = ShiftActivity::where('user_id', $user->id)
            ->where('shift_id', $shift->id)
            ->whereDate('activity_date', $reportDate)
            ->orderBy('id')
            ->get()
            ->map(fn (ShiftActivity $a) => ShiftActivityController::serialize($a))
            ->values()
            ->all();

        $involvedEmployees = array_values(array_filter(array_map(
            fn ($name) => trim((string) $name),
            $validated['involved_employees'] ?? []
        )));

        $customContent = isset($validated['custom_report_content'])
            ? trim((string) $validated['custom_report_content'])
            : '';

        $reportContent = $customContent !== ''
            ? $customContent
            : $this->reportGenerator->formatReport(
                shift: $shift,
                user: $user,
                reportDate: $reportDate,
                completedTasks: $completedTasks,
                pendingTasks: $pendingTasks,
                includePending: $includePending,
                additionalNotes: $additionalNotes,
                importedLectures: $importedLectures,
                productionReportData: $productionReportData,
                shiftActivities: $shiftActivities,
                involvedEmployees: $involvedEmployees,
                zoomReportData: $zoomReportData
            );

        $isWhatsApp = $channel === 'whatsapp';
        $nextShift = $this->shiftLockService->resolveNextShift($shift);

        [$report, $handover] = DB::transaction(function () use (
            $user,
            $shift,
            $nextShift,
            $reportDate,
            $completedTasks,
            $pendingTasks,
            $importedLectures,
            $shiftActivities,
            $involvedEmployees,
            $completedCount,
            $totalCount,
            $additionalNotes,
            $reportContent,
            $percentage,
            $includePending,
            $isWhatsApp,
            $productionReportData
        ) {
            $report = ShiftReport::create([
                'user_id' => $user->id,
                'shift_id' => $shift->id,
                'report_date' => $reportDate,
                'completed_tasks' => $completedTasks,
                'pending_tasks' => $pendingTasks,
                'imported_lectures' => $importedLectures,
                'shift_activities' => $shiftActivities,
                'involved_employees' => array_values(array_unique(array_merge([$user->name], $involvedEmployees))),
                'completed_count' => $completedCount,
                'total_tasks_count' => $totalCount,
                'imported_lectures_count' => count($importedLectures),
                'additional_notes' => $additionalNotes !== '' ? $additionalNotes : null,
                'report_content' => $reportContent,
                'completion_percentage' => $percentage,
                'include_pending' => $includePending,
                'status' => $isWhatsApp ? ShiftReport::STATUS_SHARED_WHATSAPP : ShiftReport::STATUS_SAVED,
                'shared_via_whatsapp_at' => $isWhatsApp ? now() : null,
            ]);

            // Mark reported Vimeo upload activity IDs so they are never reported again in subsequent shift reports
            $reportableActivityIds = $productionReportData['reportable_activity_ids'] ?? [];
            if (count($reportableActivityIds) > 0) {
                LectureProductionActivity::whereIn('id', $reportableActivityIds)
                    ->whereNull('reported_in_shift_report_id')
                    ->update([
                        'reported_at' => now(),
                        'reported_in_shift_report_id' => $report->id,
                    ]);
            }

            // Automatically transmit the shift's updates & handover snapshot to the next shift
            $baseSummary = $this->productionService->buildHandoverSummary($reportDate);
            $handoverSnapshot = array_merge($baseSummary, [
                'shift_report_id' => $report->id,
                'target_shift_id' => $nextShift?->id,
                'target_shift_code' => $nextShift?->code,
                'target_shift_name' => $nextShift?->name,
                'completed_tasks_count' => $completedCount,
                'total_tasks_count' => $totalCount,
                'completion_percentage' => $percentage,
                'completed_task_titles' => array_values(array_map(fn (array $t) => (string) ($t['title'] ?? ''), $completedTasks)),
                'pending_task_titles' => array_values(array_map(fn (array $t) => (string) ($t['title'] ?? ''), $pendingTasks)),
                'shift_activities' => $shiftActivities,
                'worked_on_lectures' => $productionReportData['worked_on'] ?? [],
                'uploaded_to_vimeo_lectures' => $productionReportData['uploaded_to_vimeo']
                    ?? $productionReportData['completed_uploads']
                    ?? [],
                'involved_employees' => $report->involved_employees,
                'report_content' => $reportContent,
                'auto_sent_on_report_save' => true,
            ]);

            $existingManualHandoverNotes = ShiftHandover::where('shift_id', $shift->id)
                ->whereDate('operational_date', $reportDate)
                ->whereNotNull('notes')
                ->where('notes', '!=', '')
                ->orderByDesc('id')
                ->value('notes');

            $resolvedHandoverNotes = ($additionalNotes !== null && $additionalNotes !== '')
                ? $additionalNotes
                : ($existingManualHandoverNotes
                    ?: "تسليم تلقائي بعد حفظ تقرير {$shift->name} ({$completedCount}/{$totalCount} مهمة مكتملة).");

            $handover = ShiftHandover::create([
                'shift_id' => $shift->id,
                'user_id' => $user->id,
                'operational_date' => $reportDate,
                'summary_snapshot' => $handoverSnapshot,
                'notes' => $resolvedHandoverNotes,
                'handed_over_at' => now(),
            ]);

            return [$report, $handover];
        });

        $report->load(['shift', 'user']);
        $handover->load(['shift:id,name,code', 'user:id,name']);
        $whatsappUrl = $this->reportGenerator->buildWhatsAppUrl($report->report_content);
        $nextShiftLabel = $nextShift ? " إلى {$nextShift->name}" : '';

        return response()->json([
            'message' => "تم حفظ التقرير وإغلاق الشيفت بنجاح، وتم إرسال كافة التعديلات والتسليم تلقائياً{$nextShiftLabel}.",
            'report' => $this->serializeReport($report),
            'whatsapp_url' => $whatsappUrl,
            'handover' => $this->productionService->serializeHandover($handover),
            'shift_lock' => [
                'is_locked' => true,
                'locked_at' => $report->created_at?->toIso8601String(),
                'locked_by_name' => $user->name,
                'report_id' => $report->id,
                'report_content' => $report->report_content,
                'report_status' => $report->status,
                'whatsapp_url' => $whatsappUrl,
                'handed_over_to_shift_name' => $nextShift?->name,
            ],
        ], 201);
    }

    public function markShared(Request $request, ShiftReport $report): JsonResponse
    {
        $user = $request->user();

        if (! $user->isAdmin() && (int) $report->user_id !== (int) $user->id) {
            return response()->json([
                'message' => 'غير مصرح لك بتحديث هذا التقرير.',
            ], 403);
        }

        $report->status = ShiftReport::STATUS_SHARED_WHATSAPP;
        $report->shared_via_whatsapp_at = now();
        $report->save();

        $report->load(['shift', 'user']);

        return response()->json([
            'report' => $this->serializeReport($report),
            'whatsapp_url' => $this->reportGenerator->buildWhatsAppUrl($report->report_content),
        ]);
    }

    private function serializeReport(ShiftReport $report): array
    {
        return [
            'id' => $report->id,
            'user_id' => $report->user_id,
            'team_leader_name' => $report->user?->name ?? '—',
            'shift_id' => $report->shift_id,
            'shift_name' => $report->shift?->name ?? '—',
            'shift_hours' => $report->shift?->display_hours ?? '',
            'report_date' => $report->report_date->format('Y-m-d'),
            'formatted_date' => $report->report_date->format('d/m/Y'),
            'completed_tasks' => $report->completed_tasks ?? [],
            'pending_tasks' => $report->pending_tasks ?? [],
            'imported_lectures' => $report->imported_lectures ?? [],
            'completed_count' => $report->completed_count,
            'total_tasks_count' => $report->total_tasks_count,
            'imported_lectures_count' => (int) ($report->imported_lectures_count ?? 0),
            'pending_count' => max(0, $report->total_tasks_count - $report->completed_count),
            'additional_notes' => $report->additional_notes,
            'report_content' => $report->report_content,
            'completion_percentage' => (float) $report->completion_percentage,
            'include_pending' => (bool) $report->include_pending,
            'status' => $report->status,
            'shared_via_whatsapp_at' => $report->shared_via_whatsapp_at?->toIso8601String(),
            'whatsapp_url' => $this->reportGenerator->buildWhatsAppUrl($report->report_content),
            'created_at' => $report->created_at?->toIso8601String(),
        ];
    }
}
