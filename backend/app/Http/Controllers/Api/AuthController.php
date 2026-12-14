<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

class AuthController extends Controller
{
    public function login(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'login' => ['required', 'string', 'max:255'],
            'password' => ['required', 'string'],
            'remember' => ['sometimes', 'boolean'],
        ]);

        $identifier = trim($validated['login']);

        $user = User::with('assignedShift')
            ->where('email', $identifier)
            ->orWhere('username', $identifier)
            ->first();

        if (! $user || ! Hash::check($validated['password'], $user->password)) {
            throw ValidationException::withMessages([
                'login' => ['بيانات الدخول غير صحيحة. يرجى التحقق من اسم المستخدم أو البريد الإلكتروني وكلمة المرور.'],
            ]);
        }

        if (! $user->is_active) {
            return response()->json([
                'message' => 'هذا الحساب موقوف حالياً. يرجى التواصل مع مدير النظام.',
            ], 403);
        }

        $remember = (bool) ($validated['remember'] ?? false);
        $expiresAt = $remember ? now()->addDays(30) : now()->addHours(12);

        $token = $user->createToken(
            name: $remember ? 'remembered-session' : 'standard-session',
            abilities: [$user->role],
            expiresAt: $expiresAt
        )->plainTextToken;

        return response()->json([
            'token' => $token,
            'expires_at' => $expiresAt->toIso8601String(),
            'user' => $this->serializeUser($user),
        ]);
    }

    public function me(Request $request): JsonResponse
    {
        $user = $request->user()->load('assignedShift');

        return response()->json([
            'user' => $this->serializeUser($user),
        ]);
    }

    public function logout(Request $request): JsonResponse
    {
        $request->user()->currentAccessToken()?->delete();

        return response()->json([
            'message' => 'تم تسجيل الخروج بنجاح.',
        ]);
    }

    public function forgotPassword(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'login' => ['required', 'string', 'max:255'],
        ]);

        Log::info('Password reset assistance requested', [
            'identifier' => $validated['login'],
            'ip' => $request->ip(),
            'requested_at' => now()->toIso8601String(),
        ]);

        return response()->json([
            'message' => 'تم تسجيل طلب إعادة تعيين كلمة المرور. نظراً لسياسة الأمان في Engineering Tracks، يتم إعادة تعيين كلمات المرور حصرياً عبر مدير النظام. يرجى التواصل مع الإدارة لإصدار كلمة مرور جديدة.',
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
                'start_time' => $user->assignedShift->start_time,
                'end_time' => $user->assignedShift->end_time,
                'display_hours' => $user->assignedShift->display_hours,
                'display_hours_en' => $user->assignedShift->display_hours_en,
                'is_overnight' => $user->assignedShift->is_overnight,
            ] : null,
            'created_at' => $user->created_at?->toIso8601String(),
        ];
    }
}
