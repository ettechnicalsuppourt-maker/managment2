<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Services\Mxc\MxcScreenshotCleanupService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AdminStorageController extends Controller
{
    public function __construct(
        private readonly MxcScreenshotCleanupService $cleanupService
    ) {}

    /**
     * Get MXC screenshot storage statistics, schedule info, and cleanup execution history.
     */
    public function index(): JsonResponse
    {
        return response()->json([
            'storage' => $this->cleanupService->getStorageStats(),
        ]);
    }

    /**
     * Admin-only manual cleanup trigger ("Run Cleanup Now").
     */
    public function runCleanup(Request $request): JsonResponse
    {
        $log = $this->cleanupService->runCleanup(
            triggerSource: 'manual',
            triggeredBy: $request->user()
        );

        $log->load('triggeredBy:id,name,username');

        return response()->json([
            'message' => $log->files_deleted > 0
                ? "تم تنفيذ التنظيف بنجاح: تم حذف {$log->files_deleted} ملف صورة وتوفير ".round($log->bytes_recovered / 1024, 1).' KB مع الاحتفاظ بجميع سجلات المحاضرات.'
                : 'تم فحص جميع لقطات الشاشة، لا توجد ملفات مؤهلة للحذف حالياً وفق قواعد الأمان والاحتفاظ.',
            'cleanup_log' => $this->cleanupService->serializeLog($log),
            'storage' => $this->cleanupService->getStorageStats(),
        ]);
    }
}
