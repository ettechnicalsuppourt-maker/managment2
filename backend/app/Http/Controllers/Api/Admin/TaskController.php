<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Models\Task;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class TaskController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $query = Task::with('shift:id,name,code')
            ->orderBy('shift_id')
            ->orderBy('sort_order')
            ->orderBy('id');

        if ($shiftId = $request->query('shift_id')) {
            $query->where('shift_id', $shiftId);
        }

        if ($request->has('is_active') && $request->query('is_active') !== '') {
            $query->where('is_active', filter_var($request->query('is_active'), FILTER_VALIDATE_BOOLEAN));
        }

        if ($search = trim((string) $request->query('search', ''))) {
            $query->where(function ($q) use ($search) {
                $q->where('title', 'like', "%{$search}%")
                    ->orWhere('description', 'like', "%{$search}%");
            });
        }

        return response()->json([
            'tasks' => $query->get(),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'shift_id' => ['required', 'integer', 'exists:shifts,id'],
            'title' => ['required', 'string', 'max:500'],
            'description' => ['nullable', 'string', 'max:1500'],
            'sort_order' => ['nullable', 'integer', 'min:1'],
            'is_active' => ['sometimes', 'boolean'],
        ]);

        $nextOrder = $validated['sort_order']
            ?? (((int) Task::where('shift_id', $validated['shift_id'])->max('sort_order')) + 1);

        $task = Task::create([
            'shift_id' => $validated['shift_id'],
            'title' => trim($validated['title']),
            'description' => isset($validated['description']) && trim($validated['description']) !== ''
                ? trim($validated['description'])
                : null,
            'sort_order' => $nextOrder,
            'is_active' => (bool) ($validated['is_active'] ?? true),
        ]);

        $task->load('shift:id,name,code');

        return response()->json([
            'message' => 'تم إضافة المهمة بنجاح.',
            'task' => $task,
        ], 201);
    }

    public function update(Request $request, Task $task): JsonResponse
    {
        $validated = $request->validate([
            'shift_id' => ['required', 'integer', 'exists:shifts,id'],
            'title' => ['required', 'string', 'max:500'],
            'description' => ['nullable', 'string', 'max:1500'],
            'sort_order' => ['sometimes', 'integer', 'min:1'],
            'is_active' => ['sometimes', 'boolean'],
        ]);

        $task->fill([
            'shift_id' => $validated['shift_id'],
            'title' => trim($validated['title']),
            'description' => array_key_exists('description', $validated)
                ? ($validated['description'] !== null && trim($validated['description']) !== '' ? trim($validated['description']) : null)
                : $task->description,
            'sort_order' => $validated['sort_order'] ?? $task->sort_order,
            'is_active' => $validated['is_active'] ?? $task->is_active,
        ]);
        $task->save();

        $task->load('shift:id,name,code');

        return response()->json([
            'message' => 'تم تحديث المهمة بنجاح.',
            'task' => $task,
        ]);
    }

    public function toggleActive(Task $task): JsonResponse
    {
        $task->is_active = ! $task->is_active;
        $task->save();
        $task->load('shift:id,name,code');

        return response()->json([
            'message' => $task->is_active ? 'تم تفعيل المهمة بنجاح.' : 'تم إيقاف المهمة بنجاح.',
            'task' => $task,
        ]);
    }

    public function reorder(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'shift_id' => ['required', 'integer', 'exists:shifts,id'],
            'ordered_ids' => ['required', 'array', 'min:1'],
            'ordered_ids.*' => ['integer', 'exists:tasks,id'],
        ]);

        DB::transaction(function () use ($validated) {
            foreach (array_values($validated['ordered_ids']) as $index => $taskId) {
                Task::where('id', $taskId)
                    ->where('shift_id', $validated['shift_id'])
                    ->update(['sort_order' => $index + 1]);
            }
        });

        $tasks = Task::with('shift:id,name,code')
            ->where('shift_id', $validated['shift_id'])
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get();

        return response()->json([
            'message' => 'تم تحديث ترتيب المهام بنجاح.',
            'tasks' => $tasks,
        ]);
    }

    public function destroy(Task $task): JsonResponse
    {
        $task->delete();

        return response()->json([
            'message' => 'تم حذف المهمة بنجاح.',
        ]);
    }
}
