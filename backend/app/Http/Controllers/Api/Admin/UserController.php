<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rule;

class UserController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $query = User::with('assignedShift')
            ->withCount('shiftReports')
            ->orderByRaw("CASE WHEN role = 'admin' THEN 0 ELSE 1 END")
            ->orderBy('name');

        if ($search = trim((string) $request->query('search', ''))) {
            $query->where(function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                    ->orWhere('username', 'like', "%{$search}%")
                    ->orWhere('email', 'like', "%{$search}%");
            });
        }

        if ($role = $request->query('role')) {
            $query->where('role', $role);
        }

        if ($shiftId = $request->query('shift_id')) {
            $query->where('assigned_shift_id', $shiftId);
        }

        $users = $query->get()->map(fn (User $u) => $this->serializeUser($u));

        return response()->json([
            'users' => $users,
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'username' => ['required', 'string', 'max:100', 'alpha_dash', 'unique:users,username'],
            'email' => ['required', 'email', 'max:255', 'unique:users,email'],
            'password' => ['required', 'string', 'min:6', 'max:128'],
            'role' => ['required', Rule::in([User::ROLE_ADMIN, User::ROLE_TEAM_LEADER])],
            'assigned_shift_id' => ['nullable', 'integer', 'exists:shifts,id'],
            'is_active' => ['sometimes', 'boolean'],
        ]);

        if ($validated['role'] === User::ROLE_TEAM_LEADER && empty($validated['assigned_shift_id'])) {
            return response()->json([
                'message' => 'يجب تخصيص شيفت لحساب مسؤول الشيفت (Team Leader).',
                'errors' => ['assigned_shift_id' => ['يرجى اختيار الشيفت المخصص.']],
            ], 422);
        }

        $user = User::create([
            'name' => trim($validated['name']),
            'username' => strtolower(trim($validated['username'])),
            'email' => strtolower(trim($validated['email'])),
            'password' => Hash::make($validated['password']),
            'role' => $validated['role'],
            'assigned_shift_id' => $validated['assigned_shift_id'] ?? null,
            'is_active' => $validated['is_active'] ?? true,
        ]);

        $user->load('assignedShift')->loadCount('shiftReports');

        return response()->json([
            'message' => 'تم إنشاء الحساب بنجاح.',
            'user' => $this->serializeUser($user),
        ], 201);
    }

    public function update(Request $request, User $user): JsonResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'username' => ['required', 'string', 'max:100', 'alpha_dash', Rule::unique('users', 'username')->ignore($user->id)],
            'email' => ['required', 'email', 'max:255', Rule::unique('users', 'email')->ignore($user->id)],
            'role' => ['required', Rule::in([User::ROLE_ADMIN, User::ROLE_TEAM_LEADER])],
            'assigned_shift_id' => ['nullable', 'integer', 'exists:shifts,id'],
            'is_active' => ['sometimes', 'boolean'],
        ]);

        if ($user->id === $request->user()->id) {
            if ($validated['role'] !== User::ROLE_ADMIN) {
                return response()->json([
                    'message' => 'لا يمكنك إزالة صلاحية مدير النظام من حسابك الحالي.',
                ], 422);
            }
            if (array_key_exists('is_active', $validated) && ! $validated['is_active']) {
                return response()->json([
                    'message' => 'لا يمكنك إيقاف حسابك الحالي.',
                ], 422);
            }
        }

        if ($validated['role'] === User::ROLE_TEAM_LEADER && empty($validated['assigned_shift_id'])) {
            return response()->json([
                'message' => 'يجب تخصيص شيفت لحساب مسؤول الشيفت (Team Leader).',
                'errors' => ['assigned_shift_id' => ['يرجى اختيار الشيفت المخصص.']],
            ], 422);
        }

        $wasActive = $user->is_active;

        $user->fill([
            'name' => trim($validated['name']),
            'username' => strtolower(trim($validated['username'])),
            'email' => strtolower(trim($validated['email'])),
            'role' => $validated['role'],
            'assigned_shift_id' => $validated['assigned_shift_id'] ?? null,
            'is_active' => $validated['is_active'] ?? $user->is_active,
        ]);
        $user->save();

        if ($wasActive && ! $user->is_active) {
            $user->tokens()->delete();
        }

        $user->load('assignedShift')->loadCount('shiftReports');

        return response()->json([
            'message' => 'تم تحديث بيانات المستخدم بنجاح.',
            'user' => $this->serializeUser($user),
        ]);
    }

    public function toggleActive(Request $request, User $user): JsonResponse
    {
        if ($user->id === $request->user()->id) {
            return response()->json([
                'message' => 'لا يمكنك تعطيل حسابك الحالي.',
            ], 422);
        }

        $user->is_active = ! $user->is_active;
        $user->save();

        if (! $user->is_active) {
            $user->tokens()->delete();
        }

        $user->load('assignedShift')->loadCount('shiftReports');

        return response()->json([
            'message' => $user->is_active ? 'تم تفعيل الحساب بنجاح.' : 'تم إيقاف الحساب بنجاح.',
            'user' => $this->serializeUser($user),
        ]);
    }

    public function resetPassword(Request $request, User $user): JsonResponse
    {
        $validated = $request->validate([
            'password' => ['required', 'string', 'min:6', 'max:128'],
        ]);

        $user->password = Hash::make($validated['password']);
        $user->save();

        // Revoke active sessions of the target user (unless admin resetting own password)
        if ($user->id !== $request->user()->id) {
            $user->tokens()->delete();
        }

        return response()->json([
            'message' => 'تم إعادة تعيين كلمة المرور بنجاح.',
        ]);
    }

    public function destroy(Request $request, User $user): JsonResponse
    {
        if ($user->id === $request->user()->id) {
            return response()->json([
                'message' => 'لا يمكنك حذف حسابك الحالي.',
            ], 422);
        }

        $user->tokens()->delete();
        $user->delete();

        return response()->json([
            'message' => 'تم حذف المستخدم بنجاح.',
        ]);
    }

    private function serializeUser(User $user): array
    {
        return [
            'id' => $user->id,
            'name' => $user->name,
            'full_name' => $user->name,
            'username' => $user->username,
            'email' => $user->email,
            'role' => $user->role,
            'is_active' => $user->is_active,
            'assigned_shift_id' => $user->assigned_shift_id,
            'assigned_shift' => $user->assignedShift ? [
                'id' => $user->assignedShift->id,
                'name' => $user->assignedShift->name,
                'code' => $user->assignedShift->code,
                'display_hours' => $user->assignedShift->display_hours,
            ] : null,
            'shift_reports_count' => (int) ($user->shift_reports_count ?? 0),
            'created_at' => $user->created_at?->toIso8601String(),
        ];
    }
}
