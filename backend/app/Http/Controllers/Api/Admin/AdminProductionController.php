<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Models\LectureProduction;
use App\Models\Shift;
use App\Models\User;
use App\Services\Production\LectureProductionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\StreamedResponse;

class AdminProductionController extends Controller
{
    public function __construct(
        private readonly LectureProductionService $productionService
    ) {}

    public function index(Request $request): JsonResponse
    {
        $query = $this->buildFilteredQuery($request);

        $items = $query
            ->orderByDesc('operational_date')
            ->orderByDesc('id')
            ->limit(500)
            ->get();

        $all = LectureProduction::select(['id', 'status', 'assigned_to_user_id', 'submitted_at'])->get();
        $kpis = [
            'total' => $all->count(),
            'pending' => $all->where('status', LectureProduction::STATUS_PENDING)->count(),
            'in_progress' => $all->where('status', LectureProduction::STATUS_IN_PROGRESS)->count(),
            'uploaded_to_vimeo' => $all->where('status', LectureProduction::STATUS_UPLOADED_TO_VIMEO)->count(),
            'needs_attention' => $all->where('status', LectureProduction::STATUS_NEEDS_ATTENTION)->count(),
            'completed' => $all->where('status', LectureProduction::STATUS_COMPLETED)->count(),
            'delayed' => $all->filter(fn ($p) => in_array($p->status, LectureProduction::UNFINISHED_STATUSES, true) && $p->submitted_at && $p->submitted_at->lt(now()->subHours(12)))->count(),
        ];

        $employees = User::with('assignedShift:id,name,code')
            ->where('is_active', true)
            ->orderBy('name')
            ->get()
            ->map(fn (User $u) => [
                'id' => $u->id,
                'name' => $u->name,
                'username' => $u->username,
                'role' => $u->role,
                'shift_id' => $u->assigned_shift_id,
                'shift_name' => $u->assignedShift?->name ?? 'مدير النظام',
            ]);

        $shifts = Shift::orderBy('sort_order')->get(['id', 'name', 'code']);

        return response()->json([
            'kpis' => $kpis,
            'items' => $items->map(fn (LectureProduction $p) => $this->productionService->serializeProduction($p))->values(),
            'employees' => $employees,
            'shifts' => $shifts,
        ]);
    }

    public function reassign(Request $request, LectureProduction $production): JsonResponse
    {
        $validated = $request->validate([
            'assigned_to_user_id' => ['nullable', 'integer', 'exists:users,id'],
            'status' => ['nullable', 'in:pending,in_progress,processing,editing,uploaded_to_vimeo,needs_attention,completed'],
            'production_notes' => ['nullable', 'string', 'max:2000'],
        ]);

        $admin = $request->user();

        DB::transaction(function () use ($production, $validated, $admin) {
            $locked = LectureProduction::whereKey($production->id)->lockForUpdate()->firstOrFail();

            $beforeSnapshot = $this->productionService->captureStateSnapshot($locked);
            $fromUserId = $locked->assigned_to_user_id;
            $fromStatus = $locked->status;

            if (array_key_exists('assigned_to_user_id', $validated)) {
                $assignee = $validated['assigned_to_user_id']
                    ? User::find($validated['assigned_to_user_id'])
                    : null;
                $locked->assigned_to_user_id = $assignee?->id;
                $locked->assigned_shift_id = $assignee?->assigned_shift_id;
            }

            if (! empty($validated['status'])) {
                $locked->status = $validated['status'];
                if ($validated['status'] === LectureProduction::STATUS_IN_PROGRESS && $locked->production_started_at === null) {
                    $locked->production_started_at = now();
                }
                if ($validated['status'] === LectureProduction::STATUS_COMPLETED && $locked->completed_at === null) {
                    $locked->completed_by_user_id = $admin->id;
                    $locked->completed_at = now();
                }
            }

            if (array_key_exists('production_notes', $validated)) {
                $locked->production_notes = $validated['production_notes'] !== null
                    ? trim((string) $validated['production_notes'])
                    : null;
            }

            $locked->save();
            $afterSnapshot = $this->productionService->captureStateSnapshot($locked);

            $this->productionService->logActivity(
                production: $locked,
                user: $admin,
                shiftId: $locked->assigned_shift_id,
                action: 'admin_reassigned',
                fromStatus: $fromStatus,
                toStatus: $locked->status,
                assignedFromUserId: $fromUserId,
                assignedToUserId: $locked->assigned_to_user_id,
                vimeoUrl: $locked->vimeo_url,
                notes: $locked->production_notes ?: 'إعادة تخصيص / تحديث من مدير النظام',
                previousValues: $beforeSnapshot,
                newValues: $afterSnapshot
            );
        });

        $production->refresh()->load([
            'lecture', 'sourceShift', 'assignedShift', 'submittedBy', 'assignedTo', 'uploadedBy', 'completedBy',
        ]);

        return response()->json([
            'message' => 'تم تحديث التخصيص وحالة الإنتاج بنجاح.',
            'item' => $this->productionService->serializeProduction($production),
        ]);
    }

