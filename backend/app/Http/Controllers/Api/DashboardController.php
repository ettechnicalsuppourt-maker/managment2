<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\DailyTaskCompletion;
use App\Models\Lecture;
use App\Models\Shift;
use App\Models\ShiftActivity;
use App\Models\ShiftReport;
use App\Services\OperationalDateService;
use App\Services\Production\LectureProductionService;
use App\Services\ShiftLockService;
use App\Services\ShiftReportGeneratorService;
use App\Services\Zoom\ZoomAssignmentService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class DashboardController extends Controller
{
    public function __construct(
        private readonly OperationalDateService $operationalDateService,
        private readonly LectureProductionService $productionService,
        private readonly ZoomAssignmentService $zoomService,
        private readonly ShiftLockService $shiftLockService,
        private readonly ShiftReportGeneratorService $reportGenerator
    ) {}

    public function show(Request $request): JsonResponse
    {
        $user = $request->user();
        $requestedShiftId = $request->query('shift_id');

        if ($user->isAdmin()) {
            $shift = $requestedShiftId
                ? Shift::find($requestedShiftId)
                : ($user->assignedShift ?? Shift::where('is_active', true)->orderBy('sort_order')->first());
        } else {
            if ($requestedShiftId && (int) $requestedShiftId !== (int) $user->assigned_shift_id) {
                return response()->json([
                    'message' => 'غير مصرح لك بالوصول إلى شيفت آخر غير الشيفت المخصص لك.',
                ], 403);
            }
            $shift = $user->assignedShift;
        }

        if (! $shift) {
            return response()->json([
                'message' => 'لم يتم تعيين شيفت لهذا الحساب بعد. يرجى التواصل مع مدير النظام.',
                'shift' => null,
                'tasks' => [],
                'summary' => [
                    'total_tasks' => 0,
                    'completed_tasks' => 0,
                    'pending_tasks' => 0,
                    'completion_percentage' => 0,
                ],
            ], 200);
        }

        $dateParam = $request->query('date');
        $operationalDate = ($dateParam && preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateParam))
            ? $dateParam
            : $this->operationalDateService->resolveForShift($shift);

        $tasks = $shift->activeTasks()->get();

        $completions = DailyTaskCompletion::where('user_id', $user->id)
            ->where('shift_id', $shift->id)
            ->whereDate('completion_date', $operationalDate)
            ->get()
            ->keyBy('task_id');

        $taskItems = $tasks->map(function ($task) use ($completions) {
            $completion = $completions->get($task->id);
            $isCompleted = $completion ? (bool) $completion->is_completed : false;

            return [
                'id' => $task->id,
                'shift_id' => $task->shift_id,
                'title' => $task->title,
                'description' => $task->description,
                'sort_order' => $task->sort_order,
                'is_completed' => $isCompleted,
                'completed_at' => $completion?->completed_at?->toIso8601String(),
                'notes' => $completion?->notes ?? '',
            ];
        })->values();

        $totalTasks = $taskItems->count();
        $completedCount = $taskItems->where('is_completed', true)->count();
        $pendingCount = $totalTasks - $completedCount;
        $completionPercentage = $totalTasks > 0
            ? round(($completedCount / $totalTasks) * 100, 1)
            : 0.0;

        $todayReportsCount = ShiftReport::where('user_id', $user->id)
            ->where('shift_id', $shift->id)
            ->whereDate('report_date', $operationalDate)
            ->count();

        $importedLectures = [];
        if ($shift->is_overnight || $shift->code === 'night') {
            $importedLectures = Lecture::with(['importedBy:id,name,username', 'production:id,lecture_id,status'])
                ->where('shift_id', $shift->id)
                ->whereDate('operational_date', $operationalDate)
                ->orderBy('id')
                ->get()
                ->map(fn (Lecture $lecture) => MxcLectureController::serializeLecture($lecture))
                ->values()
                ->all();
        }

        $productionReportData = $this->productionService->buildShiftReportProductionData($shift, $operationalDate);
        $zoomReportData = ($shift->is_overnight || $shift->code === 'night')
            ? $this->zoomService->buildNightShiftReportZoomData($operationalDate)
            : [];

        $shiftActivities = ShiftActivity::where('user_id', $user->id)
            ->where('shift_id', $shift->id)
            ->whereDate('activity_date', $operationalDate)
            ->orderBy('id')
            ->get()
            ->map(fn (ShiftActivity $a) => ShiftActivityController::serialize($a))
            ->values()
            ->all();

        $lockReport = $this->shiftLockService->getActiveLock($shift, $operationalDate);
        $nextShift = $this->shiftLockService->resolveNextShift($shift);
        $incomingHandover = $this->shiftLockService->getIncomingHandoverForShift($shift, $operationalDate);

        return response()->json([
            'operational_date' => $operationalDate,
            'formatted_date' => $this->operationalDateService->formatArabicDate($operationalDate),
            'shift' => [
                'id' => $shift->id,
                'name' => $shift->name,
                'code' => $shift->code,
                'start_time' => $shift->start_time,
                'end_time' => $shift->end_time,
                'display_hours' => $shift->display_hours,
                'display_hours_en' => $shift->display_hours_en,
                'description' => $shift->description,
                'is_overnight' => $shift->is_overnight,
            ],
            'shift_lock' => [
                'is_locked' => $lockReport !== null,
                'locked_at' => $lockReport?->created_at?->toIso8601String(),
                'locked_by_name' => $lockReport?->user?->name,
                'report_id' => $lockReport?->id,
                'report_content' => $lockReport?->report_content,
                'report_status' => $lockReport?->status,
                'whatsapp_url' => $lockReport ? $this->reportGenerator->buildWhatsAppUrl($lockReport->report_content) : null,
                'handed_over_to_shift_name' => $nextShift?->name,
            ],
            'incoming_handover' => $this->productionService->serializeHandover($incomingHandover),
            'summary' => [
                'total_tasks' => $totalTasks,
                'completed_tasks' => $completedCount,
                'pending_tasks' => $pendingCount,
                'completion_percentage' => $completionPercentage,
                'reports_generated_today' => $todayReportsCount,
                'imported_lectures_count' => count($importedLectures),
            ],
            'tasks' => $taskItems,
            'imported_lectures' => $importedLectures,
            'production_report_data' => $productionReportData,
            'zoom_report_data' => $zoomReportData,
            'shift_activities' => $shiftActivities,
        ]);
    }
}
