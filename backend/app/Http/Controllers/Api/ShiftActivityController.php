<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\LectureProduction;
use App\Models\Shift;
use App\Models\ShiftActivity;
use App\Services\OperationalDateService;
use App\Services\ShiftLockService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ShiftActivityController extends Controller
{
    public function __construct(
        private readonly OperationalDateService $operationalDateService,
        private readonly ShiftLockService $shiftLockService
    ) {}

    public function index(Request $request): JsonResponse
    {
        [$shift, $error] = $this->resolveShift($request);
        if ($error !== null) {
            return $error;
        }

        $dateParam = $request->query('date');
        $activityDate = ($dateParam && preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateParam))
            ? $dateParam
            : $this->operationalDateService->resolveForShift($shift);

        $activities = ShiftActivity::where('user_id', $request->user()->id)
            ->where('shift_id', $shift->id)
            ->whereDate('activity_date', $activityDate)
            ->orderBy('id')
            ->get()
            ->map(fn (ShiftActivity $a) => self::serialize($a))
            ->values();

        return response()->json([
            'activity_date' => $activityDate,
            'shift_id' => $shift->id,
            'activities' => $activities,
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        [$shift, $error] = $this->resolveShift($request);
        if ($error !== null) {
            return $error;
        }

        $categories = implode(',', array_merge(['auto'], ShiftActivity::ALL_CATEGORIES));
        $validated = $request->validate([
            'activity_date' => ['nullable', 'date_format:Y-m-d'],
            'shift_id' => ['nullable', 'integer', 'exists:shifts,id'],
            'description' => ['required', 'string', 'max:1000'],
            'category' => ['nullable', "in:{$categories}"],
            'related_course' => ['nullable', 'string', 'max:255'],
            'related_lecture' => ['nullable', 'string', 'max:120'],
            'zoom_room' => ['nullable', 'string', 'max:32'],
            'vimeo_url' => ['nullable', 'string', 'max:500'],
            'status' => ['nullable', 'in:completed,in_progress,pending,follow_up'],
            'notes' => ['nullable', 'string', 'max:1500'],
        ]);

        if (! empty($validated['vimeo_url'])) {
            $vimeoCheck = LectureProduction::validateVimeoUrl($validated['vimeo_url']);
            if (! $vimeoCheck['valid']) {
                return response()->json([
                    'message' => 'يرجى إدخال رابط Vimeo صحيح أو ترك الحقل فارغاً.',
                ], 422);
            }
        }

        $activityDate = $validated['activity_date']
            ?? $this->operationalDateService->resolveForShift($shift);

        if ($lockError = $this->shiftLockService->lockErrorResponse($request->user(), $shift, $activityDate)) {
            return $lockError;
        }

        $status = $validated['status'] ?? ShiftActivity::STATUS_COMPLETED;
        $requestedCategory = $validated['category'] ?? 'auto';
        $category = ($requestedCategory === 'auto' || $requestedCategory === '')
            ? ShiftActivity::inferCategory(
                $validated['description'],
                $status,
                $validated['zoom_room'] ?? null,
                $validated['vimeo_url'] ?? null
            )
            : $requestedCategory;

        $activity = ShiftActivity::create([
            'user_id' => $request->user()->id,
            'shift_id' => $shift->id,
            'activity_date' => $activityDate,
            'description' => trim($validated['description']),
            'category' => $category,
            'related_course' => isset($validated['related_course']) && trim((string) $validated['related_course']) !== ''
                ? trim((string) $validated['related_course'])
                : null,
            'related_lecture' => isset($validated['related_lecture']) && trim((string) $validated['related_lecture']) !== ''
                ? trim((string) $validated['related_lecture'])
                : null,
            'zoom_room' => isset($validated['zoom_room']) && trim((string) $validated['zoom_room']) !== ''
                ? trim((string) $validated['zoom_room'])
                : null,
            'vimeo_url' => isset($validated['vimeo_url']) && trim((string) $validated['vimeo_url']) !== ''
                ? trim((string) $validated['vimeo_url'])
                : null,
            'status' => $status,
            'notes' => isset($validated['notes']) && trim((string) $validated['notes']) !== ''
                ? trim((string) $validated['notes'])
                : null,
        ]);

        return response()->json([
            'message' => 'تم إضافة الإنجاز بنجاح وإدراجه في التقرير.',
            'activity' => self::serialize($activity),
        ], 201);
    }

    public function update(Request $request, ShiftActivity $activity): JsonResponse
    {
        $user = $request->user();
        if (! $user->isAdmin() && (int) $activity->user_id !== (int) $user->id) {
            return response()->json(['message' => 'غير مصرح لك بتعديل هذا النشاط.'], 403);
        }

        if ($lockError = $this->shiftLockService->lockErrorResponse($user, $activity->shift_id, $activity->activity_date?->format('Y-m-d'))) {
            return $lockError;
        }

        $categories = implode(',', ShiftActivity::ALL_CATEGORIES);
        $validated = $request->validate([
            'description' => ['sometimes', 'required', 'string', 'max:1000'],
            'category' => ['sometimes', 'required', "in:{$categories}"],
            'related_course' => ['nullable', 'string', 'max:255'],
            'related_lecture' => ['nullable', 'string', 'max:120'],
            'zoom_room' => ['nullable', 'string', 'max:32'],
            'vimeo_url' => ['nullable', 'string', 'max:500'],
            'status' => ['sometimes', 'required', 'in:completed,in_progress,pending,follow_up'],
            'notes' => ['nullable', 'string', 'max:1500'],
        ]);

        if (! empty($validated['vimeo_url'])) {
            $vimeoCheck = LectureProduction::validateVimeoUrl($validated['vimeo_url']);
            if (! $vimeoCheck['valid']) {
                return response()->json([
                    'message' => 'يرجى إدخال رابط Vimeo صحيح أو ترك الحقل فارغاً.',
                ], 422);
            }
        }

        $activity->fill($validated);
        $activity->save();

        return response()->json([
            'message' => 'تم تحديث الإنجاز بنجاح.',
            'activity' => self::serialize($activity),
        ]);
    }

    public function destroy(Request $request, ShiftActivity $activity): JsonResponse
    {
        $user = $request->user();
        if (! $user->isAdmin() && (int) $activity->user_id !== (int) $user->id) {
            return response()->json(['message' => 'غير مصرح لك بحذف هذا النشاط.'], 403);
        }

        if ($lockError = $this->shiftLockService->lockErrorResponse($user, $activity->shift_id, $activity->activity_date?->format('Y-m-d'))) {
            return $lockError;
        }

        $activity->delete();

        return response()->json(['message' => 'تم حذف الإنجاز من القائمة.']);
    }

    private function resolveShift(Request $request): array
    {
        $user = $request->user();
        $requestedShiftId = $request->input('shift_id') ?? $request->query('shift_id');

        if ($user->isAdmin()) {
            $shift = $requestedShiftId
                ? Shift::find($requestedShiftId)
                : ($user->assignedShift ?? Shift::where('is_active', true)->orderBy('sort_order')->first());
        } else {
            if ($requestedShiftId && (int) $requestedShiftId !== (int) $user->assigned_shift_id) {
                return [null, response()->json(['message' => 'غير مصرح لك بالوصول إلى شيفت غير مخصص لك.'], 403)];
            }
            $shift = $user->assignedShift;
        }

        if (! $shift) {
            return [null, response()->json(['message' => 'لم يتم تعيين شيفت لهذا الحساب.'], 422)];
        }

        return [$shift, null];
    }

    public static function serialize(ShiftActivity $activity): array
    {
        return [
            'id' => $activity->id,
            'user_id' => $activity->user_id,
            'shift_id' => $activity->shift_id,
            'activity_date' => $activity->activity_date?->format('Y-m-d') ?? '',
            'description' => $activity->description,
            'category' => $activity->category,
            'category_label' => ShiftActivity::arabicCategoryLabel($activity->category),
            'related_course' => $activity->related_course ?? '',
            'related_lecture' => $activity->related_lecture ?? '',
            'zoom_room' => $activity->zoom_room ?? '',
            'vimeo_url' => $activity->vimeo_url ?? '',
            'status' => $activity->status,
            'notes' => $activity->notes ?? '',
            'created_at' => $activity->created_at?->toIso8601String(),
        ];
    }
}