    public function export(Request $request): StreamedResponse
    {
        $items = $this->buildFilteredQuery($request)
            ->orderByDesc('operational_date')
            ->orderByDesc('id')
            ->get();

        $filename = 'engineering-tracks-production-'.now()->format('Y-m-d').'.csv';

        return response()->streamDownload(function () use ($items) {
            $handle = fopen('php://output', 'w');
            // UTF-8 BOM for Arabic Excel compatibility
            fwrite($handle, "\xEF\xBB\xBF");

            fputcsv($handle, [
                'ID',
                'Operational Date',
                'Course',
                'Lecture Number',
                'Instructor',
                'Lecture Date',
                'Time',
                'Status',
                'Submitted By',
                'Assigned Employee',
                'Uploaded By',
                'Vimeo URL',
                'Submitted At',
                'Uploaded At',
                'Completed At',
                'Notes',
            ]);

            foreach ($items as $p) {
                $lecture = $p->lecture;
                fputcsv($handle, [
                    $p->id,
                    $p->operational_date?->format('Y-m-d') ?? '',
                    $lecture?->displayCourseTitle() ?? '',
                    $lecture?->lecture_number ?? '',
                    $lecture?->instructor_name ?? '',
                    $lecture?->lecture_date?->format('Y-m-d') ?? '',
                    trim(($lecture?->start_time ?? '').' - '.($lecture?->end_time ?? ''), ' -'),
                    $p->status,
                    $p->submittedBy?->name ?? '',
                    $p->assignedTo?->name ?? '',
                    $p->uploadedBy?->name ?? '',
                    $p->vimeo_url ?? '',
                    $p->submitted_at?->toDateTimeString() ?? '',
                    $p->uploaded_at?->toDateTimeString() ?? '',
                    $p->completed_at?->toDateTimeString() ?? '',
                    $p->production_notes ?? '',
                ]);
            }

            fclose($handle);
        }, $filename, [
            'Content-Type' => 'text/csv; charset=UTF-8',
        ]);
    }

    private function buildFilteredQuery(Request $request)
    {
        $query = LectureProduction::with([
            'lecture',
            'sourceShift:id,name,code',
            'assignedShift:id,name,code',
            'submittedBy:id,name,username',
            'assignedTo:id,name,username',
            'uploadedBy:id,name,username',
            'completedBy:id,name,username',
        ]);

        if ($date = $request->query('operational_date')) {
            if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
                $query->whereDate('operational_date', $date);
            }
        }

        if ($shiftId = $request->query('shift_id')) {
            $query->where(function ($q) use ($shiftId) {
                $q->where('source_shift_id', (int) $shiftId)
                    ->orWhere('assigned_shift_id', (int) $shiftId);
            });
        }

        if ($status = $request->query('status')) {
            if ($status === 'unfinished') {
                $query->whereIn('status', LectureProduction::UNFINISHED_STATUSES);
            } elseif (in_array($status, LectureProduction::ALL_STATUSES, true)) {
                $query->where('status', $status);
            }
        }

        if ($employeeId = $request->query('employee_id')) {
            $emp = (int) $employeeId;
            $query->where(function ($q) use ($emp) {
                $q->where('assigned_to_user_id', $emp)
                    ->orWhere('submitted_by_user_id', $emp)
                    ->orWhere('uploaded_by_user_id', $emp);
            });
        }

        if ($course = trim((string) $request->query('course', ''))) {
            $query->whereHas('lecture', fn ($q) => $q->where('course_name', 'like', "%{$course}%")
                ->orWhere('course_identifier', 'like', "%{$course}%"));
        }

        if ($instructor = trim((string) $request->query('instructor', ''))) {
            $query->whereHas('lecture', fn ($q) => $q->where('instructor_name', 'like', "%{$instructor}%"));
        }

        if ($request->boolean('delayed_only')) {
            $query->whereIn('status', LectureProduction::UNFINISHED_STATUSES)
                ->where('submitted_at', '<', now()->subHours(12));
        }

        if ($search = trim((string) $request->query('search', ''))) {
            $query->whereHas('lecture', function ($q) use ($search) {
                $q->where('course_name', 'like', "%{$search}%")
                    ->orWhere('course_identifier', 'like', "%{$search}%")
                    ->orWhere('instructor_name', 'like', "%{$search}%")
                    ->orWhere('lecture_number', 'like', "%{$search}%");
            });
        }

        return $query;
    }
}
