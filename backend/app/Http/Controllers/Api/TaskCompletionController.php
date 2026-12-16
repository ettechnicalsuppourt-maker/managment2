<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\DailyTaskCompletion;
use App\Models\Task;
use App\Services\OperationalDateService;
use App\Services\ShiftLockService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class TaskCompletionController extends Controller
{
    public function __construct(
        private readonly OperationalDateService $operationalDateService,
        private readonly ShiftLockService $shiftLockService
    ) {}

    public function toggle(Request $request, Task $task): JsonResponse
    {
        $user = $request->user();

        if (! $task->is_active) {
            return response()->json([
                'message' => 'هذه المهمة غير مفعلة حالياً.',
            ], 422);
        }

        if (! $user->isAdmin() && (int) $task->shift_id !== (int) $user->assigned_shift_id) {
            return response()->json([
                'message' => 'غير مصرح لك بتحديث مهام شيفت آخر.',
            ], 403);
        }

        $validated = $request->validate([
            'is_completed' => ['required', 'boolean'],
            'completion_date' => ['nullable', 'date_format:Y-m-d'],
            'notes' => ['nullable', 'string', 'max:1000'],
        ]);

        $shift = $task->shift;
        $completionDate = $validated['completion_date']
            ?? $this->operationalDateService->resolveForShift($shift);

        if ($lockError = $this->shiftLockService->lockErrorResponse($user, $shift, $completionDate)) {
            return $lockError;
        }

        $isCompleted = (bool) $validated['is_completed'];

        $completion = DailyTaskCompletion::where('task_id', $task->id)
            ->where('user_id', $user->id)
            ->whereDate('completion_date', $completionDate)
            ->first();

        if (! $completion) {
            $completion = new DailyTaskCompletion([
                'task_id' => $task->id,
                'user_id' => $user->id,
                'shift_id' => $task->shift_id,
                'completion_date' => $completionDate,
            ]);
        }

        $completion->shift_id = $task->shift_id;
        $completion->is_completed = $isCompleted;
        $completion->completed_at = $isCompleted ? now() : null;

        if (array_key_exists('notes', $validated)) {
            $completion->notes = $validated['notes'] !== null ? trim($validated['notes']) : null;
        }

        $completion->save();

        return response()->json([
            'completion' => [
                'id' => $completion->id,
                'task_id' => $completion->task_id,
                'user_id' => $completion->user_id,
                'completion_date' => $completion->completion_date->format('Y-m-d'),
                'is_completed' => $completion->is_completed,
                'completed_at' => $completion->completed_at?->toIso8601String(),
                'notes' => $completion->notes ?? '',
            ],
            'summary' => $this->computeSummary($user->id, $task->shift_id, $completionDate),
        ]);
    }

    public function updateNotes(Request $request, Task $task): JsonResponse
    {
        $user = $request->user();

        if (! $user->isAdmin() && (int) $task->shift_id !== (int) $user->assigned_shift_id) {
            return response()->json([
                'message' => 'غير مصرح لك بتعديل ملاحظات مهام شيفت آخر.',
            ], 403);
        }

        $validated = $request->validate([
            'completion_date' => ['nullable', 'date_format:Y-m-d'],
            'notes' => ['nullable', 'string', 'max:1000'],
        ]);

        $shift = $task->shift;
        $completionDate = $validated['completion_date']
            ?? $this->operationalDateService->resolveForShift($shift);

        if ($lockError = $this->shiftLockService->lockErrorResponse($user, $shift, $completionDate)) {
            return $lockError;
        }

        $completion = DailyTaskCompletion::where('task_id', $task->id)
            ->where('user_id', $user->id)
            ->whereDate('completion_date', $completionDate)
            ->first();

        if (! $completion) {
            $completion = DailyTaskCompletion::create([
                'task_id' => $task->id,
                'user_id' => $user->id,
                'shift_id' => $task->shift_id,
                'completion_date' => $completionDate,
                'is_completed' => false,
                'completed_at' => null,
                'notes' => isset($validated['notes']) ? trim($validated['notes']) : null,
            ]);
        } else {
            $completion->notes = isset($validated['notes']) ? trim($validated['notes']) : null;
            $completion->save();
        }

        return response()->json([
            'completion' => [
                'id' => $completion->id,
                'task_id' => $completion->task_id,
                'completion_date' => $completion->completion_date->format('Y-m-d'),
                'is_completed' => $completion->is_completed,
                'completed_at' => $completion->completed_at?->toIso8601String(),
                'notes' => $completion->notes ?? '',
            ],
        ]);
    }

    private function computeSummary(int $userId, int $shiftId, string $completionDate): array
    {
        $activeTaskIds = Task::where('shift_id', $shiftId)
            ->where('is_active', true)
            ->pluck('id');

        $totalTasks = $activeTaskIds->count();
        $completedCount = DailyTaskCompletion::where('user_id', $userId)
            ->whereIn('task_id', $activeTaskIds)
            ->whereDate('completion_date', $completionDate)
            ->where('is_completed', true)
            ->count();

        $pendingCount = max(0, $totalTasks - $completedCount);
        $percentage = $totalTasks > 0
            ? round(($completedCount / $totalTasks) * 100, 1)
            : 0.0;

        return [
            'total_tasks' => $totalTasks,
            'completed_tasks' => $completedCount,
            'pending_tasks' => $pendingCount,
            'completion_percentage' => $percentage,
        ];
    }
}
