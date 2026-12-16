<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Lecture;
use App\Models\LectureZoomActivity;
use App\Models\LectureZoomAssignment;
use App\Models\Shift;
use App\Models\User;
use App\Models\ZoomRoom;
use App\Services\OperationalDateService;
use App\Services\ShiftLockService;
use App\Services\Zoom\ZoomAssignmentService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ZoomAssignmentController extends Controller
{
    public function __construct(
        private readonly ZoomAssignmentService $zoomService,
        private readonly OperationalDateService $operationalDateService,
        private readonly ShiftLockService $shiftLockService
    ) {}

    /**
     * Cross-shift Zoom Links Dashboard & 12-Room Availability Overview.
     * Read access: Admin, Night Shift, Evening Shift, Morning Shift (all active authenticated shifts).
     * Write permission (`can_manage`): strictly Night Shift & Admin only.
     */
    public function dashboard(Request $request): JsonResponse
    {
        $user = $request->user();
        $canManage = $this->canManageZoom($user);

        $dateParam = $request->query('date');
        $shift = $user->assignedShift ?? Shift::where('code', 'night')->first();
        $operationalDate = ($dateParam && preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateParam))
            ? $dateParam
            : ($shift ? $this->operationalDateService->resolveForShift($shift) : now()->toDateString());

        if ($canManage && ! $user->isAdmin() && $this->shiftLockService->getActiveLock($shift, $operationalDate) !== null) {
            $canManage = false;
        }

        $rooms = $this->zoomService->buildRoomAvailability($operationalDate);

        $lectures = Lecture::with([
            'zoomAssignment.createdBy:id,name',
            'zoomAssignment.updatedBy:id,name',
            'zoomAssignment.linkSentBy:id,name',
        ])
            ->where(function ($q) use ($operationalDate) {
                $q->whereDate('operational_date', $operationalDate)
                    ->orWhereDate('lecture_date', $operationalDate);
            })
            ->orderBy('start_time')
            ->orderBy('id')
            ->get()
            ->map(function (Lecture $lecture) {
                $assign = $lecture->zoomAssignment;
                $status = $assign?->status ?? LectureZoomAssignment::STATUS_PENDING;

                return [
                    'lecture_id' => $lecture->id,
                    'course_name' => $lecture->course_name,
                    'course_identifier' => $lecture->course_identifier ?? '',
                    'display_course_title' => $lecture->displayCourseTitle(),
                    'lecture_number' => $lecture->lecture_number ?? '',
                    'instructor_name' => $lecture->instructor_name ?? '',
                    'lecture_date' => $lecture->lecture_date?->format('Y-m-d') ?? $lecture->operational_date?->format('Y-m-d') ?? '',
                    'operational_date' => $lecture->operational_date?->format('Y-m-d') ?? '',
                    'start_time' => $lecture->start_time ?? '',
                    'end_time' => $lecture->end_time ?? '',
                    'assignment_id' => $assign?->id,
                    'status' => $status,
                    'status_label' => LectureZoomAssignment::arabicStatusLabel($status),
                    'zoom_room_number' => $assign?->zoom_room_number,
                    'meeting_url' => $assign?->meeting_url ?? '',
                    'instructor_contact' => $assign?->instructor_contact ?? '',
                    'link_sent_to_instructor' => (bool) ($assign?->link_sent_to_instructor ?? false),
                    'link_sent_at' => $assign?->link_sent_at?->toIso8601String(),
                    'link_sent_by_name' => $assign?->linkSentBy?->name ?? '',
                    'notification_state' => $assign ? $assign->notificationState() : 'not_created',
                    'notes' => $assign?->notes ?? '',
                    'created_by_name' => $assign?->createdBy?->name ?? '',
                    'updated_by_name' => $assign?->updatedBy?->name ?? '',
                    'created_at' => $assign?->created_at?->toIso8601String(),
                    'updated_at' => $assign?->updated_at?->toIso8601String(),
                    'cancelled_at' => $assign?->cancelled_at?->toIso8601String(),
                ];
            })
            ->values();

        $summary = [
            'total_lectures' => $lectures->count(),
            'created' => $lectures->where('status', LectureZoomAssignment::STATUS_CREATED)->count(),
            'sent_to_instructor' => $lectures->where('notification_state', 'sent_to_instructor')->count(),
            'created_not_sent' => $lectures->where('notification_state', 'created_not_sent')->count(),
            'pending' => $lectures->where('status', LectureZoomAssignment::STATUS_PENDING)->count(),
            'needs_update' => $lectures->where('status', LectureZoomAssignment::STATUS_NEEDS_UPDATE)->count(),
            'cancelled' => $lectures->where('status', LectureZoomAssignment::STATUS_CANCELLED)->count(),
            'rooms_total' => count($rooms),
            'rooms_occupied' => count(array_filter($rooms, fn ($r) => $r['is_occupied'])),
            'rooms_available' => count(array_filter($rooms, fn ($r) => ! $r['is_occupied'])),
        ];

        return response()->json([
            'operational_date' => $operationalDate,
            'can_manage' => $canManage,
            'summary' => $summary,
            'rooms' => $rooms,
            'lectures' => $lectures,
        ]);
    }

    /**
     * Night Shift or Admin: Assign or edit a Zoom room & actual meeting URL for a lecture.
     */
    public function assign(Request $request, Lecture $lecture): JsonResponse
    {
        if (! $this->canManageZoom($request->user())) {
            return response()->json([
                'message' => 'إدارة وتعيين روابط Zoom مخصصة للشيفت الليلي ومدير النظام فقط.',
            ], 403);
        }

        $lockDate = $this->resolveZoomLockDate($request, $lecture->operational_date?->format('Y-m-d'));
        if ($lockError = $this->shiftLockService->lockErrorResponse($request->user(), $request->user()->assignedShift, $lockDate)) {
            return $lockError;
        }

        $validated = $request->validate([
            'zoom_room_number' => ['required', 'integer', 'min:0', 'max:99'],
            'meeting_url' => ['nullable', 'string', 'max:500'],
            'status' => ['nullable', 'in:created,needs_update'],
            'instructor_name' => ['nullable', 'string', 'max:255'],
            'instructor_contact' => ['nullable', 'string', 'max:255'],
            'notes' => ['nullable', 'string', 'max:1500'],
        ]);

        $result = $this->zoomService->assignOrUpdate(
            lecture: $lecture,
            actor: $request->user(),
            roomNumber: (int) $validated['zoom_room_number'],
            meetingUrl: $validated['meeting_url'] ?? null,
            status: $validated['status'] ?? LectureZoomAssignment::STATUS_CREATED,
            notes: $validated['notes'] ?? null,
            instructorName: $validated['instructor_name'] ?? null,
            instructorContact: $validated['instructor_contact'] ?? null
        );

        if (! $result['ok']) {
            return response()->json([
                'message' => $result['message'],
                'conflict' => $result['conflict'] ?? null,
                'available_rooms' => $result['available_rooms'] ?? [],
            ], $result['status']);
        }

        return response()->json([
            'message' => $result['message'],
            'assignment' => $this->serializeAssignment($result['assignment']),
        ], $result['status']);
    }

    /**
     * Night Shift or Admin: Confirm that the created Zoom link was sent to the instructor.
     */
    public function markSent(Request $request, LectureZoomAssignment $assignment): JsonResponse
    {
        if (! $this->canManageZoom($request->user())) {
            return response()->json(['message' => 'غير مصرح لك بتأكيد إرسال روابط Zoom.'], 403);
        }

        $lockDate = $this->resolveZoomLockDate($request, $assignment->operational_date?->format('Y-m-d'));
        if ($lockError = $this->shiftLockService->lockErrorResponse($request->user(), $request->user()->assignedShift, $lockDate)) {
            return $lockError;
        }

        $validated = $request->validate([
            'instructor_name' => ['nullable', 'string', 'max:255'],
            'instructor_contact' => ['nullable', 'string', 'max:255'],
            'notes' => ['nullable', 'string', 'max:1500'],
        ]);

        $result = $this->zoomService->markSentToInstructor(
            assignment: $assignment,
            actor: $request->user(),
            instructorName: $validated['instructor_name'] ?? null,
            instructorContact: $validated['instructor_contact'] ?? null,
            notes: $validated['notes'] ?? null
        );

        if (! $result['ok']) {
            return response()->json(['message' => $result['message']], $result['status']);
        }

        return response()->json([
            'message' => $result['message'],
            'assignment' => $this->serializeAssignment($result['assignment']),
        ]);
    }

    /**
     * Night Shift or Admin: Cancel an active Zoom assignment.
     */
    public function cancel(Request $request, LectureZoomAssignment $assignment): JsonResponse
    {
        if (! $this->canManageZoom($request->user())) {
            return response()->json(['message' => 'غير مصرح لك بإلغاء روابط Zoom.'], 403);
        }

        $lockDate = $this->resolveZoomLockDate($request, $assignment->operational_date?->format('Y-m-d'));
        if ($lockError = $this->shiftLockService->lockErrorResponse($request->user(), $request->user()->assignedShift, $lockDate)) {
            return $lockError;
        }

        $validated = $request->validate([
            'notes' => ['nullable', 'string', 'max:1500'],
        ]);

        $result = $this->zoomService->cancel($assignment, $request->user(), $validated['notes'] ?? null);

        return response()->json([
            'message' => $result['message'],
            'assignment' => $this->serializeAssignment($result['assignment']),
        ]);
    }

    /**
     * Night Shift or Admin: Restore a cancelled Zoom assignment (re-checks room conflict).
     */
    public function restore(Request $request, LectureZoomAssignment $assignment): JsonResponse
    {
        if (! $this->canManageZoom($request->user())) {
            return response()->json(['message' => 'غير مصرح لك باستعادة روابط Zoom.'], 403);
        }

        $lockDate = $this->resolveZoomLockDate($request, $assignment->operational_date?->format('Y-m-d'));
        if ($lockError = $this->shiftLockService->lockErrorResponse($request->user(), $request->user()->assignedShift, $lockDate)) {
            return $lockError;
        }

        $validated = $request->validate([
            'notes' => ['nullable', 'string', 'max:1500'],
        ]);

        $result = $this->zoomService->restore($assignment, $request->user(), $validated['notes'] ?? null);

        if (! $result['ok']) {
            return response()->json([
                'message' => $result['message'],
                'available_rooms' => $result['available_rooms'] ?? [],
            ], $result['status']);
        }

        return response()->json([
            'message' => $result['message'],
            'assignment' => $this->serializeAssignment($result['assignment']),
        ]);
    }

    /**
     * Audit history timeline for a Zoom assignment.
     */
    public function activity(Request $request, LectureZoomAssignment $assignment): JsonResponse
    {
        $actor = $request->user();
        $canManage = $this->canManageZoom($actor);

        $activities = $assignment->activities()
            ->with(['user:id,name', 'reversedBy:id,name'])
            ->get()
            ->map(function (LectureZoomActivity $a) use ($assignment, $actor, $canManage) {
                $undoCheck = $canManage
                    ? $this->zoomService->evaluateUndoEligibility($assignment, $a, $actor)
                    : ['can_undo' => false, 'reason' => 'للعرض فقط.'];

                return [
                    'id' => $a->id,
                    'action' => $a->action,
                    'action_label' => LectureZoomActivity::arabicActionLabel($a->action),
                    'from_status' => $a->from_status,
                    'to_status' => $a->to_status,
                    'previous_values' => $a->previous_values,
                    'new_values' => $a->new_values,
                    'user_name' => $a->user?->name ?? 'النظام',
                    'notes' => $a->notes,
                    'is_reversed' => $a->reversed_at !== null,
                    'reversed_at' => $a->reversed_at?->toIso8601String(),
                    'reversed_by_name' => $a->reversedBy?->name,
                    'reversal_reason' => $a->reversal_reason,
                    'can_undo' => $undoCheck['can_undo'],
                    'undo_blocked_reason' => $undoCheck['reason'],
                    'created_at' => $a->created_at?->toIso8601String(),
                ];
            })
            ->values();

        return response()->json([
            'assignment_id' => $assignment->id,
            'activities' => $activities,
        ]);
    }

    /**
     * Undo an eligible Zoom assignment action (owner or Admin).
     */
    public function undoActivity(
        Request $request,
        LectureZoomAssignment $assignment,
        LectureZoomActivity $activity
    ): JsonResponse {
        if (! $this->canManageZoom($request->user())) {
            return response()->json(['message' => 'غير مصرح لك بالتراجع عن إجراءات Zoom.'], 403);
        }

        $lockDate = $this->resolveZoomLockDate($request, $assignment->operational_date?->format('Y-m-d'));
        if ($lockError = $this->shiftLockService->lockErrorResponse($request->user(), $request->user()->assignedShift, $lockDate)) {
            return $lockError;
        }

        $validated = $request->validate([
            'reason' => ['nullable', 'string', 'max:1000'],
        ]);

        $result = $this->zoomService->undoActivity($assignment, $activity, $request->user(), $validated['reason'] ?? null);

        if (! $result['ok']) {
            return response()->json(['message' => $result['message']], $result['status']);
        }

        return response()->json([
            'message' => $result['message'],
            'assignment' => $this->serializeAssignment($result['assignment']),
        ]);
    }

    // -------------------------------------------------------------------------
    // Admin-Only Zoom Room Configuration (Zoom 0 .. Zoom 11+)
    // -------------------------------------------------------------------------

    public function adminRoomsIndex(): JsonResponse
    {
        ZoomRoom::ensureDefaultRooms();

        return response()->json([
            'rooms' => ZoomRoom::orderBy('sort_order')->orderBy('room_number')->get(),
        ]);
    }

    public function adminRoomsStore(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'room_number' => ['required', 'integer', 'min:0', 'max:99', 'unique:zoom_rooms,room_number'],
            'name' => ['required', 'string', 'max:64'],
            'account_label' => ['nullable', 'string', 'max:120'],
            'is_active' => ['sometimes', 'boolean'],
        ]);

        $room = ZoomRoom::create([
            'room_number' => (int) $validated['room_number'],
            'name' => trim($validated['name']),
            'account_label' => $validated['account_label'] ?? null,
            'is_active' => (bool) ($validated['is_active'] ?? true),
            'sort_order' => (int) $validated['room_number'],
        ]);

        return response()->json([
            'message' => 'تمت إضافة روم Zoom بنجاح.',
            'room' => $room,
        ], 201);
    }

    public function adminRoomsUpdate(Request $request, ZoomRoom $room): JsonResponse
    {
        $validated = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:64'],
            'account_label' => ['nullable', 'string', 'max:120'],
            'is_active' => ['sometimes', 'boolean'],
        ]);

        $room->fill($validated);
        $room->save();

        return response()->json([
            'message' => 'تم تحديث بيانات روم Zoom بنجاح.',
            'room' => $room,
        ]);
    }

    private function canManageZoom(User $user): bool
    {
        if ($user->isAdmin()) {
            return true;
        }
        $shift = $user->assignedShift;

        return $shift !== null && ($shift->is_overnight || $shift->code === 'night');
    }

    private function resolveZoomLockDate(Request $request, ?string $fallbackDate = null): ?string
    {
        $explicit = $request->input('operational_date') ?? $request->query('operational_date');
        if (is_string($explicit) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $explicit)) {
            return $explicit;
        }

        return $fallbackDate
            ?? $this->operationalDateService->resolveForShift($request->user()?->assignedShift);
    }

    private function serializeAssignment(LectureZoomAssignment $a): array
    {
        return [
            'id' => $a->id,
            'lecture_id' => $a->lecture_id,
            'zoom_room_number' => $a->zoom_room_number,
            'meeting_url' => $a->meeting_url ?? '',
            'instructor_name' => $a->instructor_name ?? '',
            'instructor_contact' => $a->instructor_contact ?? '',
            'link_sent_to_instructor' => (bool) $a->link_sent_to_instructor,
            'link_sent_at' => $a->link_sent_at?->toIso8601String(),
            'link_sent_by_name' => $a->linkSentBy?->name ?? '',
            'notification_state' => $a->notificationState(),
            'status' => $a->status,
            'status_label' => LectureZoomAssignment::arabicStatusLabel($a->status),
            'operational_date' => $a->operational_date?->format('Y-m-d') ?? '',
            'lecture_date' => $a->lecture_date?->format('Y-m-d') ?? '',
            'start_time' => $a->start_time ?? '',
            'end_time' => $a->end_time ?? '',
            'notes' => $a->notes ?? '',
            'created_by_name' => $a->createdBy?->name ?? '',
            'updated_by_name' => $a->updatedBy?->name ?? '',
            'created_at' => $a->created_at?->toIso8601String(),
            'updated_at' => $a->updated_at?->toIso8601String(),
            'cancelled_at' => $a->cancelled_at?->toIso8601String(),
        ];
    }
}
