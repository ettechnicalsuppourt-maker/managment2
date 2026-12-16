<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Models\DailyTaskCompletion;
use App\Models\Shift;
use App\Models\ShiftReport;
use App\Models\Task;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AnalyticsController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $date = $request->query('date');
        $targetDate = ($date && preg_match('/^\d{4}-\d{2}-\d{2}$/', $date))
            ? $date
            : Carbon::now(config('app.timezone', 'Africa/Cairo'))->toDateString();

        $teamLeaders = User::with('assignedShift')
            ->where('role', User::ROLE_TEAM_LEADER)
            ->orderBy('name')
            ->get();

        $activeTeamLeaders = $teamLeaders->where('is_active', true);

        $shifts = Shift::withCount([
            'tasks as active_tasks_count' => fn ($q) => $q->where('is_active', true),
            'users as team_leaders_count' => fn ($q) => $q->where('role', User::ROLE_TEAM_LEADER)->where('is_active', true),
        ])->orderBy('sort_order')->orderBy('id')->get();

        $completionsToday = DailyTaskCompletion::whereDate('completion_date', $targetDate)
            ->where('is_completed', true)
            ->get();

        $reportsToday = ShiftReport::with('user:id,name')
            ->whereDate('report_date', $targetDate)
            ->orderByDesc('id')
            ->get();

        // Build per-shift performance comparison
        $totalExpectedToday = 0;
        $totalCompletedToday = 0;

        $shiftPerformance = $shifts->map(function (Shift $shift) use (
            $activeTeamLeaders,
            $completionsToday,
            $reportsToday,
            &$totalExpectedToday,
            &$totalCompletedToday
        ) {
            $activeTaskIds = Task::where('shift_id', $shift->id)
                ->where('is_active', true)
                ->pluck('id');

            $activeTasksCount = $activeTaskIds->count();
            $leadersInShift = $activeTeamLeaders->where('assigned_shift_id', $shift->id);
            $leadersCount = $leadersInShift->count();
            $leaderIds = $leadersInShift->pluck('id');

            // Expected tasks for this shift today = active tasks * number of assigned active team leaders (or at least active tasks if 0 leaders)
            $expectedForShift = $leadersCount > 0 ? ($activeTasksCount * $leadersCount) : $activeTasksCount;

            $completedForShift = $completionsToday
                ->where('shift_id', $shift->id)
                ->whereIn('task_id', $activeTaskIds)
                ->when($leadersCount > 0, fn ($col) => $col->whereIn('user_id', $leaderIds))
                ->count();

            $pendingForShift = max(0, $expectedForShift - $completedForShift);
            $rate = $expectedForShift > 0
                ? round(($completedForShift / $expectedForShift) * 100, 1)
                : 0.0;

            $totalExpectedToday += $expectedForShift;
            $totalCompletedToday += $completedForShift;

            $shiftReportsToday = $reportsToday->where('shift_id', $shift->id);
            $activeLockReport = $shiftReportsToday->first(fn (ShiftReport $r) => $r->unlocked_at === null);

            return [
                'shift_id' => $shift->id,
                'shift_name' => $shift->name,
                'code' => $shift->code,
                'display_hours' => $shift->display_hours,
                'is_active' => $shift->is_active,
                'active_tasks_count' => $activeTasksCount,
                'assigned_leaders_count' => $leadersCount,
                'completed_tasks' => $completedForShift,
                'expected_tasks' => $expectedForShift,
                'pending_tasks' => $pendingForShift,
                'completion_rate' => $rate,
                'reports_today_count' => $shiftReportsToday->count(),
                'is_locked' => $activeLockReport !== null,
                'locked_at' => $activeLockReport?->created_at?->toIso8601String(),
                'locked_by_name' => $activeLockReport?->user?->name,
            ];
        })->values();

        $totalPendingToday = max(0, $totalExpectedToday - $totalCompletedToday);
        $dailyCompletionRate = $totalExpectedToday > 0
            ? round(($totalCompletedToday / $totalExpectedToday) * 100, 1)
            : 0.0;

        // Employee performance breakdown
        $allReportsByUser = ShiftReport::selectRaw('user_id, COUNT(*) as total_reports, AVG(completion_percentage) as avg_completion, MAX(created_at) as last_report_at')
            ->groupBy('user_id')
            ->get()
            ->keyBy('user_id');

        $employeePerformance = $teamLeaders->map(function (User $leader) use ($completionsToday, $allReportsByUser) {
            $shift = $leader->assignedShift;
            $activeTaskIds = $shift
                ? Task::where('shift_id', $shift->id)->where('is_active', true)->pluck('id')
                : collect();

            $totalTasks = $activeTaskIds->count();
            $completedToday = $completionsToday
                ->where('user_id', $leader->id)
                ->whereIn('task_id', $activeTaskIds)
                ->count();

            $pendingToday = max(0, $totalTasks - $completedToday);
            $rateToday = $totalTasks > 0
                ? round(($completedToday / $totalTasks) * 100, 1)
                : 0.0;

            $reportStats = $allReportsByUser->get($leader->id);

            return [
                'user_id' => $leader->id,
                'name' => $leader->name,
                'username' => $leader->username,
                'email' => $leader->email,
                'is_active' => $leader->is_active,
                'shift_id' => $shift?->id,
                'shift_name' => $shift?->name ?? 'غير مخصص',
                'completed_today' => $completedToday,
                'pending_today' => $pendingToday,
                'total_tasks' => $totalTasks,
                'completion_rate_today' => $rateToday,
                'total_reports_count' => (int) ($reportStats->total_reports ?? 0),
                'avg_report_completion' => round((float) ($reportStats->avg_completion ?? 0), 1),
                'last_report_at' => $reportStats->last_report_at ?? null,
            ];
        })->values();

        return response()->json([
            'date' => $targetDate,
            'formatted_date' => Carbon::parse($targetDate)->format('d/m/Y'),
            'kpis' => [
                'total_team_leaders' => $teamLeaders->count(),
                'active_team_leaders' => $activeTeamLeaders->count(),
                'total_shifts' => $shifts->count(),
                'active_shifts' => $shifts->where('is_active', true)->count(),
                'completed_tasks_today' => $totalCompletedToday,
                'pending_tasks_today' => $totalPendingToday,
                'expected_tasks_today' => $totalExpectedToday,
                'daily_completion_rate' => $dailyCompletionRate,
                'reports_today_count' => $reportsToday->count(),
            ],
            'shift_performance' => $shiftPerformance,
            'employee_performance' => $employeePerformance,
        ]);
    }
}
