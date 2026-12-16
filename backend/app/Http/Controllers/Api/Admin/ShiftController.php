<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Models\Shift;
use App\Models\User;
use App\Services\OperationalDateService;
use App\Services\ShiftLockService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class ShiftController extends Controller
{
    public function index(): JsonResponse
    {
        $shifts = Shift::withCount([
            'tasks',
            'tasks as active_tasks_count' => fn ($q) => $q->where('is_active', true),
            'users as team_leaders_count' => fn ($q) => $q->where('role', 'team_leader'),
            'reports as reports_count',
        ])
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get();

        return response()->json([
            'shifts' => $shifts,
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'code' => ['nullable', 'string', 'max:64', 'alpha_dash', 'unique:shifts,code'],
            'start_time' => ['required', 'string', 'max:10'],
            'end_time' => ['required', 'string', 'max:10'],
            'display_hours' => ['required', 'string', 'max:255'],
            'display_hours_en' => ['nullable', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:1000'],
            'is_overnight' => ['sometimes', 'boolean'],
            'is_active' => ['sometimes', 'boolean'],
            'sort_order' => ['nullable', 'integer', 'min:0'],
        ]);

        $code = ! empty($validated['code'])
            ? strtolower(trim($validated['code']))
            : Str::slug($validated['name'], '_').'_'.Str::lower(Str::random(4));

        $nextOrder = $validated['sort_order'] ?? (((int) Shift::max('sort_order')) + 1);

        $shift = Shift::create([
            'name' => trim($validated['name']),
            'code' => $code,
            'start_time' => trim($validated['start_time']),
            'end_time' => trim($validated['end_time']),
            'display_hours' => trim($validated['display_hours']),
            'display_hours_en' => isset($validated['display_hours_en']) ? trim($validated['display_hours_en']) : null,
            'description' => isset($validated['description']) ? trim($validated['description']) : null,
            'is_overnight' => (bool) ($validated['is_overnight'] ?? false),
            'is_active' => (bool) ($validated['is_active'] ?? true),
            'sort_order' => $nextOrder,
        ]);

        $shift->loadCount([
            'tasks',
            'tasks as active_tasks_count' => fn ($q) => $q->where('is_active', true),
            'users as team_leaders_count' => fn ($q) => $q->where('role', 'team_leader'),
            'reports as reports_count',
        ]);

        return response()->json([
            'message' => 'تم إنشاء الشيفت بنجاح.',
            'shift' => $shift,
        ], 201);
    }

    public function update(Request $request, Shift $shift): JsonResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'code' => ['sometimes', 'string', 'max:64', 'alpha_dash', Rule::unique('shifts', 'code')->ignore($shift->id)],
            'start_time' => ['required', 'string', 'max:10'],
            'end_time' => ['required', 'string', 'max:10'],
            'display_hours' => ['required', 'string', 'max:255'],
            'display_hours_en' => ['nullable', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:1000'],
            'is_overnight' => ['sometimes', 'boolean'],
            'is_active' => ['sometimes', 'boolean'],
            'sort_order' => ['sometimes', 'integer', 'min:0'],
        ]);

        $shift->fill([
            'name' => trim($validated['name']),
            'code' => isset($validated['code']) ? strtolower(trim($validated['code'])) : $shift->code,
            'start_time' => trim($validated['start_time']),
            'end_time' => trim($validated['end_time']),
            'display_hours' => trim($validated['display_hours']),
            'display_hours_en' => array_key_exists('display_hours_en', $validated)
                ? ($validated['display_hours_en'] !== null ? trim($validated['display_hours_en']) : null)
                : $shift->display_hours_en,
            'description' => array_key_exists('description', $validated)
                ? ($validated['description'] !== null ? trim($validated['description']) : null)
                : $shift->description,
            'is_overnight' => $validated['is_overnight'] ?? $shift->is_overnight,
            'is_active' => $validated['is_active'] ?? $shift->is_active,
            'sort_order' => $validated['sort_order'] ?? $shift->sort_order,
        ]);
        $shift->save();

        $shift->loadCount([
            'tasks',
            'tasks as active_tasks_count' => fn ($q) => $q->where('is_active', true),
            'users as team_leaders_count' => fn ($q) => $q->where('role', 'team_leader'),
            'reports as reports_count',
        ]);

        return response()->json([
            'message' => 'تم تحديث بيانات الشيفت بنجاح.',
            'shift' => $shift,
        ]);
    }

    public function destroy(Shift $shift): JsonResponse
    {
        if ($shift->reports()->exists()) {
            return response()->json([
                'message' => 'لا يمكن حذف شيفت مرتبط بتقارير محفوظة. يمكنك إيقاف تفعيله بدلاً من الحذف للحفاظ على سجل التقارير.',
            ], 422);
        }

        $shift->delete();

        return response()->json([
            'message' => 'تم حذف الشيفت بنجاح.',
        ]);
    }

    public function unlock(
        Request $request,
        Shift $shift,
        ShiftLockService $shiftLockService,
        OperationalDateService $operationalDateService
    ): JsonResponse {
        $validated = $request->validate([
            'operational_date' => ['nullable', 'date_format:Y-m-d'],
        ]);

        $date = $validated['operational_date'] ?? $operationalDateService->resolveForShift($shift);
        $count = $shiftLockService->unlockShift($shift->id, $date, $request->user());

        return response()->json([
            'message' => $count > 0
                ? "تم إعادة فتح {$shift->name} لتاريخ {$date} بنجاح."
                : "الشيفت مفتوح بالفعل لتاريخ {$date}.",
            'unlocked_count' => $count,
            'operational_date' => $date,
        ]);
    }

    public function openNewShift(
        Request $request,
        Shift $shift,
        ShiftLockService $shiftLockService,
        OperationalDateService $operationalDateService
    ): JsonResponse {
        $validated = $request->validate([
            'operational_date' => ['nullable', 'date_format:Y-m-d'],
            'reason' => ['nullable', 'string', 'max:500'],
            'allow_new_day_import' => ['sometimes', 'boolean'],
        ]);

        $date = $validated['operational_date'] ?? $operationalDateService->resolveForShift($shift);
        $result = $shiftLockService->openNewShift(
            shift: $shift,
            operationalDate: $date,
            admin: $request->user(),
            targetUser: null,
            reason: $validated['reason'] ?? null,
            allowNewDayImport: (bool) ($validated['allow_new_day_import'] ?? true)
        );

        return response()->json([
            'message' => "تم فتح شيفت جديد ({$shift->name}) لتاريخ {$date} بنجاح، ويمكن للموظفين التعديل واستيراد المحاضرات الآن.",
            'operational_date' => $date,
            'shift_id' => $shift->id,
            'unlocked_reports' => $result['unlocked_reports'],
            'override_id' => $result['override']->id,
        ], 201);
    }

    public function openNewShiftForUser(
        Request $request,
        User $user,
        ShiftLockService $shiftLockService,
        OperationalDateService $operationalDateService
    ): JsonResponse {
        $validated = $request->validate([
            'shift_id' => ['nullable', 'integer', 'exists:shifts,id'],
            'operational_date' => ['nullable', 'date_format:Y-m-d'],
            'reason' => ['nullable', 'string', 'max:500'],
            'allow_new_day_import' => ['sometimes', 'boolean'],
        ]);

        $shift = ! empty($validated['shift_id'])
            ? Shift::findOrFail($validated['shift_id'])
            : $user->assignedShift;

        if (! $shift) {
            return response()->json([
                'message' => 'هذا الموظف غير معيّن على شيفت حالياً. يرجى تخصيص شيفت له أولاً.',
            ], 422);
        }

        $date = $validated['operational_date'] ?? $operationalDateService->resolveForShift($shift);
        $result = $shiftLockService->openNewShift(
            shift: $shift,
            operationalDate: $date,
            admin: $request->user(),
            targetUser: $user,
            reason: $validated['reason'] ?? null,
            allowNewDayImport: (bool) ($validated['allow_new_day_import'] ?? true)
        );

        return response()->json([
            'message' => "تم فتح شيفت جديد للموظف {$user->name} ({$shift->name}) لتاريخ {$date} بنجاح، ويمكنه التعديل والعمل الآن بشكل طبيعي.",
            'operational_date' => $date,
            'shift_id' => $shift->id,
            'user_id' => $user->id,
            'unlocked_reports' => $result['unlocked_reports'],
            'override_id' => $result['override']->id,
        ], 201);
    }
}
