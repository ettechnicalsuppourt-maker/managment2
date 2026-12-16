<?php

use App\Http\Controllers\Api\Admin\AnalyticsController;
use App\Http\Controllers\Api\Admin\AdminProductionController;
use App\Http\Controllers\Api\Admin\AdminStorageController;
use App\Http\Controllers\Api\Admin\ReportController as AdminReportController;
use App\Http\Controllers\Api\Admin\ShiftController as AdminShiftController;
use App\Http\Controllers\Api\Admin\TaskController as AdminTaskController;
use App\Http\Controllers\Api\Admin\UserController as AdminUserController;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\DashboardController;
use App\Http\Controllers\Api\LectureProductionController;
use App\Http\Controllers\Api\MxcLectureController;
use App\Http\Controllers\Api\ShiftActivityController;
use App\Http\Controllers\Api\ShiftReportController;
use App\Http\Controllers\Api\TaskCompletionController;
use App\Http\Controllers\Api\ZoomAssignmentController;
use Illuminate\Support\Facades\Route;

// Public Authentication Routes (No public registration allowed)
Route::prefix('auth')->group(function () {
    Route::post('/login', [AuthController::class, 'login']);
    Route::post('/forgot-password', [AuthController::class, 'forgotPassword']);
});

// Authenticated & Active User Routes
Route::middleware(['auth:sanctum', 'active'])->group(function () {
    Route::prefix('auth')->group(function () {
        Route::get('/me', [AuthController::class, 'me']);
        Route::post('/logout', [AuthController::class, 'logout']);
    });

    // Team Leader (and Admin preview) Shift Dashboard & Task Checklists
    Route::get('/dashboard', [DashboardController::class, 'show']);
    Route::post('/tasks/{task}/toggle', [TaskCompletionController::class, 'toggle']);
    Route::patch('/tasks/{task}/notes', [TaskCompletionController::class, 'updateNotes']);

    // Dynamic Operational Shift Activities (إضافة إنجاز جديد)
    Route::get('/shift-activities', [ShiftActivityController::class, 'index']);
    Route::post('/shift-activities', [ShiftActivityController::class, 'store']);
    Route::put('/shift-activities/{activity}', [ShiftActivityController::class, 'update']);
    Route::delete('/shift-activities/{activity}', [ShiftActivityController::class, 'destroy']);

    // Shift Reports (Own History & Report Generation)
    Route::get('/reports', [ShiftReportController::class, 'index']);
    Route::post('/reports', [ShiftReportController::class, 'store']);
    Route::get('/reports/{report}', [ShiftReportController::class, 'show']);
    Route::post('/reports/{report}/mark-shared', [ShiftReportController::class, 'markShared']);

    // Night Shift MXC Screenshot-Based Lecture Import
    Route::prefix('mxc')->group(function () {
        Route::get('/closure-status', [MxcLectureController::class, 'closureStatus']);
        Route::get('/lectures', [MxcLectureController::class, 'index']);
        Route::post('/extract', [MxcLectureController::class, 'extract']);
        Route::post('/lectures/import', [MxcLectureController::class, 'import']);
        Route::delete('/lectures/{lecture}', [MxcLectureController::class, 'destroy']);
        Route::get('/screenshots/{upload}', [MxcLectureController::class, 'showScreenshot']);
    });

    // Shared Cross-Shift Lecture Production Tracker & Handover (Night, Evening, Admin)
    Route::prefix('production')->group(function () {
        Route::get('/queue', [LectureProductionController::class, 'index']);
        Route::post('/submit', [LectureProductionController::class, 'submit']);
        Route::post('/claim', [LectureProductionController::class, 'claim']);
        Route::post('/{production}/vimeo', [LectureProductionController::class, 'markUploadedToVimeo']);
        Route::patch('/{production}/status', [LectureProductionController::class, 'updateStatus']);
        Route::get('/{production}/activity', [LectureProductionController::class, 'activity']);
        Route::post('/{production}/activity/{activity}/undo', [LectureProductionController::class, 'undoActivity']);
        Route::get('/handover', [LectureProductionController::class, 'handoverShow']);
        Route::post('/handover', [LectureProductionController::class, 'handoverStore']);
    });

    // Night Shift Zoom Link Assignment Tracker (Cross-Shift View + Night/Admin Manage)
    Route::prefix('zoom')->group(function () {
        Route::get('/dashboard', [ZoomAssignmentController::class, 'dashboard']);
        Route::post('/lectures/{lecture}/assign', [ZoomAssignmentController::class, 'assign']);
        Route::post('/assignments/{assignment}/mark-sent', [ZoomAssignmentController::class, 'markSent']);
        Route::post('/assignments/{assignment}/cancel', [ZoomAssignmentController::class, 'cancel']);
        Route::post('/assignments/{assignment}/restore', [ZoomAssignmentController::class, 'restore']);
        Route::get('/assignments/{assignment}/activity', [ZoomAssignmentController::class, 'activity']);
        Route::post('/assignments/{assignment}/activity/{activity}/undo', [ZoomAssignmentController::class, 'undoActivity']);
    });

    // Protected Admin Routes (Strictly Admin Only)
    Route::middleware(['admin'])->prefix('admin')->group(function () {
        Route::get('/analytics', [AnalyticsController::class, 'index']);

        // User Management
        Route::get('/users', [AdminUserController::class, 'index']);
        Route::post('/users', [AdminUserController::class, 'store']);
        Route::put('/users/{user}', [AdminUserController::class, 'update']);
        Route::patch('/users/{user}/toggle-active', [AdminUserController::class, 'toggleActive']);
        Route::post('/users/{user}/reset-password', [AdminUserController::class, 'resetPassword']);
        Route::post('/users/{user}/open-new-shift', [AdminShiftController::class, 'openNewShiftForUser']);
        Route::delete('/users/{user}', [AdminUserController::class, 'destroy']);

        // Shift Management
        Route::get('/shifts', [AdminShiftController::class, 'index']);
        Route::post('/shifts', [AdminShiftController::class, 'store']);
        Route::put('/shifts/{shift}', [AdminShiftController::class, 'update']);
        Route::delete('/shifts/{shift}', [AdminShiftController::class, 'destroy']);
        Route::post('/shifts/{shift}/unlock', [AdminShiftController::class, 'unlock']);
        Route::post('/shifts/{shift}/open-new-shift', [AdminShiftController::class, 'openNewShift']);

        // Task Management
        Route::get('/tasks', [AdminTaskController::class, 'index']);
        Route::post('/tasks', [AdminTaskController::class, 'store']);
        Route::put('/tasks/{task}', [AdminTaskController::class, 'update']);
        Route::patch('/tasks/{task}/toggle-active', [AdminTaskController::class, 'toggleActive']);
        Route::post('/tasks/reorder', [AdminTaskController::class, 'reorder']);
        Route::delete('/tasks/{task}', [AdminTaskController::class, 'destroy']);

        // Reports Management & Export
        Route::get('/reports', [AdminReportController::class, 'index']);
        Route::get('/reports/export', [AdminReportController::class, 'export']);

        // Production Management & Export
        Route::get('/production', [AdminProductionController::class, 'index']);
        Route::post('/production/{production}/reassign', [AdminProductionController::class, 'reassign']);
        Route::get('/production/export', [AdminProductionController::class, 'export']);

        // MXC Screenshot Storage Management & Retention Cleanup
        Route::get('/storage/mxc-screenshots', [AdminStorageController::class, 'index']);
        Route::post('/storage/mxc-screenshots/cleanup', [AdminStorageController::class, 'runCleanup']);

        // Zoom Rooms Configuration (Zoom 0 .. Zoom 11+)
        Route::get('/zoom-rooms', [ZoomAssignmentController::class, 'adminRoomsIndex']);
        Route::post('/zoom-rooms', [ZoomAssignmentController::class, 'adminRoomsStore']);
        Route::put('/zoom-rooms/{room}', [ZoomAssignmentController::class, 'adminRoomsUpdate']);
    });
});
